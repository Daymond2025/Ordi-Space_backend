<?php

namespace App\Services\Stock;

use App\Models\Commande;
use App\Models\LigneCommande;
use App\Models\Produit;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockRetourClient;
use App\Models\Stock\StockUnite;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Gestionnaire de stock (fiche technique du 24/12/2026) : compteurs d'un produit,
 * argent, historique et actions de la fiche (numéros, défectueux, échange, perte).
 *
 * Règle : introduits = dépôt + points relais + réservés + en route + vendus
 *         + défectueux + pertes + restitués. Chaque unité est dans une seule case.
 * Les produits repris du catalogue sans unité identifiée comptent quand même :
 * leur stock du catalogue est « au dépôt sans numéro de série », leurs commandes
 * en cours sont « réservées », leurs ventes viennent des fiches colis.
 * Sous-traitance : le stock est chez le fournisseur, il n'entre pas dans nos chiffres.
 */
final class StockGestionService
{
    public const M_IDENTIFICATION = 'identification';
    public const M_ECHANGE = 'echange';
    public const M_REPARATION = 'reparation';

    private const STATUTS_EN_ROUTE = [StockConst::U_EN_TRANSIT, StockConst::U_CHEZ_LIVREUR, StockConst::U_RETOUR_ATTENDU];

    /**
     * Compteurs et argent de chaque produit.
     *
     * @return array<int, array<string, mixed>>
     */
    public static function compteurs(Collection $produits): array
    {
        $ids = $produits->pluck('id')->all();
        if (! $ids) {
            return [];
        }

        $unites = StockUnite::query()
            ->leftJoin('stock_lieux as l', 'l.id', '=', 'stock_unites.lieu_id')
            ->whereIn('stock_unites.stock_produit_id', $ids)
            ->selectRaw('stock_unites.stock_produit_id as pid, stock_unites.statut, l.type as lieu_type, stock_unites.publie, stock_unites.type_transaction as tt,
                COUNT(*) as n, SUM(stock_unites.prix_achat) as v,
                SUM(CASE WHEN stock_unites.numero_serie_fabricant IS NULL AND stock_unites.numero_revendeur IS NULL THEN 1 ELSE 0 END) as sans_numero')
            ->groupBy('stock_unites.stock_produit_id', 'stock_unites.statut', 'l.type', 'stock_unites.publie', 'stock_unites.type_transaction')
            ->get()->groupBy('pid');

        $colis = StockColis::query()->whereIn('stock_produit_id', $ids)
            ->selectRaw('stock_produit_id as pid, COUNT(*) as n, SUM(prix_vente) as ca,
                SUM(CASE WHEN marge_reelle IS NULL THEN 0 ELSE marge_reelle END) as ben,
                SUM(CASE WHEN marge_reelle IS NULL THEN 1 ELSE 0 END) as sans_marge,
                SUM(CASE WHEN stock_unite_id IS NULL THEN 1 ELSE 0 END) as hors_unite')
            ->groupBy('stock_produit_id')->get()->keyBy('pid');

        $catalogue = Produit::withTrashed()->whereIn('id', $produits->pluck('produit_id')->filter()->all())
            ->get(['id', 'fournisseur_id', 'mode_vente', 'prix', 'prix_vente', 'quantite_stock', 'statut_produit', 'deleted_at'])->keyBy('id');

        $enCours = LigneCommande::query()->join('commandes as c', 'c.id', '=', 'lignes_commande.commande_id')
            ->whereIn('lignes_commande.produit_id', $catalogue->keys()->all() ?: [0])
            ->whereNotIn('c.statut_commande', [STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE])
            ->selectRaw('lignes_commande.produit_id, SUM(lignes_commande.quantite) as q')
            ->groupBy('lignes_commande.produit_id')->pluck('q', 'lignes_commande.produit_id');

        $echanges = StockRetourClient::query()->join('stock_unites as u', 'u.id', '=', 'stock_retours_clients.stock_unite_id')
            ->where('stock_retours_clients.decision', 'echange')->whereIn('u.stock_produit_id', $ids)
            ->selectRaw('u.stock_produit_id as pid, COUNT(*) as n')->groupBy('u.stock_produit_id')->pluck('n', 'pid');

        $dernierPrix = StockUnite::query()->whereIn('stock_produit_id', $ids)
            ->whereIn('id', StockUnite::query()->selectRaw('MAX(id)')->whereIn('stock_produit_id', $ids)->groupBy('stock_produit_id'))
            ->pluck('prix_achat', 'stock_produit_id');

        $res = [];
        foreach ($produits as $p) {
            $g = $unites->get($p->id, collect());
            $somme = fn (callable $f, string $champ = 'n') => (float) $g->filter($f)->sum($champ);
            $n = fn (callable $f) => (int) $somme($f);

            $estDepot = fn ($r) => $r->lieu_type !== StockConst::LIEU_POINT_RELAIS;
            $depotIdentifie = $n(fn ($r) => $r->statut === StockConst::U_EN_STOCK && $estDepot($r));
            $relais = $n(fn ($r) => $r->statut === StockConst::U_EN_STOCK && ! $estDepot($r));
            $publiesEnStock = $n(fn ($r) => $r->statut === StockConst::U_EN_STOCK && $r->publie);
            $publiesDepot = $n(fn ($r) => $r->statut === StockConst::U_EN_STOCK && $r->publie && $estDepot($r));
            $reservesUnites = $n(fn ($r) => $r->statut === StockConst::U_RESERVE);
            $enRoute = $n(fn ($r) => in_array($r->statut, self::STATUTS_EN_ROUTE, true));
            $vendusUnites = $n(fn ($r) => $r->statut === StockConst::U_VENDU);
            $defectueux = $n(fn ($r) => $r->statut === StockConst::U_SAV);
            $pertes = $n(fn ($r) => $r->statut === StockConst::U_PERDU);
            $restitues = $n(fn ($r) => $r->statut === StockConst::U_RESTITUE);
            $sansNumero = (int) $g->filter(fn ($r) => $r->statut === StockConst::U_EN_STOCK)->sum('sans_numero');

            $cat = $p->produit_id ? $catalogue->get($p->produit_id) : null;
            $type = $cat?->typeTransactionStock();
            $sousTraitance = $type === StockConst::SOUS_TRAITANCE && $g->isEmpty();
            $catalogueActif = $cat && ! $cat->trashed() && $cat->statut_produit === STATUT_PRODUIT_VALIDE;
            $nonIdentifie = $cat ? max(0, (int) $cat->quantite_stock - $publiesEnStock) : 0;
            $chezFournisseur = $sousTraitance ? $nonIdentifie : 0;
            if ($sousTraitance) {
                $nonIdentifie = 0;
            }
            $reservesCatalogue = $cat && ! $sousTraitance ? max(0, (int) ($enCours[$cat->id] ?? 0) - $reservesUnites - $enRoute) : 0;

            $c = $colis->get($p->id);
            $vendus = (int) ($c->hors_unite ?? 0) + $vendusUnites;

            $depot = $depotIdentifie + $nonIdentifie;
            $reserves = $reservesUnites + $reservesCatalogue;
            $introduits = $depot + $relais + $reserves + $enRoute + $vendus + $defectueux + $pertes + $restitues;

            // Prix fournisseur = moyenne pondérée du stock au dépôt (chaque unité garde son prix d'arrivage).
            $auDepot = $g->filter(fn ($r) => in_array($r->statut, StockConst::U_PHYSIQUES, true) && $estDepot($r));
            $enGarde = $g->filter(fn ($r) => in_array($r->statut, StockConst::U_EN_GARDE, true));
            $prixFournisseur = match (true) {
                $auDepot->sum('n') > 0 => (float) $auDepot->sum('v') / (float) $auDepot->sum('n'),
                $enGarde->sum('n') > 0 => (float) $enGarde->sum('v') / (float) $enGarde->sum('n'),
                isset($dernierPrix[$p->id]) => (float) $dernierPrix[$p->id],
                $cat !== null && $cat->prix_vente !== null => (float) $cat->prix,
                default => null,
            };
            $prixVente = $cat ? (float) ($cat->prix_vente ?? $cat->prix) : null;

            $proprietaire = fn ($r) => $r->tt === StockConst::ACHAT_VENTE;
            $coutStock = $somme(fn ($r) => in_array($r->statut, StockConst::U_EN_GARDE, true) && $proprietaire($r), 'v');
            $acheteTotal = $somme($proprietaire, 'v');
            if ($nonIdentifie > 0 && $type === StockConst::ACHAT_VENTE && $prixFournisseur !== null) {
                $coutStock += $nonIdentifie * $prixFournisseur;
                $acheteTotal += $nonIdentifie * $prixFournisseur;
            }
            $disponibles = $depot + $relais;

            $res[$p->id] = [
                'introduits' => $introduits,
                'depot' => $depot,
                'depot_sans_numero' => $nonIdentifie + $sansNumero,
                'non_identifie' => $nonIdentifie,
                'relais' => $relais,
                'catalogue' => $catalogueActif ? $publiesDepot + $nonIdentifie : 0,
                'reserves' => $reserves,
                'en_route' => $enRoute,
                'vendus' => $vendus,
                'defectueux' => $defectueux,
                'echanges' => (int) ($echanges[$p->id] ?? 0),
                'pertes' => $pertes,
                'restitues' => $restitues,
                'chez_fournisseur' => $chezFournisseur,
                'disponibles' => $disponibles,
                'juste' => $introduits === $depot + $relais + $reserves + $enRoute + $vendus + $defectueux + $pertes + $restitues,
                'statut' => $disponibles <= 0 ? 'rupture' : ($disponibles <= (int) $p->seuil_alerte ? 'bas' : 'ok'),
                'publie' => $catalogueActif && ((int) $cat->quantite_stock > 0 || $publiesEnStock > 0),
                'type_transaction' => $g->sortByDesc('n')->first()?->tt ?? $type,
                'prix_vente' => $prixVente,
                // Argent (masqué par le contrôleur pour les rôles qui ne voient pas les prix d'achat)
                'prix_fournisseur' => $prixFournisseur !== null ? round($prixFournisseur) : null,
                'benefice' => round((float) ($c->ben ?? 0)),
                'ventes_sans_marge' => (int) ($c->sans_marge ?? 0),
                'total_ventes' => round((float) ($c->ca ?? 0)),
                'cout_stock' => round($coutStock),
                'achete_total' => round($acheteTotal),
                'valeur_pertes' => round($somme(fn ($r) => $r->statut === StockConst::U_PERDU, 'v')),
            ];
        }

        return $res;
    }

    public const CLES_ARGENT = ['prix_fournisseur', 'benefice', 'ventes_sans_marge', 'cout_stock', 'achete_total', 'valeur_pertes'];

    /** Somme des compteurs de plusieurs produits (stock général). */
    public static function cumul(array $compteurs): array
    {
        $cles = ['introduits', 'depot', 'depot_sans_numero', 'relais', 'catalogue', 'reserves', 'en_route', 'vendus', 'defectueux', 'echanges', 'pertes', 'restitues', 'chez_fournisseur', 'disponibles', 'benefice', 'ventes_sans_marge', 'total_ventes', 'cout_stock', 'achete_total', 'valeur_pertes'];
        $t = array_fill_keys($cles, 0);
        foreach ($compteurs as $c) {
            foreach ($cles as $k) {
                $t[$k] += $c[$k] ?? 0;
            }
        }
        $t['juste'] = collect($compteurs)->every(fn ($c) => $c['juste']);

        return $t;
    }

    // ------------------------------------------------------------- historique

    /**
     * Ventes (avec client) et autres mouvements, du plus récent au plus ancien.
     *
     * @param  bool  $voitClients  noms, téléphones et montants réservés aux personnes autorisées
     */
    public static function historique(?int $produitId, int $limite, bool $voitClients): array
    {
        $colis = StockColis::with('stockProduit', 'unite:id,numero_serie_fabricant,numero_revendeur', 'lieuSortie:id,nom,type')
            ->when($produitId, fn ($q) => $q->where('stock_produit_id', $produitId))
            ->orderByDesc('date_livraison')->orderByDesc('id')->limit($limite * 3)->get();

        $commandes = Commande::query()
            ->with('client.user:id,nom,prenom,telephone', 'commercial.user:id,nom,prenom', 'livraison.adresse.localite', 'canalVente')
            ->whereIn('id', $colis->pluck('commande_id')->filter()->unique())->get()->keyBy('id');

        $ventes = $colis->groupBy(fn ($c) => ($c->commande_id ?? 'x'.$c->id).'-'.$c->stock_produit_id)
            ->map(function (Collection $lot) use ($commandes, $voitClients) {
                $c = $lot->first();
                $cmd = $c->commande_id ? $commandes->get($c->commande_id) : null;
                $client = $cmd?->client?->user;
                $vendeur = $cmd?->commercial?->user;
                $lieu = $c->lieuSortie?->type === StockConst::LIEU_POINT_RELAIS
                    ? 'Point relais '.$c->lieuSortie->nom
                    : ($cmd?->livraison?->adresse?->libelleZone() ?: null);

                return [
                    'genre' => 'vente',
                    'date' => $c->date_livraison ?? $c->created_at,
                    'produit' => self::produitMini($c->stockProduit),
                    'quantite' => $lot->count(),
                    'commande_id' => $c->commande_id,
                    'client' => $voitClients ? (trim(($client?->prenom ?? '').' '.($client?->nom ?? '')) ?: null) : null,
                    'telephone' => $voitClients ? $client?->telephone : null,
                    'montant' => $voitClients ? round((float) $lot->sum('prix_vente')) : null,
                    'lieu' => $lieu,
                    'livre_le' => $cmd?->livraison?->date_livraison_effective ?? $c->date_livraison,
                    'vendeur' => $vendeur ? trim(($vendeur->prenom ?? '').' '.($vendeur->nom ?? '')) : ($cmd?->canalVente?->nom_canal ?? ($cmd ? 'Plateforme' : null)),
                    'numeros' => $lot->map(fn ($x) => $x->unite?->identifiant)->filter()->values(),
                    'origine' => $c->origine,
                ];
            })->values();

        $mouvements = StockMouvement::with('stockProduit', 'unite:id,numero_serie_fabricant,numero_revendeur', 'lieuDepart:id,nom,type', 'lieuArrivee:id,nom,type', 'faitPar:id,nom,prenom')
            ->when($produitId, fn ($q) => $q->where('stock_produit_id', $produitId))
            ->whereNotIn('type', [StockConst::M_LIVRAISON])
            ->orderByDesc('id')->limit($limite)->get()
            ->map(fn (StockMouvement $m) => [
                'genre' => 'mouvement',
                'date' => $m->created_at,
                'produit' => self::produitMini($m->stockProduit),
                'type' => $m->type,
                'quantite' => $m->quantite,
                'numero' => $m->unite?->identifiant,
                'de' => $m->lieuDepart?->nom,
                'vers' => $m->lieuArrivee?->nom,
                'motif' => $m->motif,
                'reference' => $m->reference,
                'commande_id' => $m->commande_id,
                'fait_par' => $m->faitPar ? trim(($m->faitPar->prenom ?? '').' '.($m->faitPar->nom ?? '')) : 'Automatique',
            ]);

        return $ventes->concat($mouvements)->sortByDesc(fn ($e) => (string) $e['date'])->take($limite)->values()->all();
    }

    private static function produitMini(?StockProduit $p): ?array
    {
        return $p ? ['id' => $p->id, 'nom' => $p->nom, 'photo_url' => $p->photo_url] : null;
    }

    // ---------------------------------------------------------------- unités

    /** Onglet Stock : une ligne par unité, avec son étiquette et, si vendue, son client. */
    public static function unites(StockProduit $produit, bool $voitClients): array
    {
        $unites = StockUnite::with('lieu:id,nom,type')->where('stock_produit_id', $produit->id)->orderByDesc('id')->limit(1000)->get();
        $commandes = Commande::query()->with('client.user:id,nom,prenom,telephone')
            ->whereIn('id', $unites->pluck('commande_id')->filter()->unique())->get()->keyBy('id');

        $lignes = $unites->map(function (StockUnite $u) use ($commandes, $voitClients) {
            $cmd = $u->commande_id ? $commandes->get($u->commande_id) : null;
            $client = $u->statut === StockConst::U_VENDU ? $cmd?->client?->user : null;

            return [
                'id' => $u->id,
                'numero' => $u->numero_serie_fabricant ?: $u->numero_revendeur,
                'etiquette' => self::etiquette($u),
                'lieu' => $u->lieu?->nom,
                'publie' => $u->publie,
                'commande_id' => $u->commande_id,
                'client' => $voitClients && $client ? trim(($client->prenom ?? '').' '.($client->nom ?? '')) : null,
                'telephone' => $voitClients ? $client?->telephone : null,
                'vendu_le' => $u->date_vente,
                'enregistre_le' => $u->date_entree ?? $u->created_at,
            ];
        });

        // Ventes sans unité identifiée (produits repris du catalogue) : vendues, numéro à renseigner.
        $horsUnite = StockColis::where('stock_produit_id', $produit->id)->whereNull('stock_unite_id')->orderByDesc('date_livraison')->limit(500)->get();
        $cmdHors = Commande::query()->with('client.user:id,nom,prenom,telephone')->whereIn('id', $horsUnite->pluck('commande_id')->filter()->unique())->get()->keyBy('id');
        $ventesHors = $horsUnite->groupBy(fn ($c) => $c->commande_id ?? 'x'.$c->id)->map(function ($lot) use ($cmdHors, $voitClients) {
            $c = $lot->first();
            $client = $c->commande_id ? $cmdHors->get($c->commande_id)?->client?->user : null;

            return [
                'id' => null,
                'numero' => null,
                'nombre' => $lot->count(),
                'etiquette' => 'vendu',
                'lieu' => null,
                'publie' => false,
                'commande_id' => $c->commande_id,
                'client' => $voitClients && $client ? trim(($client->prenom ?? '').' '.($client->nom ?? '')) : null,
                'telephone' => $voitClients ? $client?->telephone : null,
                'vendu_le' => $c->date_livraison,
                'enregistre_le' => null,
            ];
        })->values();

        return $lignes->concat($ventesHors)->values()->all();
    }

    /** Étiquettes de la fiche : en stock, point relais, réservé, vendu, défectueux, perdu, restitué. */
    public static function etiquette(StockUnite $u): string
    {
        return match (true) {
            $u->statut === StockConst::U_EN_STOCK && $u->lieu?->type === StockConst::LIEU_POINT_RELAIS => 'relais',
            $u->statut === StockConst::U_EN_STOCK => 'stock',
            $u->statut === StockConst::U_RESERVE, in_array($u->statut, self::STATUTS_EN_ROUTE, true) => 'reserve',
            $u->statut === StockConst::U_VENDU => 'vendu',
            $u->statut === StockConst::U_SAV => 'defectueux',
            $u->statut === StockConst::U_PERDU => 'perdu',
            default => 'restitue',
        };
    }

    // --------------------------------------------------------------- actions

    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => [$message]]);
    }

    /** Numéros normalisés, sans doublon ; chacun unique dans tout le stock. */
    public static function verifierNumeros(array $numeros, ?int $saufUniteId = null): array
    {
        $liste = collect($numeros)->map(fn ($n) => StockConst::normaliserCode($n))->filter()->unique()->values();
        foreach ($liste as $n) {
            if (strlen($n) > 100) {
                self::erreur('numeros', "Numéro trop long : {$n}");
            }
            $existe = StockUnite::query()->when($saufUniteId, fn ($q) => $q->whereKeyNot($saufUniteId))
                ->where(fn ($q) => $q->whereRaw('UPPER(numero_serie_fabricant) = ?', [$n])->orWhereRaw('UPPER(numero_revendeur) = ?', [$n]))
                ->with('stockProduit')->first();
            if ($existe) {
                self::erreur('numeros', "{$n} est déjà enregistré ({$existe->stockProduit?->nom}).");
            }
        }

        return $liste->all();
    }

    /**
     * « Ajouter des numéros » : d'abord aux unités du dépôt qui n'en ont pas (les plus
     * anciennes d'abord), puis aux unités du catalogue pas encore identifiées, qui
     * deviennent des unités du stock (publiées : elles sont déjà au catalogue).
     */
    public static function ajouterNumeros(StockProduit $produit, array $numeros, ?float $prixFournisseur, User $user): int
    {
        return DB::transaction(function () use ($produit, $numeros, $prixFournisseur, $user) {
            $produit = StockProduit::whereKey($produit->id)->lockForUpdate()->firstOrFail();
            $liste = self::verifierNumeros($numeros);
            if (! $liste) {
                self::erreur('numeros', 'Saisissez ou scannez au moins un numéro de série.');
            }
            $compteurs = self::compteurs(collect([$produit]))[$produit->id];

            $sansNumero = StockUnite::where('stock_produit_id', $produit->id)->where('statut', StockConst::U_EN_STOCK)
                ->whereNull('numero_serie_fabricant')->whereNull('numero_revendeur')
                ->orderBy('date_entree')->orderBy('id')->lockForUpdate()->get();
            if (count($liste) > $sansNumero->count() + $compteurs['non_identifie']) {
                self::erreur('numeros', count($liste).' numéros pour '.($sansNumero->count() + $compteurs['non_identifie']).' unité(s) au dépôt sans numéro.');
            }

            $cat = $produit->produit_id ? Produit::withTrashed()->find($produit->produit_id) : null;
            $prix = $prixFournisseur ?? $compteurs['prix_fournisseur'];
            $lieu = StockLieu::where('type', StockConst::LIEU_ENTREPOT)->where('statut', 'actif')->orderBy('id')->first();

            foreach ($liste as $i => $numero) {
                $u = $sansNumero[$i] ?? null;
                if ($u) {
                    $u->update(['numero_serie_fabricant' => $numero]);
                } else {
                    if ($prix === null) {
                        self::erreur('prix_fournisseur', 'Indiquez le prix fournisseur de ce produit.');
                    }
                    $u = StockUnite::create([
                        'stock_produit_id' => $produit->id,
                        'fournisseur_id' => $cat?->fournisseur_id,
                        'type_transaction' => $cat?->typeTransactionStock() ?? StockConst::ACHAT_VENTE,
                        'numero_serie_fabricant' => $numero,
                        'prix_achat' => $prix,
                        'prix_vente' => (float) ($cat?->prix_vente ?? $cat?->prix ?? $prix),
                        'statut' => StockConst::U_EN_STOCK,
                        'lieu_id' => $lieu?->id,
                        'publie' => true,
                        'date_entree' => now(),
                    ]);
                }
                StockService::mouvementUnite(self::M_IDENTIFICATION, $u, [
                    'quantite' => 0, 'lieu_arrivee_id' => $u->lieu_id, 'motif' => 'Numéro de série enregistré', 'fait_par' => $user->id,
                ]);
            }

            return count($liste);
        });
    }

    public static function modifierNumero(StockUnite $unite, string $numero, User $user): void
    {
        DB::transaction(function () use ($unite, $numero, $user) {
            $liste = self::verifierNumeros([$numero], $unite->id);
            if (! $liste) {
                self::erreur('numero', 'Le numéro est vide.');
            }
            $ancien = $unite->identifiant;
            $unite->update(['numero_serie_fabricant' => $liste[0]]);
            StockService::mouvementUnite(self::M_IDENTIFICATION, $unite, [
                'quantite' => 0, 'lieu_depart_id' => $unite->lieu_id, 'motif' => "Numéro modifié ({$ancien} → {$liste[0]})", 'fait_par' => $user->id,
            ]);
        });
    }

    /** Unités visées : celles cochées, sinon les plus anciennes du statut demandé (dépôt d'abord). */
    private static function choisirUnites(StockProduit $produit, array $ids, int $quantite, string $statut): Collection
    {
        $q = StockUnite::with('lieu')->where('stock_produit_id', $produit->id)->where('statut', $statut)->lockForUpdate();
        if ($ids) {
            $unites = $q->whereIn('id', $ids)->get();
            if ($unites->count() !== count(array_unique($ids))) {
                self::erreur('unites', 'Une unité choisie n’est plus disponible pour cette action.');
            }

            return $unites;
        }
        $unites = $q->orderByRaw('CASE WHEN lieu_id IS NULL THEN 0 ELSE 1 END')->orderBy('date_entree')->orderBy('id')->limit(max(1, $quantite))->get();
        if ($unites->count() < max(1, $quantite)) {
            self::erreur('quantite', 'Il n’y a que '.$unites->count().' unité(s) disponible(s) pour cette action.');
        }

        return $unites;
    }

    /** Défectueux : l'unité quitte le stock vendable (et le catalogue). */
    public static function declarerDefectueux(StockProduit $produit, array $ids, int $quantite, string $motif, User $user): int
    {
        return DB::transaction(function () use ($produit, $ids, $quantite, $motif, $user) {
            $unites = self::choisirUnites($produit, $ids, $quantite, StockConst::U_EN_STOCK);
            $publiees = $unites->where('publie', true)->count();
            foreach ($unites as $u) {
                $u->update(['statut' => StockConst::U_SAV, 'publie' => false]);
                StockService::mouvementUnite(StockConst::M_SAV, $u, [
                    'quantite' => -1, 'lieu_depart_id' => $u->lieu_id, 'motif' => 'Défectueux : '.$motif, 'fait_par' => $user->id, 'valide_par' => $user->id,
                ]);
            }
            StockService::retirerDuCatalogue($produit, $publiees);

            return $unites->count();
        });
    }

    /** Remettre en stock : une unité défectueuse réparée redevient vendable (à redistribuer). */
    public static function remettreEnStock(StockProduit $produit, array $ids, int $quantite, User $user): int
    {
        return DB::transaction(function () use ($produit, $ids, $quantite, $user) {
            $unites = self::choisirUnites($produit, $ids, $quantite, StockConst::U_SAV);
            foreach ($unites as $u) {
                $u->update(['statut' => StockConst::U_EN_STOCK]);
                StockService::mouvementUnite(self::M_REPARATION, $u, [
                    'quantite' => 1, 'lieu_arrivee_id' => $u->lieu_id, 'motif' => 'Réparé ou remplacé : remis en stock', 'fait_par' => $user->id,
                ]);
            }

            return $unites->count();
        });
    }

    /** Perte : l'argent est perdu au prix fournisseur ; l'unité sort définitivement. */
    public static function declarerPerte(StockProduit $produit, string $source, array $ids, int $quantite, string $motif, User $user): int
    {
        return DB::transaction(function () use ($produit, $source, $ids, $quantite, $motif, $user) {
            $statut = $source === 'defectueux' ? StockConst::U_SAV : StockConst::U_EN_STOCK;
            $unites = self::choisirUnites($produit, $ids, $quantite, $statut);
            $publiees = $unites->where('publie', true)->where('statut', StockConst::U_EN_STOCK)->count();
            foreach ($unites as $u) {
                $lieu = $u->lieu_id;
                $u->update(['statut' => StockConst::U_PERDU, 'publie' => false, 'lieu_id' => null]);
                StockService::mouvementUnite(StockConst::M_PERTE, $u, [
                    'quantite' => -1, 'lieu_depart_id' => $lieu, 'motif' => $motif, 'fait_par' => $user->id, 'valide_par' => $user->id,
                ]);
            }
            StockService::retirerDuCatalogue($produit, $publiees);

            return $unites->count();
        });
    }

    /**
     * Échange : l'appareil rendu devient défectueux, le client reçoit une autre unité
     * (même produit ou autre), reliée à la même commande.
     */
    public static function echanger(StockUnite $rendue, StockUnite $donnee, string $motif, User $user): void
    {
        DB::transaction(function () use ($rendue, $donnee, $motif, $user) {
            $rendue = StockUnite::with('stockProduit')->whereKey($rendue->id)->lockForUpdate()->firstOrFail();
            $donnee = StockUnite::with('stockProduit', 'lieu')->whereKey($donnee->id)->lockForUpdate()->firstOrFail();
            if ($rendue->statut !== StockConst::U_VENDU) {
                self::erreur('rendue', "L’unité {$rendue->identifiant} n’est pas vendue : elle ne peut pas être échangée.");
            }
            if ($donnee->statut !== StockConst::U_EN_STOCK) {
                self::erreur('donnee', "L’unité {$donnee->identifiant} n’est pas disponible.");
            }
            $lieuEntrepot = StockLieu::where('type', StockConst::LIEU_ENTREPOT)->where('statut', 'actif')->orderBy('id')->value('id');
            $reference = 'ECH-'.now()->format('ymdHis');

            $rendue->update(['statut' => StockConst::U_SAV, 'lieu_id' => $donnee->lieu_id ?? $lieuEntrepot]);
            StockService::mouvementUnite(self::M_ECHANGE, $rendue, [
                'quantite' => 0, 'lieu_arrivee_id' => $rendue->lieu_id, 'commande_id' => $rendue->commande_id, 'reference' => $reference,
                'motif' => 'Rendu par le client (défectueux) : '.$motif, 'fait_par' => $user->id,
            ]);
            StockRetourClient::create([
                'commande_id' => $rendue->commande_id, 'stock_unite_id' => $rendue->id, 'motif' => $motif,
                'etat_constate' => 'defectueux', 'decision' => 'echange', 'lieu_id' => $rendue->lieu_id, 'fait_par' => $user->id,
            ]);

            $lieuDonnee = $donnee->lieu_id;
            $etaitPubliee = $donnee->publie;
            $donnee->update([
                'statut' => StockConst::U_VENDU, 'commande_id' => $rendue->commande_id, 'publie' => false, 'lieu_id' => null,
                'date_vente' => now(), 'fin_garantie' => $rendue->fin_garantie,
            ]);
            StockService::mouvementUnite(self::M_ECHANGE, $donnee, [
                'quantite' => -1, 'lieu_depart_id' => $lieuDonnee, 'commande_id' => $rendue->commande_id, 'reference' => $reference,
                'motif' => "Donnée au client en échange de {$rendue->identifiant}", 'fait_par' => $user->id,
            ]);
            if ($etaitPubliee) {
                StockService::retirerDuCatalogue($donnee->stockProduit, 1);
            }
        });
    }
}
