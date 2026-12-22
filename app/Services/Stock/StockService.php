<?php

namespace App\Services\Stock;

use App\Models\Produit;
use App\Models\Stock\StockDeclaration;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockInventaire;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockTransfert;
use App\Models\Stock\StockUnite;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Toutes les opérations qui changent le stock passent ici : chacune écrit son
 * (ses) mouvement(s), avec auteur et date. Aucune quantité n'est tapée à la main.
 */
class StockService
{
    // ----------------------------------------------------------------- outils

    public static function mouvement(string $type, array $attributs): StockMouvement
    {
        return StockMouvement::create(['type' => $type, 'quantite' => 1] + $attributs);
    }

    /** Mouvement pour une unité (produit et valeur repris de l'unité). */
    public static function mouvementUnite(string $type, StockUnite $unite, array $attributs = []): StockMouvement
    {
        return self::mouvement($type, [
            'stock_produit_id' => $unite->stock_produit_id,
            'stock_unite_id' => $unite->id,
            'valeur' => $unite->prix_achat,
        ] + $attributs);
    }

    /** Numéro lisible : ENT-2026-0001, TRF-2026-0001, DEC-2026-0001. */
    public static function numero(string $prefixe, string $modele): string
    {
        $annee = now()->year;
        $debut = "{$prefixe}-{$annee}-";
        $dernier = $modele::where('numero', 'like', $debut.'%')->orderByDesc('numero')->value('numero');
        $suivant = $dernier ? ((int) substr($dernier, strlen($debut))) + 1 : 1;

        return $debut.str_pad((string) $suivant, 4, '0', STR_PAD_LEFT);
    }

    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => [$message]]);
    }

    /** Retire des unités publiées du stock disponible du catalogue de vente (jamais sous 0). */
    public static function retirerDuCatalogue(StockProduit $produit, int $nombre): void
    {
        if ($nombre <= 0 || ! $produit->produit_id) {
            return;
        }
        $p = Produit::withTrashed()->find($produit->produit_id);
        if ($p) {
            $p->quantite_stock = max(0, (int) $p->quantite_stock - $nombre);
            $p->saveQuietly();
        }
    }

    public static function ajouterAuCatalogue(StockProduit $produit, int $nombre): void
    {
        if ($nombre > 0 && $produit->produit_id) {
            Produit::withTrashed()->whereKey($produit->produit_id)->increment('quantite_stock', $nombre);
        }
    }

    /** Un inventaire en cours fige le lieu : aucune sortie par transfert. */
    public static function verifierLieuNonFige(?int $lieuId): void
    {
        if ($lieuId && StockInventaire::where('lieu_id', $lieuId)->where('statut', 'en_cours')->exists()) {
            self::erreur('lieu', 'Un inventaire est en cours dans ce lieu : le stock y est figé jusqu’à la fin du comptage.');
        }
    }

    /**
     * Code scanné → unité. Le n° fabricant est unique dans tout le système ; le n°
     * revendeur peut se répéter d'un fournisseur à l'autre (on prend alors celle
     * qui est dans le lieu ou la liste attendue).
     */
    public static function trouverUnite(string $code, ?iterable $parmi = null): ?StockUnite
    {
        $n = StockConst::normaliserCode($code);
        if ($n === '') {
            return null;
        }
        if ($parmi !== null) {
            foreach ($parmi as $unite) {
                if ($unite->correspondA($n)) {
                    return $unite;
                }
            }

            return null;
        }

        return StockUnite::whereRaw('UPPER(numero_serie_fabricant) = ?', [$n])->first()
            ?? StockUnite::whereRaw('UPPER(numero_revendeur) = ?', [$n])->orderByDesc('id')->first();
    }

    // ---------------------------------------------------------------- entrées

    /**
     * Contrôle des numéros d'une entrée (avant envoi et avant validation) :
     * au moins un identifiant pour les produits suivis, chacun unique.
     */
    public static function verifierNumeros(StockEntree $entree): void
    {
        $vusFab = [];
        $vusRev = [];
        foreach ($entree->lignes as $i => $ligne) {
            $n = $i + 1;
            if ($entree->type_transaction === StockConst::SOUS_TRAITANCE || ! $ligne->stockProduit?->suivi_serie) {
                continue;
            }
            $fab = StockConst::normaliserCode($ligne->numero_serie_fabricant);
            $rev = StockConst::normaliserCode($ligne->numero_revendeur);
            if ($fab === '' && $rev === '') {
                self::erreur("lignes.{$i}", "Article {$n} : scannez au moins un identifiant : numéro de série fabricant ou numéro revendeur.");
            }
            if ($fab !== '') {
                if (isset($vusFab[$fab])) {
                    self::erreur("lignes.{$i}", "Article {$n} : le numéro {$fab} est saisi deux fois dans cette entrée.");
                }
                $vusFab[$fab] = true;
                $existe = StockUnite::whereRaw('UPPER(numero_serie_fabricant) = ?', [$fab])->first();
                if ($existe) {
                    self::erreur("lignes.{$i}", "Article {$n} : ce numéro existe déjà (".self::libelleExistant($existe).').');
                }
            }
            if ($rev !== '') {
                if (isset($vusRev[$rev])) {
                    self::erreur("lignes.{$i}", "Article {$n} : le numéro revendeur {$rev} est saisi deux fois dans cette entrée.");
                }
                $vusRev[$rev] = true;
                $existe = StockUnite::whereRaw('UPPER(numero_revendeur) = ?', [$rev])->where('fournisseur_id', $entree->fournisseur_id)->first();
                if ($existe) {
                    self::erreur("lignes.{$i}", "Article {$n} : ce numéro revendeur existe déjà pour ce fournisseur (".self::libelleExistant($existe).').');
                }
            }
        }
    }

    private static function libelleExistant(StockUnite $u): string
    {
        return $u->statut === StockConst::U_VENDU && $u->date_vente
            ? 'unité vendue le '.$u->date_vente->format('d/m/Y')
            : 'unité '.str_replace('_', ' ', $u->statut).($u->date_entree ? ', entrée le '.$u->date_entree->format('d/m/Y') : '');
    }

    /**
     * Validation DG : le stock augmente (unités « non publiées »), le prix d'achat
     * est verrouillé, et pour l'achat-vente la dette fournisseur est créée.
     */
    public static function validerEntree(StockEntree $entree, User $dg): void
    {
        DB::transaction(function () use ($entree, $dg) {
            $entree = StockEntree::whereKey($entree->id)->lockForUpdate()->firstOrFail();
            if ($entree->statut !== 'a_valider') {
                self::erreur('statut', 'Cette entrée n’est pas en attente de validation.');
            }
            $entree->load('lignes.stockProduit');
            self::verifierNumeros($entree);

            $total = 0;
            if ($entree->type_transaction !== StockConst::SOUS_TRAITANCE) {
                foreach ($entree->lignes as $ligne) {
                    $quantite = $ligne->stockProduit->suivi_serie ? 1 : max(1, $ligne->quantite);
                    for ($k = 0; $k < $quantite; $k++) {
                        $unite = StockUnite::create([
                            'stock_produit_id' => $ligne->stock_produit_id,
                            'ligne_entree_id' => $ligne->id,
                            'entree_id' => $entree->id,
                            'fournisseur_id' => $entree->fournisseur_id,
                            'type_transaction' => $entree->type_transaction,
                            'numero_serie_fabricant' => $ligne->stockProduit->suivi_serie ? (StockConst::normaliserCode($ligne->numero_serie_fabricant) ?: null) : null,
                            'numero_revendeur' => $ligne->stockProduit->suivi_serie ? (StockConst::normaliserCode($ligne->numero_revendeur) ?: null) : null,
                            'photo_etiquette' => $ligne->photo_etiquette,
                            'prix_achat' => $ligne->prix_achat,
                            'prix_vente' => $ligne->prix_vente,
                            'frais_approche' => $ligne->frais_approche,
                            'couts_anterieurs' => 0,
                            'statut' => StockConst::U_EN_STOCK,
                            'lieu_id' => $entree->lieu_id,
                            'publie' => false,
                            'date_entree' => now(),
                        ]);
                        self::mouvementUnite(StockConst::M_ENTREE, $unite, [
                            'lieu_arrivee_id' => $entree->lieu_id,
                            'reference' => $entree->numero,
                            'motif' => 'Entrée fournisseur',
                            'fait_par' => $entree->saisi_par,
                            'valide_par' => $dg->id,
                        ]);
                    }
                    $total += $ligne->prix_achat * $quantite;
                }
            }

            if ($entree->type_transaction === StockConst::ACHAT_VENTE && $total > 0) {
                StockDetteFournisseur::create([
                    'fournisseur_id' => $entree->fournisseur_id,
                    'origine' => 'achat',
                    'entree_id' => $entree->id,
                    'montant' => $total,
                ]);
            }

            $entree->update(['statut' => 'validee', 'valide_par' => $dg->id, 'validee_le' => now()]);
        });
    }

    // ----------------------------------------------------------- distribution

    /**
     * « Publier » : les unités en stock non publiées deviennent visibles dans les
     * catalogues choisis. Le produit du catalogue de vente n'est jamais recréé :
     * s'il existe, seul son stock disponible augmente.
     */
    public static function publier(StockProduit $produit, array $catalogues, User $user): int
    {
        return DB::transaction(function () use ($produit, $catalogues, $user) {
            $unites = StockUnite::where('stock_produit_id', $produit->id)
                ->where('statut', StockConst::U_EN_STOCK)->where('publie', false)
                ->lockForUpdate()->get();

            $catalogue = $produit->produit_id ? Produit::withTrashed()->find($produit->produit_id) : null;
            $prixVente = (float) ($unites->max('prix_vente') ?: StockUnite::where('stock_produit_id', $produit->id)->max('prix_vente'));
            $prixAchat = (float) ($unites->max('prix_achat') ?: StockUnite::where('stock_produit_id', $produit->id)->max('prix_achat'));

            if (! $catalogue) {
                if ($prixVente <= 0) {
                    self::erreur('publier', 'Aucune entrée validée pour ce produit : rien à publier.');
                }
                $catalogue = Produit::create([
                    'fournisseur_id' => null, // produit d'Ordi'Space : la dette fournisseur est suivie par le stock
                    'categorie_id' => $produit->categorie_id,
                    'nom_produit' => trim($produit->marque.' '.$produit->modele),
                    'description' => $produit->nom,
                    'prix' => $prixAchat,
                    'prix_vente' => $prixVente,
                    'quantite_stock' => 0,
                    'statut_produit' => STATUT_PRODUIT_VALIDE,
                    'date_ajout' => now(),
                    'type_livraison' => TYPE_LIVRAISON_PHYSIQUE,
                    'duree_garantie_mois' => $produit->garantie_mois ?: null,
                    'processeur' => $produit->processeur,
                    'memoire_ram' => $produit->memoire_ram,
                    'stockage' => $produit->stockage,
                    'taille' => $produit->ecran,
                    'etat_produit' => $produit->etat,
                    'marque' => $produit->marque,
                ]);
                if ($produit->photo) {
                    \App\Models\ImageProduit::create([
                        'produit_id' => $catalogue->id,
                        'url_image' => $produit->photo,
                        'ordre_affichage' => 0,
                    ]);
                }
            } elseif ($catalogue->trashed()) {
                $catalogue->restore();
            }

            $produit->update([
                'produit_id' => $catalogue->id,
                'catalogues' => array_values(array_unique(array_merge($produit->catalogues ?? [], $catalogues))),
            ]);

            foreach ($unites as $unite) {
                $unite->update(['publie' => true]);
                self::mouvementUnite(StockConst::M_PUBLICATION, $unite, [
                    'lieu_depart_id' => $unite->lieu_id,
                    'motif' => 'Publié : '.implode(', ', $catalogues),
                    'fait_par' => $user->id,
                ]);
            }
            // Stock déjà au catalogue lors de la reprise : les unités saisies l'identifient
            // au lieu de s'y ajouter (le même appareil n'est pas compté deux fois).
            $produit->refresh();
            $absorbees = min($unites->count(), (int) $produit->quantite_catalogue_reprise);
            if ($absorbees > 0) {
                $produit->decrement('quantite_catalogue_reprise', $absorbees);
            }
            self::ajouterAuCatalogue($produit, $unites->count() - $absorbees);

            return $unites->count();
        });
    }

    // -------------------------------------------------------------- transferts

    /**
     * Départ d'un transfert : chaque unité suivie doit être scannée et disponible
     * dans le lieu de départ ; les accessoires se prennent en quantité.
     *
     * @param  array<int>  $uniteIds  unités suivies, déjà scannées côté écran
     * @param  array<int,int>  $quantites  stock_produit_id => quantité (accessoires)
     * @param  array<string>  $codes  codes scannés, recontrôlés ici
     */
    public static function creerTransfert(array $data, array $uniteIds, array $quantites, array $codes, User $user): StockTransfert
    {
        return DB::transaction(function () use ($data, $uniteIds, $quantites, $codes, $user) {
            $depart = (int) $data['lieu_depart_id'];
            $arrivee = (int) $data['lieu_arrivee_id'];
            if ($depart === $arrivee) {
                self::erreur('lieu_arrivee_id', 'Le lieu d’arrivée doit être différent du lieu de départ.');
            }
            self::verifierLieuNonFige($depart);

            $unites = StockUnite::with('stockProduit')->whereIn('id', $uniteIds)->lockForUpdate()->get();
            if ($unites->count() !== count(array_unique($uniteIds))) {
                self::erreur('unites', 'Une unité demandée est introuvable.');
            }
            $codesNormalises = array_map([StockConst::class, 'normaliserCode'], $codes);
            foreach ($unites as $u) {
                if ($u->lieu_id !== $depart || $u->statut !== StockConst::U_EN_STOCK) {
                    self::erreur('unites', "L’unité {$u->identifiant} n’est pas disponible dans le lieu de départ.");
                }
                if ($u->stockProduit->suivi_serie && ! collect($codesNormalises)->contains(fn ($c) => $u->correspondA($c))) {
                    self::erreur('unites', "L’unité {$u->identifiant} n’a pas été scannée.");
                }
            }
            foreach ($quantites as $produitId => $qte) {
                $qte = (int) $qte;
                if ($qte <= 0) {
                    continue;
                }
                $lot = StockUnite::where('stock_produit_id', $produitId)->where('lieu_id', $depart)
                    ->where('statut', StockConst::U_EN_STOCK)->whereNotIn('id', $unites->pluck('id'))
                    ->orderBy('date_entree')->orderBy('id')->limit($qte)->lockForUpdate()->get();
                if ($lot->count() < $qte) {
                    self::erreur('quantites', "Quantité demandée supérieure au disponible dans le lieu de départ ({$lot->count()}).");
                }
                $unites = $unites->merge($lot);
            }
            if ($unites->isEmpty()) {
                self::erreur('unites', 'Ajoutez au moins un article au transfert.');
            }

            $transfert = StockTransfert::create([
                'numero' => self::numero('TRF', StockTransfert::class),
                'lieu_depart_id' => $depart,
                'lieu_arrivee_id' => $arrivee,
                'motif' => $data['motif'],
                'transporte_par' => $data['transporte_par'],
                'cout_transport' => $data['cout_transport'] ?? null,
                'statut' => 'en_transit',
                'cree_par' => $user->id,
            ]);

            $part = ! empty($data['cout_transport']) ? round((float) $data['cout_transport'] / $unites->count(), 2) : 0;
            foreach ($unites as $u) {
                $transfert->lignes()->create(['stock_unite_id' => $u->id]);
                $u->update([
                    'statut' => StockConst::U_EN_TRANSIT,
                    'lieu_id' => $arrivee,
                    'couts_anterieurs' => $u->couts_anterieurs + $part,
                ]);
                self::mouvementUnite(StockConst::M_TRANSFERT_DEPART, $u, [
                    'lieu_depart_id' => $depart,
                    'lieu_arrivee_id' => $arrivee,
                    'reference' => $transfert->numero,
                    'motif' => 'Transporté par '.$data['transporte_par'],
                    'fait_par' => $user->id,
                ]);
            }
            // Les unités publiées en transit ne sont plus disponibles à la vente pendant le trajet.
            $unites->where('publie', true)->groupBy('stock_produit_id')
                ->each(fn ($groupe) => self::retirerDuCatalogue($groupe->first()->stockProduit, $groupe->count()));

            return $transfert;
        });
    }

    /**
     * Réception : chaque unité suivie reçue est scannée ; un article manquant ou
     * abîmé crée une déclaration à valider par le DG.
     *
     * @param  array<int,array{etat:string,motif?:string,photo?:string}>  $ecarts  stock_unite_id => écart
     */
    public static function recevoirTransfert(StockTransfert $transfert, array $codes, array $quantitesRecues, array $ecarts, User $user): void
    {
        DB::transaction(function () use ($transfert, $codes, $quantitesRecues, $ecarts, $user) {
            $transfert = StockTransfert::whereKey($transfert->id)->lockForUpdate()->firstOrFail();
            if ($transfert->statut !== 'en_transit') {
                self::erreur('statut', 'Ce transfert a déjà été réceptionné.');
            }
            $lignes = $transfert->lignes()->with('unite.stockProduit')->get();
            $codesNormalises = array_map([StockConst::class, 'normaliserCode'], $codes);

            foreach ($codesNormalises as $code) {
                if ($code !== '' && ! $lignes->contains(fn ($l) => $l->unite->correspondA($code))) {
                    self::erreur('codes', "L’unité {$code} ne fait pas partie de ce transfert.");
                }
            }

            // Accessoires : la quantité reçue par produit ; le reste est manquant.
            $restantsParProduit = collect($quantitesRecues)->map(fn ($q) => (int) $q);
            $avecEcart = false;
            $parProduitManquants = [];

            foreach ($lignes as $ligne) {
                $u = $ligne->unite;
                if (isset($ecarts[$u->id])) {
                    $etat = $ecarts[$u->id]['etat'] === 'abime' ? 'abime' : 'manquant';
                } elseif ($u->stockProduit->suivi_serie) {
                    $etat = collect($codesNormalises)->contains(fn ($c) => $u->correspondA($c)) ? 'recu' : 'manquant';
                } else {
                    $reste = $restantsParProduit->get($u->stock_produit_id, null);
                    if ($reste === null) {
                        $etat = 'recu'; // quantité non saisie : tout est reçu
                    } elseif ($reste > 0) {
                        $etat = 'recu';
                        $restantsParProduit[$u->stock_produit_id] = $reste - 1;
                    } else {
                        $etat = 'manquant';
                    }
                }

                $ligne->update([
                    'etat_reception' => $etat,
                    'motif_ecart' => $ecarts[$u->id]['motif'] ?? null,
                    'photo_ecart' => $ecarts[$u->id]['photo'] ?? null,
                ]);

                if ($etat === 'recu') {
                    $u->update(['statut' => StockConst::U_EN_STOCK, 'lieu_id' => $transfert->lieu_arrivee_id]);
                    self::mouvementUnite(StockConst::M_TRANSFERT_RECEPTION, $u, [
                        'lieu_depart_id' => $transfert->lieu_depart_id,
                        'lieu_arrivee_id' => $transfert->lieu_arrivee_id,
                        'reference' => $transfert->numero,
                        'motif' => 'Réception confirmée',
                        'fait_par' => $user->id,
                    ]);
                    if ($u->publie) {
                        self::ajouterAuCatalogue($u->stockProduit, 1);
                    }
                } else {
                    $avecEcart = true;
                    $parProduitManquants[$u->stock_produit_id][$etat][] = $u->id;
                }
            }

            foreach ($parProduitManquants as $produitId => $parEtat) {
                foreach ($parEtat as $etat => $ids) {
                    $motifSaisi = collect($ids)->map(fn ($id) => $ecarts[$id]['motif'] ?? null)->filter()->first();
                    $photo = collect($ids)->map(fn ($id) => $ecarts[$id]['photo'] ?? null)->filter()->first();
                    StockDeclaration::create([
                        'numero' => self::numero('DEC', StockDeclaration::class),
                        'type' => $etat === 'abime' ? 'casse' : 'perte',
                        'lieu_id' => $transfert->lieu_arrivee_id,
                        'stock_produit_id' => $produitId,
                        'unites' => $ids,
                        'quantite' => count($ids),
                        'motif' => "Écart à la réception du transfert {$transfert->numero} : "
                            .($etat === 'abime' ? 'article abîmé' : 'article manquant')
                            .($motifSaisi ? ". {$motifSaisi}" : '.'),
                        'photo' => $photo,
                        'valeur' => StockUnite::whereIn('id', $ids)->sum('prix_achat'),
                        'transfert_id' => $transfert->id,
                        'declare_par' => $user->id,
                    ]);
                }
            }

            $transfert->update([
                'statut' => $avecEcart ? 'recu_avec_ecart' : 'recu',
                'recu_par' => $user->id,
                'recu_le' => now(),
            ]);
        });
    }

    // ---------------------------------------------------------- déclarations

    /** Unités visées par une déclaration de sortie (casse, perte, vol, correction −, restitution). */
    public static function unitesPourDeclaration(StockDeclaration $d): Collection
    {
        if (! empty($d->unites)) {
            return StockUnite::with('stockProduit')->whereIn('id', $d->unites)->get();
        }

        return StockUnite::with('stockProduit')->where('stock_produit_id', $d->stock_produit_id)
            ->where('lieu_id', $d->lieu_id)->where('statut', StockConst::U_EN_STOCK)
            ->when($d->type === 'restitution', fn ($q) => $q->where('type_transaction', StockConst::DEPOT_VENTE))
            ->orderByDesc('date_entree')->limit($d->quantite)->get();
    }

    /** Le stock ne change qu'après le clic du DG sur « Valider ». */
    public static function validerDeclaration(StockDeclaration $d, User $dg): void
    {
        DB::transaction(function () use ($d, $dg) {
            $d = StockDeclaration::whereKey($d->id)->lockForUpdate()->firstOrFail();
            if ($d->statut !== 'a_valider') {
                self::erreur('statut', 'Cette déclaration a déjà été traitée.');
            }
            $produit = StockProduit::findOrFail($d->stock_produit_id);
            $type = $d->type;
            $ref = $d->numero;

            if ($type === 'correction_plus') {
                $quantite = $produit->suivi_serie ? 1 : max(1, $d->quantite);
                $prix = $d->prix_achat ?? (float) StockUnite::where('stock_produit_id', $produit->id)->avg('prix_achat');
                $prixVente = (float) StockUnite::where('stock_produit_id', $produit->id)->max('prix_vente') ?: $prix;
                $valeur = 0;
                for ($k = 0; $k < $quantite; $k++) {
                    $u = StockUnite::create([
                        'stock_produit_id' => $produit->id,
                        'type_transaction' => StockConst::ACHAT_VENTE,
                        'numero_serie_fabricant' => $produit->suivi_serie ? (StockConst::normaliserCode($d->numero_serie) ?: null) : null,
                        'prix_achat' => $prix,
                        'prix_vente' => $prixVente,
                        'statut' => StockConst::U_EN_STOCK,
                        'lieu_id' => $d->lieu_id,
                        'publie' => false,
                        'date_entree' => now(),
                    ]);
                    self::mouvementUnite(StockConst::M_CORRECTION_PLUS, $u, [
                        'lieu_arrivee_id' => $d->lieu_id, 'reference' => $ref, 'motif' => $d->motif,
                        'fait_par' => $d->declare_par, 'valide_par' => $dg->id,
                    ]);
                    $valeur += $prix;
                }
                $d->update(['statut' => 'validee', 'valide_par' => $dg->id, 'validee_le' => now(), 'valeur' => $valeur]);

                return;
            }

            $unites = self::unitesPourDeclaration($d);
            if ($unites->isEmpty() || (empty($d->unites) && $unites->count() < $d->quantite)) {
                self::erreur('quantite', 'Le stock du lieu ne contient plus assez d’articles pour cette déclaration.');
            }

            [$statut, $mouvement] = match ($type) {
                'casse' => [StockConst::U_SAV, StockConst::M_CASSE],
                'perte' => [StockConst::U_PERDU, StockConst::M_PERTE],
                'vol' => [StockConst::U_PERDU, StockConst::M_VOL],
                'restitution' => [StockConst::U_RESTITUE, StockConst::M_RESTITUTION],
                default => [StockConst::U_PERDU, StockConst::M_CORRECTION_MOINS],
            };

            $publiesDisponibles = 0;
            foreach ($unites as $u) {
                if ($type === 'restitution' && $u->type_transaction !== StockConst::DEPOT_VENTE) {
                    self::erreur('unites', "L’unité {$u->identifiant} n’est pas en dépôt-vente : elle ne peut pas être restituée.");
                }
                if ($u->publie && $u->statut === StockConst::U_EN_STOCK) {
                    $publiesDisponibles++;
                }
                $u->update(['statut' => $statut, 'lieu_id' => $statut === StockConst::U_SAV ? $u->lieu_id : null, 'publie' => false]);
                self::mouvementUnite($mouvement, $u, [
                    'quantite' => -1, 'lieu_depart_id' => $d->lieu_id, 'reference' => $ref, 'motif' => $d->motif,
                    'fait_par' => $d->declare_par, 'valide_par' => $dg->id,
                ]);
            }
            self::retirerDuCatalogue($produit, $publiesDisponibles);

            $d->update([
                'statut' => 'validee', 'valide_par' => $dg->id, 'validee_le' => now(),
                'unites' => $unites->pluck('id')->all(), 'valeur' => $unites->sum('prix_achat'),
            ]);
        });
    }

    /** Refus d'une déclaration d'écart de transfert : les unités entrent quand même au lieu d'arrivée. */
    public static function refuserDeclaration(StockDeclaration $d, User $dg, string $motif): void
    {
        DB::transaction(function () use ($d, $dg, $motif) {
            if ($d->statut !== 'a_valider') {
                self::erreur('statut', 'Cette déclaration a déjà été traitée.');
            }
            if ($d->transfert_id && ! empty($d->unites)) {
                foreach (StockUnite::with('stockProduit')->whereIn('id', $d->unites)->where('statut', StockConst::U_EN_TRANSIT)->get() as $u) {
                    $u->update(['statut' => StockConst::U_EN_STOCK, 'lieu_id' => $d->lieu_id]);
                    self::mouvementUnite(StockConst::M_TRANSFERT_RECEPTION, $u, [
                        'lieu_arrivee_id' => $d->lieu_id, 'reference' => $d->numero,
                        'motif' => 'Écart refusé par le DG : article remis en stock. '.$motif, 'fait_par' => $dg->id,
                    ]);
                    if ($u->publie) {
                        self::ajouterAuCatalogue($u->stockProduit, 1);
                    }
                }
            }
            $d->update(['statut' => 'refusee', 'motif_refus' => $motif, 'valide_par' => $dg->id, 'validee_le' => now()]);
        });
    }

    // ------------------------------------------------------------- quantités

    /**
     * Physique / réservé / disponible par produit et par lieu.
     *
     * @return array<int, array<int, array{physique:int,reserve:int,disponible:int,publie:int,valeur:float}>>
     */
    public static function quantitesParProduitEtLieu(?array $produitIds = null, ?array $lieuIds = null): array
    {
        $lignes = StockUnite::query()
            ->selectRaw('stock_produit_id, lieu_id, statut, publie, COUNT(*) as n, SUM(prix_achat) as valeur')
            ->whereIn('statut', StockConst::U_PHYSIQUES)
            ->when($produitIds !== null, fn ($q) => $q->whereIn('stock_produit_id', $produitIds))
            ->when($lieuIds !== null, fn ($q) => $q->whereIn('lieu_id', $lieuIds))
            ->groupBy('stock_produit_id', 'lieu_id', 'statut', 'publie')->get();

        $res = [];
        foreach ($lignes as $l) {
            $c = &$res[$l->stock_produit_id][$l->lieu_id];
            $c ??= ['physique' => 0, 'reserve' => 0, 'disponible' => 0, 'publie' => 0, 'valeur' => 0.0];
            $c['physique'] += $l->n;
            $c['valeur'] += (float) $l->valeur;
            if ($l->statut === StockConst::U_RESERVE) {
                $c['reserve'] += $l->n;
            } else {
                $c['disponible'] += $l->n;
                if ($l->publie) {
                    $c['publie'] += $l->n;
                }
            }
            unset($c);
        }

        return $res;
    }

    public static function lieuxActifs(): Collection
    {
        return StockLieu::where('statut', 'actif')->orderByRaw("CASE WHEN type = 'entrepot' THEN 0 ELSE 1 END")->orderBy('nom')->get();
    }
}
