<?php

namespace App\Services\Stock;

use App\Models\Commande;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockLigneEntree;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockSortie;
use App\Models\Stock\StockSousTraitance;
use App\Models\Stock\StockUnite;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Lien commandes ↔ stock (cahier des charges §6) :
 *
 * | Statut de la commande | Effet sur le stock                                              |
 * | validée               | réserve les unités dans le lieu le plus proche du client        |
 * | en livraison          | sortie du lieu, l'unité passe « chez le livreur »               |
 * | livrée                | vente définitive, garantie, marge réelle du colis calculée      |
 * | annulée avant sortie  | réservation libérée                                             |
 * | livraison échouée     | retour au lieu d'origine, coût de la course rattaché à l'unité  |
 *
 * Seuls les produits du catalogue reliés à une fiche stock (stock_produits.produit_id)
 * sont concernés ; les autres commandes passent sans effet. Les erreurs du stock ne
 * bloquent jamais le circuit des commandes : elles sont journalisées.
 */
class StockCommandeService
{
    /** Point d'entrée du CommandeObserver. */
    public static function surChangementStatut(Commande $commande): void
    {
        try {
            DB::transaction(function () use ($commande) {
                match ($commande->statut_commande) {
                    STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION => self::reserver($commande),
                    STATUT_COMMANDE_EN_LIVRAISON => self::sortieAutomatique($commande),
                    STATUT_COMMANDE_LIVREE => self::finaliserLivraison($commande),
                    STATUT_COMMANDE_ANNULEE => self::annuler($commande),
                    default => null,
                };
            });
        } catch (Throwable $e) {
            report($e);
        }
    }

    // ------------------------------------------------------------ réservation

    public static function reserver(Commande $commande, ?User $auteur = null): ?StockSortie
    {
        $sortie = StockSortie::where('commande_id', $commande->id)->first();
        if ($sortie && ! in_array($sortie->statut, ['annulee'], true)) {
            return $sortie; // déjà traitée
        }

        $commande->loadMissing('lignes', 'livraison.adresse');
        $parProduit = StockProduit::whereIn('produit_id', $commande->lignes->pluck('produit_id')->filter())->get()->keyBy('produit_id');
        if ($parProduit->isEmpty()) {
            return null;
        }

        $lieuChoisi = null;
        $reservees = 0;
        foreach ($commande->lignes as $ligne) {
            $sp = $parProduit->get($ligne->produit_id);
            if (! $sp) {
                continue;
            }
            $quantite = max(1, (int) $ligne->quantite);

            $lieu = $lieuChoisi ?? self::lieuLePlusProche($commande, $sp, $quantite);
            $unites = $lieu ? self::unitesDisponibles($sp->id, $lieu->id, $quantite) : collect();
            if ($unites->count() < $quantite) {
                // Pas assez dans le lieu choisi : on complète ailleurs, à défaut sous-traitance.
                $autres = StockUnite::where('stock_produit_id', $sp->id)->where('statut', StockConst::U_EN_STOCK)
                    ->whereNotIn('id', $unites->pluck('id'))->orderByDesc('publie')->orderBy('date_entree')->orderBy('id')
                    ->limit($quantite - $unites->count())->lockForUpdate()->get();
                $unites = $unites->merge($autres);
            }

            foreach ($unites as $u) {
                $u->update(['statut' => StockConst::U_RESERVE, 'commande_id' => $commande->id]);
                StockService::mouvementUnite(StockConst::M_RESERVATION, $u, [
                    'quantite' => 0, 'lieu_depart_id' => $u->lieu_id, 'commande_id' => $commande->id,
                    'reference' => 'CMD-'.$commande->id, 'motif' => 'Réservation automatique (commande validée)',
                    'fait_par' => $auteur?->id,
                ]);
                $lieuChoisi ??= $u->lieu;
                $reservees++;
            }

            $manque = $quantite - $unites->count();
            if ($manque > 0) {
                self::creerSousTraitanceSiOffre($commande, $sp, $manque, (float) $ligne->prix_unitaire);
            }
        }

        if ($reservees === 0) {
            return null;
        }

        return StockSortie::updateOrCreate(['commande_id' => $commande->id], [
            'lieu_id' => $lieuChoisi?->id,
            'statut' => 'a_preparer',
            'frais_client' => (float) $commande->frais_livraison,
            'reservee_le' => now(),
            'controles' => null,
            'prete_le' => null,
            'remise_le' => null,
            'cloturee_le' => null,
        ]);
    }

    private static function unitesDisponibles(int $stockProduitId, int $lieuId, int $quantite): Collection
    {
        return StockUnite::with('lieu')->where('stock_produit_id', $stockProduitId)->where('lieu_id', $lieuId)
            ->where('statut', StockConst::U_EN_STOCK)->orderByDesc('publie')->orderBy('date_entree')->orderBy('id')
            ->limit($quantite)->lockForUpdate()->get();
    }

    /**
     * Le lieu le plus proche du client qui a le produit : par position GPS si
     * l'adresse du client en porte une (lien Maps), sinon même commune, sinon
     * l'entrepôt principal, sinon le lieu qui en a le plus.
     */
    public static function lieuLePlusProche(Commande $commande, StockProduit $sp, int $quantite = 1): ?StockLieu
    {
        $candidats = StockLieu::where('statut', 'actif')->get()
            ->filter(fn (StockLieu $l) => StockUnite::where('stock_produit_id', $sp->id)->where('lieu_id', $l->id)
                ->where('statut', StockConst::U_EN_STOCK)->count() >= $quantite)
            ->values();
        if ($candidats->isEmpty()) {
            return null;
        }

        $adresse = $commande->livraison?->adresse;
        [$lat, $lng] = self::coordonneesDepuisLien($adresse?->lien_maps);
        if ($lat !== null) {
            $avecGps = $candidats->filter(fn ($l) => $l->latitude !== null && $l->longitude !== null);
            if ($avecGps->isNotEmpty()) {
                return $avecGps->sortBy(fn ($l) => self::distanceKm($lat, $lng, $l->latitude, $l->longitude))->first();
            }
        }
        if ($adresse?->localite_id) {
            $memeCommune = $candidats->firstWhere('localite_id', $adresse->localite_id);
            if ($memeCommune) {
                return $memeCommune;
            }
        }

        return $candidats->firstWhere('type', StockConst::LIEU_ENTREPOT) ?? $candidats->first();
    }

    /** « …@5.3456,-4.0123… » ou « …q=5.3456,-4.0123… » → [lat, lng]. */
    public static function coordonneesDepuisLien(?string $lien): array
    {
        if ($lien && preg_match('/(-?\d{1,2}\.\d{3,}),\s*(-?\d{1,3}\.\d{3,})/', $lien, $m)) {
            return [(float) $m[1], (float) $m[2]];
        }

        return [null, null];
    }

    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $r = 6371;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);
        $a = sin($dLat / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($a)));
    }

    /** Dernière offre de sous-traitance validée pour ce produit (prix et fournisseur). */
    public static function offreSousTraitance(int $stockProduitId): ?StockLigneEntree
    {
        return StockLigneEntree::with('entree')->where('stock_produit_id', $stockProduitId)
            ->whereHas('entree', fn ($q) => $q->where('statut', 'validee')->where('type_transaction', StockConst::SOUS_TRAITANCE))
            ->orderByDesc('id')->first();
    }

    private static function creerSousTraitanceSiOffre(Commande $commande, StockProduit $sp, int $quantite, float $prixVente): void
    {
        $offre = self::offreSousTraitance($sp->id);
        if (! $offre || StockSousTraitance::where('commande_id', $commande->id)->where('stock_produit_id', $sp->id)->whereNotIn('statut', ['annulee', 'echouee'])->exists()) {
            return;
        }
        StockSousTraitance::create([
            'commande_id' => $commande->id,
            'stock_produit_id' => $sp->id,
            'fournisseur_id' => $offre->entree->fournisseur_id,
            'quantite' => $quantite,
            'prix_vente' => $prixVente > 0 ? $prixVente : $offre->prix_vente,
            'prix_fournisseur' => $offre->prix_achat,
            'statut' => 'a_envoyer',
        ]);
    }

    // ---------------------------------------------------- préparation / remise

    /** Unités réservées pour la commande (dans l'ordre d'identifiant). */
    public static function unitesDeCommande(int $commandeId, array $statuts): Collection
    {
        return StockUnite::with('stockProduit', 'lieu')->where('commande_id', $commandeId)->whereIn('statut', $statuts)->orderBy('id')->get();
    }

    /**
     * « Prêt » : chaque unité suivie est scannée et doit être exactement celle
     * réservée ; les quatre contrôles sont cochés.
     */
    public static function preparer(StockSortie $sortie, array $codes, array $controles, User $user): void
    {
        DB::transaction(function () use ($sortie, $codes, $controles, $user) {
            if ($sortie->statut !== 'a_preparer') {
                throw ValidationException::withMessages(['statut' => ['Cette commande n’est plus à préparer.']]);
            }
            $manquants = array_diff(StockConst::CONTROLES_SORTIE, array_keys(array_filter($controles)));
            if ($manquants) {
                throw ValidationException::withMessages(['controles' => ['Cochez tous les contrôles avant de déclarer la commande prête.']]);
            }
            $unites = self::unitesDeCommande($sortie->commande_id, [StockConst::U_RESERVE]);
            if ($unites->isEmpty()) {
                throw ValidationException::withMessages(['unites' => ['Aucune unité réservée pour cette commande.']]);
            }
            self::controlerScans($unites, $codes);

            $sortie->update(['statut' => 'prete', 'controles' => $controles, 'prete_par' => $user->id, 'prete_le' => now()]);
        });
    }

    private static function controlerScans(Collection $unites, array $codes): void
    {
        $codes = array_values(array_filter(array_map([StockConst::class, 'normaliserCode'], $codes)));
        foreach ($codes as $code) {
            if (! $unites->contains(fn ($u) => $u->correspondA($code))) {
                throw ValidationException::withMessages(['codes' => ["Cette unité ne correspond pas à la commande ({$code})."]]);
            }
        }
        foreach ($unites as $u) {
            if ($u->stockProduit->suivi_serie && ! collect($codes)->contains(fn ($c) => $u->correspondA($c))) {
                throw ValidationException::withMessages(['codes' => ["Scannez l’unité {$u->identifiant} réservée pour cette commande."]]);
            }
        }
    }

    /** « Remettre au livreur » : l'unité sort du lieu et passe « chez le livreur ». */
    public static function remettreAuLivreur(StockSortie $sortie, int $livreurId, ?float $fraisClient, float $coutLivreur, User $user): void
    {
        DB::transaction(function () use ($sortie, $livreurId, $fraisClient, $coutLivreur, $user) {
            if ($sortie->statut !== 'prete') {
                throw ValidationException::withMessages(['statut' => ['Préparez la commande (scan et contrôles) avant de la remettre au livreur.']]);
            }
            $sortie->update([
                'livreur_id' => $livreurId,
                'frais_client' => $fraisClient ?? $sortie->frais_client,
                'cout_livreur' => $coutLivreur,
                'remise_par' => $user->id,
            ]);
            self::sortir($sortie, $user, false);
        });
    }

    /** Sortie effective des unités réservées. */
    private static function sortir(StockSortie $sortie, ?User $user, bool $sansScan): void
    {
        foreach (self::unitesDeCommande($sortie->commande_id, [StockConst::U_RESERVE]) as $u) {
            $lieuOrigine = $u->lieu_id;
            $u->update(['statut' => StockConst::U_CHEZ_LIVREUR, 'livreur_id' => $sortie->livreur_id]);
            StockService::mouvementUnite(StockConst::M_SORTIE_VENTE, $u, [
                'quantite' => -1, 'lieu_depart_id' => $lieuOrigine, 'commande_id' => $sortie->commande_id,
                'reference' => 'CMD-'.$sortie->commande_id,
                'motif' => $sansScan ? 'Sortie automatique au passage « en livraison » (sans scan au lieu)' : 'Remise au livreur (unité scannée)',
                'fait_par' => $user?->id,
            ]);
        }
        $sortie->update([
            'statut' => 'chez_livreur',
            'remise_le' => now(),
            'sortie_sans_scan' => $sortie->sortie_sans_scan || $sansScan,
        ]);
    }

    /** La commande passe « en livraison » sans être passée par l'écran de préparation. */
    private static function sortieAutomatique(Commande $commande): void
    {
        $sortie = StockSortie::where('commande_id', $commande->id)->first() ?? self::reserver($commande);
        if (! $sortie || ! in_array($sortie->statut, ['a_preparer', 'prete'], true)) {
            return;
        }
        $commande->loadMissing('livraison');
        if (! $sortie->livreur_id && $commande->livraison?->livreur_id) {
            $sortie->livreur_id = $commande->livraison->livreur_id;
        }
        self::sortir($sortie, null, $sortie->statut !== 'prete');
    }

    // --------------------------------------------------------------- livraison

    /** Vente définitive : garantie démarrée, fiche colis (marge réelle), dette pour le dépôt-vente. */
    public static function finaliserLivraison(Commande $commande): void
    {
        $sortie = StockSortie::where('commande_id', $commande->id)->first();
        if ($sortie && in_array($sortie->statut, ['a_preparer', 'prete'], true)) {
            self::sortieAutomatique($commande);
            $sortie->refresh();
        }

        $commande->loadMissing('lignes', 'commercial', 'livraison');
        $unites = self::unitesDeCommande($commande->id, [StockConst::U_CHEZ_LIVREUR]);

        if ($sortie && $unites->isNotEmpty()) {
            $total = $unites->count();
            $surcoutTotal = $sortie->cout_livreur !== null
                ? max(0, (float) $sortie->cout_livreur - (float) ($sortie->frais_client ?? $commande->frais_livraison))
                : null;
            $lieu = $sortie->lieu;

            foreach ($unites as $u) {
                $ligne = $commande->lignes->firstWhere('produit_id', $u->stockProduit->produit_id);
                $prixVente = $ligne ? (float) $ligne->prix_unitaire : $u->prix_vente;
                $lieuSortie = $u->lieu ?? $lieu;

                $u->update([
                    'statut' => StockConst::U_VENDU,
                    'date_vente' => now(),
                    'fin_garantie' => $u->stockProduit->garantie_mois ? now()->addMonths($u->stockProduit->garantie_mois)->toDateString() : null,
                    'lieu_id' => null,
                ]);
                StockService::mouvementUnite(StockConst::M_LIVRAISON, $u, [
                    'quantite' => 0, 'lieu_depart_id' => $lieuSortie?->id, 'commande_id' => $commande->id,
                    'reference' => 'CMD-'.$commande->id, 'motif' => 'Livrée au client',
                ]);

                self::creerColis($commande, $u->stockProduit, [
                    'stock_unite_id' => $u->id,
                    'type_transaction' => $u->type_transaction,
                    'fournisseur_id' => $u->fournisseur_id,
                    'lieu' => $lieuSortie,
                    'livreur_id' => $sortie->livreur_id,
                    'prix_vente' => $prixVente,
                    'prix_achat' => $u->prix_achat,
                    'surcout' => $surcoutTotal !== null ? round($surcoutTotal / $total, 2) : null,
                    'couts_anterieurs' => round($u->couts_anterieurs + $u->frais_approche, 2),
                ]);

                if ($u->type_transaction === StockConst::DEPOT_VENTE && $u->fournisseur_id) {
                    StockDetteFournisseur::create([
                        'fournisseur_id' => $u->fournisseur_id, 'origine' => 'vente_depot',
                        'stock_unite_id' => $u->id, 'commande_id' => $commande->id, 'montant' => $u->prix_achat,
                    ]);
                }
            }
            $sortie->update(['statut' => 'livree', 'cloturee_le' => now()]);
        }

        // Sous-traitance encore ouverte : la livraison de la commande la clôt.
        foreach (StockSousTraitance::where('commande_id', $commande->id)->whereIn('statut', ['a_envoyer', 'envoyee', 'acceptee'])->get() as $st) {
            self::livrerSousTraitance($st, ['numero_serie' => null, 'frais_livraison' => null, 'frais_payes_par' => null]);
        }

        // Produits repris du catalogue vendus sans unité identifiée : la vente nourrit quand même marges et statistiques.
        StockRepriseService::colisPourVentesHorsStock($commande);
    }

    public static function livrerSousTraitance(StockSousTraitance $st, array $data): void
    {
        $st->update([
            'statut' => 'livree',
            'livree_le' => $data['livree_le'] ?? now(),
            'numero_serie' => $data['numero_serie'] ?? $st->numero_serie,
            'frais_livraison' => $data['frais_livraison'] ?? null,
            'frais_payes_par' => $data['frais_payes_par'] ?? null,
        ]);
        $commande = Commande::with('commercial', 'lignes')->find($st->commande_id);
        $surcout = null;
        if (($data['frais_payes_par'] ?? null) === 'ordispace' && $data['frais_livraison'] !== null) {
            $surcout = max(0, (float) $data['frais_livraison'] - (float) ($commande?->frais_livraison ?? 0));
        } elseif (in_array($data['frais_payes_par'] ?? null, ['client', 'fournisseur'], true)) {
            $surcout = 0.0;
        }
        for ($k = 0; $k < max(1, $st->quantite); $k++) {
            self::creerColis($commande, $st->stockProduit, [
                'sous_traitance_id' => $st->id,
                'type_transaction' => StockConst::SOUS_TRAITANCE,
                'fournisseur_id' => $st->fournisseur_id,
                'lieu' => null,
                'livreur_id' => null,
                'prix_vente' => $st->prix_vente,
                'prix_achat' => $st->prix_fournisseur,
                'surcout' => $surcout !== null ? round($surcout / max(1, $st->quantite), 2) : null,
                'couts_anterieurs' => 0.0,
            ]);
        }
        StockDetteFournisseur::create([
            'fournisseur_id' => $st->fournisseur_id, 'origine' => 'vente_sous_traitance',
            'commande_id' => $st->commande_id, 'montant' => $st->prix_fournisseur * max(1, $st->quantite),
        ]);
    }

    /** Fiche colis : prix de vente − prix d'achat − chaque coût réel (null = « Non disponible », non déduit). */
    private static function creerColis(?Commande $commande, StockProduit $sp, array $d): StockColis
    {
        $commercial = $commande?->commercial;
        $estCommercial = $commercial && ! $commercial->estAgentIa();
        $commission = 0.0;
        if ($estCommercial) {
            $commission = $commercial->estIndependant()
                ? (float) ($sp->produit?->commission_commercial_independant ?? StockConst::reglage('stock_commission_independant'))
                : StockConst::reglage('stock_commission_interne');
        }
        $lieu = $d['lieu'];
        $commissionRelais = $lieu ? $lieu->commissionPour((float) $d['prix_vente']) : 0.0;

        $circuit = $d['type_transaction'] === StockConst::SOUS_TRAITANCE
            ? 'sous_traitance'
            : ($estCommercial ? 'commercial_' : 'direct_').($lieu?->estPointRelais() ? 'relais' : 'entrepot');

        $couts = array_filter([$commission, $commissionRelais, $d['surcout'], $d['couts_anterieurs']], fn ($c) => $c !== null);
        $marge = round((float) $d['prix_vente'] - (float) $d['prix_achat'] - array_sum($couts), 2);

        return StockColis::create([
            'commande_id' => $commande?->id,
            'stock_unite_id' => $d['stock_unite_id'] ?? null,
            'sous_traitance_id' => $d['sous_traitance_id'] ?? null,
            'stock_produit_id' => $sp->id,
            'circuit' => $circuit,
            'type_transaction' => $d['type_transaction'],
            'fournisseur_id' => $d['fournisseur_id'],
            'commercial_id' => $estCommercial ? $commande->commercial_id : null,
            'lieu_sortie_id' => $lieu?->id,
            'livreur_id' => $d['livreur_id'],
            'prix_vente' => $d['prix_vente'],
            'prix_achat' => $d['prix_achat'],
            'commission_commercial' => $commission,
            'commission_point_relais' => $commissionRelais,
            'surcout_livraison' => $d['surcout'],
            'couts_anterieurs' => $d['couts_anterieurs'],
            'marge_reelle' => $marge,
            'date_livraison' => now(),
        ]);
    }

    // ----------------------------------------------------- échec / annulation

    /**
     * « Échec de livraison » : l'unité doit revenir au lieu d'origine (confirmé
     * par scan) ; le coût de la course non payée s'ajoute à ses coûts antérieurs.
     */
    public static function echecLivraison(StockSortie $sortie, string $motif, float $coutCourse, User $user): void
    {
        DB::transaction(function () use ($sortie, $motif, $coutCourse, $user) {
            if ($sortie->statut !== 'chez_livreur') {
                throw ValidationException::withMessages(['statut' => ['La commande n’est pas chez le livreur.']]);
            }
            $unites = self::unitesDeCommande($sortie->commande_id, [StockConst::U_CHEZ_LIVREUR]);
            $part = $unites->count() ? round($coutCourse / $unites->count(), 2) : 0;
            foreach ($unites as $u) {
                $u->update(['statut' => StockConst::U_RETOUR_ATTENDU, 'couts_anterieurs' => $u->couts_anterieurs + $part]);
                StockService::mouvementUnite(StockConst::M_ECHEC_LIVRAISON, $u, [
                    'quantite' => 0, 'lieu_arrivee_id' => $u->lieu_id, 'commande_id' => $sortie->commande_id,
                    'reference' => 'CMD-'.$sortie->commande_id,
                    'motif' => 'Échec de livraison ('.str_replace('_', ' ', $motif).'), course non payée : '.number_format($part, 0, ',', ' ').' FCFA',
                    'fait_par' => $user->id,
                ]);
            }
            $sortie->update(['statut' => 'echouee', 'motif_echec' => $motif, 'cout_course_echec' => $coutCourse, 'retour_confirme' => false]);
        });
    }

    /**
     * Le responsable du lieu confirme le retour par scan. L'unité redevient
     * réservée pour la commande (nouvelle tentative), ou libre si la commande est annulée.
     */
    public static function confirmerRetour(StockSortie $sortie, array $codes, User $user): void
    {
        DB::transaction(function () use ($sortie, $codes, $user) {
            $unites = self::unitesDeCommande($sortie->commande_id, [StockConst::U_RETOUR_ATTENDU]);
            if ($unites->isEmpty()) {
                throw ValidationException::withMessages(['unites' => ['Aucun retour en attente pour cette commande.']]);
            }
            self::controlerScans($unites, $codes);
            $annulee = Commande::whereKey($sortie->commande_id)->value('statut_commande') === STATUT_COMMANDE_ANNULEE;

            foreach ($unites as $u) {
                $u->update([
                    'statut' => $annulee ? StockConst::U_EN_STOCK : StockConst::U_RESERVE,
                    'commande_id' => $annulee ? null : $u->commande_id,
                    'livreur_id' => null,
                ]);
                StockService::mouvementUnite(StockConst::M_RETOUR, $u, [
                    'quantite' => 1, 'lieu_arrivee_id' => $u->lieu_id, 'commande_id' => $sortie->commande_id,
                    'reference' => 'CMD-'.$sortie->commande_id, 'motif' => 'Retour confirmé par scan au lieu d’origine',
                    'fait_par' => $user->id,
                ]);
            }
            $sortie->update([
                'retour_confirme' => true,
                'statut' => $annulee ? 'annulee' : 'a_preparer',
                'controles' => null, 'prete_le' => null, 'remise_le' => null,
                'cloturee_le' => $annulee ? now() : null,
            ]);
        });
    }

    private static function annuler(Commande $commande): void
    {
        $sortie = StockSortie::where('commande_id', $commande->id)->first();
        if ($sortie) {
            foreach (self::unitesDeCommande($commande->id, [StockConst::U_RESERVE]) as $u) {
                $u->update(['statut' => StockConst::U_EN_STOCK, 'commande_id' => null]);
                StockService::mouvementUnite(StockConst::M_LIBERATION, $u, [
                    'quantite' => 0, 'lieu_depart_id' => $u->lieu_id, 'commande_id' => $commande->id,
                    'reference' => 'CMD-'.$commande->id, 'motif' => 'Commande annulée avant sortie : réservation libérée',
                ]);
            }
            $chezLivreur = self::unitesDeCommande($commande->id, [StockConst::U_CHEZ_LIVREUR]);
            foreach ($chezLivreur as $u) {
                $u->update(['statut' => StockConst::U_RETOUR_ATTENDU]);
                StockService::mouvementUnite(StockConst::M_ECHEC_LIVRAISON, $u, [
                    'quantite' => 0, 'lieu_arrivee_id' => $u->lieu_id, 'commande_id' => $commande->id,
                    'reference' => 'CMD-'.$commande->id, 'motif' => 'Commande annulée alors que le colis était chez le livreur : retour à confirmer',
                ]);
            }
            $enRetour = self::unitesDeCommande($commande->id, [StockConst::U_RETOUR_ATTENDU])->isNotEmpty();
            $sortie->update($enRetour
                ? ['statut' => 'echouee', 'motif_echec' => $sortie->motif_echec ?? 'autre']
                : ['statut' => 'annulee', 'cloturee_le' => now()]);
        }

        StockSousTraitance::where('commande_id', $commande->id)->whereIn('statut', ['a_envoyer', 'envoyee', 'acceptee'])
            ->update(['statut' => 'annulee', 'motif' => 'Commande annulée']);
    }
}
