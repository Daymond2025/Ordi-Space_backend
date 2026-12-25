<?php

namespace App\Services\Comptabilite;

use App\Models\AbonnementGarantix;
use App\Models\AchatExterne;
use App\Models\AcompteConfirmation;
use App\Models\ApprovisionnementPartenaire;
use App\Models\Client;
use App\Models\Commande;
use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\Fournisseur;
use App\Models\Paiement;
use App\Models\RecruteurWallet;
use App\Models\RecruteurWalletTransaction;
use App\Models\RecruteurWithdrawalRequest;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\Stock\StockSortie;
use App\Models\TransactionPortefeuille;
use App\Models\TransactionPortefeuilleCommercial;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Models\User;
use App\Models\VenteBoutique;
use App\Services\PortefeuilleCommissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Comptabilité d'Ordi'Space, calculée uniquement à partir de ce que la
 * plateforme enregistre (rien n'est saisi à la main, rien n'est stocké :
 * tout est recalculé, donc toujours à jour).
 *
 * Deux vues complémentaires, alimentées par les mêmes écritures :
 *  - le résultat (ce qu'Ordi'Space gagne) : une vente compte le jour de sa
 *    livraison, avec sa part fournisseur et le coût d'achat du stock propre ;
 *    commissions et parrainage comptent quand ils sont réellement crédités
 *    (mêmes montants que les portefeuilles, reprises déduites) ;
 *  - la trésorerie (l'argent qui entre et qui sort) : encaissements des
 *    clients et partenaires, paiements aux fournisseurs, retraits.
 *
 * Choix pour ne jamais compter deux fois :
 *  - la part du fournisseur est celle réellement créditée sur son portefeuille
 *    quand le produit du catalogue lui est relié (la dette « vente dépôt /
 *    sous-traitance » du module stock reprend alors la même somme et est ignorée) ;
 *  - pour un produit publié par Ordi'Space (sans fournisseur au catalogue), le
 *    coût est le prix fournisseur relevé par le module stock sur chaque colis,
 *    quel que soit le circuit (achat ferme, dépôt-vente, sous-traitance) ;
 *    la dette correspondante est suivie et réglée depuis la comptabilité ;
 *  - une remise réduit la vente ; le parrainage est une charge au moment où
 *    le parrain est crédité (son solde reste une dette envers lui) ;
 *  - commissions (commercial, Boutique) : imputées à leur vente, le jour de sa
 *    livraison ; celle du commercial nette de ses ajustements par l'Admin. Une
 *    vente annulée ou supprimée disparaît donc avec sa commission (crédit et
 *    reprise s'annulent). Seul un mouvement de portefeuille commercial sans
 *    vente livrée restant non soldé est compté à sa propre date ;
 *  - livraison : le livreur garde les frais payés par le client (revenu puis
 *    charge du même montant), sauf si le module stock a relevé ce qu'il a
 *    réellement été payé pour la course ;
 *  - coûts relevés par le module stock sur chaque colis livré : commission du
 *    point relais, frais d'approche et courses échouées de l'unité.
 */
class ComptabiliteService
{
    public const PRODUIT = 'produit';
    public const CHARGE = 'charge';
    public const ENCAISSEMENT = 'encaissement';
    public const DECAISSEMENT = 'decaissement';

    /** Lignes du compte de résultat, dans l'ordre d'affichage. */
    public const RESULTAT = [
        'ventes' => ['Ventes de produits livrés', self::PRODUIT],
        'remises' => ['Remises accordées aux clients', self::CHARGE],
        'frais_livraison' => ['Frais de livraison facturés', self::PRODUIT],
        'part_fournisseurs' => ['Part reversée aux fournisseurs', self::CHARGE],
        'cout_achat' => ['Coût fournisseur des appareils du stock vendus', self::CHARGE],
        'cout_livraisons' => ['Livraisons reversées aux livreurs', self::CHARGE],
        'frais_stock' => ['Frais d’approche et courses échouées du stock', self::CHARGE],
        'cessions_partenaires' => ['Ventes aux partenaires (prix de cession)', self::PRODUIT],
        'commissions_externes' => ['Commissions sur les ventes externes des fournisseurs', self::PRODUIT],
        'garantix' => ['Abonnements Garantix', self::PRODUIT],
        'commissions_commerciaux' => ['Commissions des commerciaux', self::CHARGE],
        'commissions_points_relais' => ['Commissions des points relais', self::CHARGE],
        'commissions_livreurs' => ['Commissions des apporteurs d’affaires (Boutique)', self::CHARGE],
        'remuneration_recruteurs' => ['Rémunération des recruteurs', self::CHARGE],
        'parrainage' => ['Récompenses de parrainage', self::CHARGE],
        'bonus_offerts' => ['Bonus offerts aux clients', self::CHARGE],
        'frais_mobile_money' => ['Frais mobile money', self::CHARGE],
        'cartons' => ['Cartons et emballages', self::CHARGE],
        'montants_plus' => ['Montants en plus payés par les clients', self::PRODUIT],
        'charges_fixes' => ['Charges fixes (part des jours passés)', self::CHARGE],
        'depenses_variables' => ['Charges variables', self::CHARGE],
        'investissements_perdus' => ['Investissements et produits perdus', self::CHARGE],
        'pertes_annulation' => ['Pertes sur annulation', self::CHARGE],
    ];

    /** Lignes de trésorerie, dans l'ordre d'affichage. */
    public const TRESORERIE = [
        'encaissement_especes' => ['Ventes payées en espèces', self::ENCAISSEMENT],
        'encaissement_mobile' => ['Ventes payées par mobile money', self::ENCAISSEMENT],
        'encaissement_acomptes' => ['Acomptes de confirmation payés en ligne', self::ENCAISSEMENT],
        'encaissement_garantix' => ['Abonnements Garantix payés', self::ENCAISSEMENT],
        'encaissement_partenaires' => ['Paiements des partenaires', self::ENCAISSEMENT],
        'encaissement_commissions_externes' => ['Commissions externes réglées par les fournisseurs', self::ENCAISSEMENT],
        'paiement_fournisseurs' => ['Paiements aux fournisseurs', self::DECAISSEMENT],
        'paiement_fournisseurs_stock' => ['Règlements des fournisseurs du stock', self::DECAISSEMENT],
        'retraits_commerciaux' => ['Retraits des commerciaux', self::DECAISSEMENT],
        'retraits_apporteurs' => ['Retraits des apporteurs d’affaires', self::DECAISSEMENT],
        'retraits_recruteurs' => ['Retraits des recruteurs', self::DECAISSEMENT],
        'apports' => ['Argent ajouté à la main', self::ENCAISSEMENT],
        'retours_investissement' => ['Retours d’investissements', self::ENCAISSEMENT],
        'ajustements_caisse' => ['Ajustements après vérification', self::ENCAISSEMENT],
        'depenses_payees' => ['Dépenses payées', self::DECAISSEMENT],
        'charges_payees' => ['Charges fixes payées (avances comprises)', self::DECAISSEMENT],
        'investissements' => ['Investissements payés', self::DECAISSEMENT],
        'reglements' => ['Commissions, livraisons et autres sommes payées', self::DECAISSEMENT],
    ];

    /** Statuts d'un approvisionnement partenaire dont le paiement a été validé par l'Admin. */
    private const APPRO_PAYE = [STATUT_APPRO_PAIEMENT_VALIDE, STATUT_APPRO_EXPEDIE, STATUT_APPRO_RECU];

    // ================================================================ ventes

    /**
     * Ventes livrées sur la période, une ligne par commande, avec ce que
     * chacune rapporte réellement à Ordi'Space.
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function ventes(Carbon $debut, Carbon $fin): Collection
    {
        $commandes = Commande::query()
            ->select('commandes.*')
            ->selectRaw('COALESCE(livraisons.date_livraison_effective, commandes.updated_at) as date_livree')
            ->leftJoin('livraisons', 'livraisons.commande_id', '=', 'commandes.id')
            ->where('commandes.statut_commande', STATUT_COMMANDE_LIVREE)
            ->whereRaw('COALESCE(livraisons.date_livraison_effective, commandes.updated_at) BETWEEN ? AND ?', [$debut, $fin])
            ->with(['lignes.produit:id,nom_produit,fournisseur_id', 'lignes.produit.fournisseur:user_id,taux_commission', 'client.user:id,nom,prenom', 'commercial.user:id,nom,prenom', 'paiement', 'acompte', 'venteBoutique.livreur:id,nom,prenom', 'frais'])
            ->orderByDesc('date_livree')
            ->get();

        if ($commandes->isEmpty()) {
            return collect();
        }
        $ids = $commandes->pluck('id');

        $fournisseurs = TransactionPortefeuilleFournisseur::whereIn('commande_id', $ids)
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
            ->selectRaw('commande_id, SUM(montant) as montant, SUM(COALESCE(commission_prelevee, 0)) as commission')
            ->groupBy('commande_id')->get()->keyBy('commande_id');

        // Crédit, reprise et ajustements de l'Admin, imputés à leur commande.
        $commerciaux = self::mouvementsCommissionsCommerciaux()
            ->where(fn ($q) => $q->whereIn('commande_id', $ids)->orWhereIn('commande_ajustee_id', $ids))
            ->selectRaw('COALESCE(commande_id, commande_ajustee_id) as cle, SUM(CASE WHEN type = ? THEN montant ELSE -montant END) as montant', [TYPE_TRANSACTION_PORTEFEUILLE_CREDIT])
            ->groupByRaw('COALESCE(commande_id, commande_ajustee_id)')->pluck('montant', 'cle');

        // Coûts relevés par le module stock sur les colis livrés et leur sortie.
        $coutsColis = StockColis::whereIn('commande_id', $ids)
            ->selectRaw('commande_id, SUM(COALESCE(commission_point_relais, 0)) as relais, SUM(COALESCE(couts_anterieurs, 0)) as frais')
            ->groupBy('commande_id')->get()->keyBy('commande_id');
        $coursesLivreurs = StockSortie::whereIn('commande_id', $ids)->where('statut', 'livree')->whereNotNull('cout_livreur')
            ->selectRaw('commande_id, SUM(cout_livreur) as montant')->groupBy('commande_id')->pluck('montant', 'commande_id');

        $parrainages = TransactionPortefeuille::whereIn('commande_id', $ids)
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
            ->selectRaw('commande_id, SUM(montant) as montant')
            ->groupBy('commande_id')->pluck('montant', 'commande_id');

        // Coût fournisseur des colis de produits publiés par Ordi'Space (sans fournisseur au
        // catalogue, donc sans crédit de portefeuille) : achat ferme, dépôt-vente ou sous-traitance.
        $couts = StockColis::whereIn('stock_colis.commande_id', $ids)
            ->whereNotNull('stock_colis.prix_achat')
            ->join('stock_produits', 'stock_produits.id', '=', 'stock_colis.stock_produit_id')
            ->leftJoin('produits', 'produits.id', '=', 'stock_produits.produit_id')
            ->whereNull('produits.fournisseur_id')
            ->selectRaw('stock_colis.commande_id, SUM(stock_colis.prix_achat) as montant, COUNT(*) as unites')
            ->groupBy('stock_colis.commande_id')->get()->keyBy('commande_id');

        return $commandes->map(function (Commande $c) use ($fournisseurs, $commerciaux, $parrainages, $couts, $coutsColis, $coursesLivreurs) {
            $ventes = (float) $c->montant_total;
            $remise = (float) $c->montant_remise;
            $fc = $c->frais; // frais confirmés au passage « Livré et payé » (modifiables)
            // Livraison payée par le client : confirmée, sinon les frais de la commande.
            $frais = (float) ($fc?->livraison_client ?? $c->frais_livraison);
            // Part réellement créditée au fournisseur ; à défaut (commande livrée sans crédit),
            // estimée comme Commande::crediterFournisseursSiEligible() l'aurait calculée.
            $partEstimee = ! isset($fournisseurs[$c->id]) && $c->lignes->contains(fn ($l) => $l->produit?->fournisseur_id !== null);
            $partFournisseurs = $partEstimee
                ? round($c->lignes->filter(fn ($l) => $l->produit?->fournisseur_id !== null)->sum(fn ($l) => $l->prix_partenaire_unitaire !== null
                    ? (float) $l->prix_partenaire_unitaire * $l->quantite
                    : (float) $l->prix_unitaire * $l->quantite * (1 - (float) ($l->produit->fournisseur?->taux_commission ?? 0) / 100)), 2)
                : (float) ($fournisseurs[$c->id]->montant ?? 0);
            $coutAchat = (float) ($couts[$c->id]->montant ?? 0);
            $commissionCommercial = max(0.0, (float) ($commerciaux[$c->id] ?? 0));
            $commissionLivreur = (float) ($c->venteBoutique?->commission ?? 0);
            $parrainage = (float) ($parrainages[$c->id] ?? 0);
            // Le livreur garde les frais de livraison, sauf coût réel relevé par le module stock.
            $coutLivraison = round((float) ($fc?->cout_livreur ?? $coursesLivreurs[$c->id] ?? $c->frais_livraison), 2);
            $commissionRelais = round((float) ($fc?->commission_relais ?? $coutsColis[$c->id]->relais ?? 0), 2);
            $bonus = $fc?->coutBonus() ?? 0.0;
            $momo = (float) ($fc?->frais_mobile_money ?? 0);
            $carton = (float) ($fc?->carton ?? 0);
            $plus = (float) ($fc?->montant_plus ?? 0);
            $fraisStock = round((float) ($coutsColis[$c->id]->frais ?? 0), 2);

            // Unités de produits Ordi'Space vendues sans coût d'achat connu : le bénéfice est alors surestimé.
            $unitesPropres = $c->lignes->filter(fn ($l) => $l->produit && $l->produit->fournisseur_id === null)->sum('quantite');
            $unitesAvecCout = (int) ($couts[$c->id]->unites ?? 0);

            $encaisse = ($c->paiement && $c->paiement->statut_paiement === STATUT_PAIEMENT_CONFIRME ? (float) $c->paiement->montant : 0.0) + $c->acomptePaye();
            $aPayer = $ventes - $remise + $frais + $plus;

            return [
                'commande_id' => $c->id,
                'date' => Carbon::parse($c->getAttribute('date_livree'))->toIso8601String(),
                'client' => self::nom($c->client?->user),
                'commercial' => self::nom($c->commercial?->user),
                'livreur_boutique' => self::nom($c->venteBoutique?->livreur),
                'produits' => $c->lignes->map(fn ($l) => trim(($l->quantite > 1 ? $l->quantite.' × ' : '').($l->produit?->nom_produit ?? 'Produit supprimé')))->values(),
                'ventes' => $ventes,
                'remise' => $remise,
                'frais_livraison' => $frais,
                'part_fournisseurs' => $partFournisseurs,
                'commission_prelevee_fournisseurs' => (float) ($fournisseurs[$c->id]->commission ?? 0),
                'cout_achat' => $coutAchat,
                'commission_commercial' => $commissionCommercial,
                'commission_livreur' => $commissionLivreur,
                'parrainage' => $parrainage,
                'cout_livraison' => $coutLivraison,
                'commission_point_relais' => $commissionRelais,
                'frais_stock' => $fraisStock,
                'bonus' => $bonus,
                'bonus_detail' => $fc?->bonus ?? [],
                'frais_mobile_money' => $momo,
                'carton' => $carton,
                'montant_plus' => $plus,
                'frais_confirmes' => $fc !== null,
                // Fiche de la direction : départ = vente − fournisseur − bonus ; final = départ − frais de la commande.
                'benefice_depart' => round($ventes - $remise - $partFournisseurs - $coutAchat - $bonus, 2),
                'benefice' => round($ventes - $remise + $frais - $partFournisseurs - $coutAchat - $coutLivraison - $fraisStock
                    - $commissionCommercial - $commissionRelais - $commissionLivreur - $parrainage - $bonus - $momo - $carton + $plus, 2),
                'part_estimee' => $partEstimee,
                'cout_inconnu' => $unitesPropres > $unitesAvecCout,
                'montant_client' => $aPayer,
                'encaisse' => $encaisse,
                'reste_a_encaisser' => max(0.0, round($aPayer - $encaisse, 2)),
            ];
        })->values();
    }

    // ============================================================= écritures

    /**
     * Toutes les écritures de la période (résultat + trésorerie), chacune :
     * date, nature, categorie, libelle, tiers, commande_id, reference, montant (positif).
     *
     * @return Collection<int, array<string, mixed>>
     */
    public static function ecritures(Carbon $debut, Carbon $fin, ?Collection $ventes = null): Collection
    {
        $e = collect();
        $ajouter = function (string $categorie, $date, float $montant, string $libelle, ?string $tiers = null, ?int $commandeId = null, ?string $reference = null) use ($e) {
            if (round($montant, 2) == 0.0) {
                return;
            }
            $nature = (self::RESULTAT[$categorie] ?? self::TRESORERIE[$categorie])[1];
            $e->push([
                'date' => Carbon::parse($date)->toIso8601String(),
                'nature' => $nature,
                'categorie' => $categorie,
                'libelle_categorie' => (self::RESULTAT[$categorie] ?? self::TRESORERIE[$categorie])[0],
                'libelle' => $libelle,
                'tiers' => $tiers,
                'commande_id' => $commandeId,
                'reference' => $reference,
                'montant' => round($montant, 2),
            ]);
        };

        // ---- Résultat : ventes livrées et tout ce qu'elles coûtent.
        foreach ($ventes ?? self::ventes($debut, $fin) as $v) {
            $n = $v['commande_id'];
            $ajouter('ventes', $v['date'], $v['ventes'], "Vente commande #$n", $v['client'], $n);
            $ajouter('remises', $v['date'], $v['remise'], "Remise commande #$n", $v['client'], $n);
            $ajouter('frais_livraison', $v['date'], $v['frais_livraison'], "Livraison commande #$n", $v['client'], $n);
            $ajouter('part_fournisseurs', $v['date'], $v['part_fournisseurs'], "Part fournisseur commande #$n", null, $n);
            $ajouter('cout_achat', $v['date'], $v['cout_achat'], "Coût d’achat stock commande #$n", null, $n);
            $ajouter('cout_livraisons', $v['date'], $v['cout_livraison'] ?? 0, "Livraison reversée au livreur commande #$n", null, $n);
            $ajouter('frais_stock', $v['date'], $v['frais_stock'] ?? 0, "Frais d’approche / courses échouées commande #$n", null, $n);
            $ajouter('commissions_points_relais', $v['date'], $v['commission_point_relais'] ?? 0, "Commission point relais commande #$n", null, $n);
            $ajouter('commissions_commerciaux', $v['date'], $v['commission_commercial'], "Commission commande #$n", $v['commercial'], $n);
            $ajouter('commissions_livreurs', $v['date'], $v['commission_livreur'], "Commission Boutique commande #$n", $v['livreur_boutique'], $n);
            $ajouter('bonus_offerts', $v['date'], $v['bonus'] ?? 0, "Bonus offerts commande #$n", $v['client'], $n);
            $ajouter('frais_mobile_money', $v['date'], $v['frais_mobile_money'] ?? 0, "Frais mobile money commande #$n", null, $n);
            $ajouter('cartons', $v['date'], $v['carton'] ?? 0, "Carton commande #$n", null, $n);
            $ajouter('montants_plus', $v['date'], $v['montant_plus'] ?? 0, "Montant en plus commande #$n", $v['client'], $n);
        }

        // ---- Saisies à la main, pertes et charges fixes (ComptabiliteSaisies).
        ComptabiliteSaisies::ecritures($debut, $fin, $ajouter);

        // ---- Résultat : commissions et récompenses, telles que réellement créditées
        // (mêmes montants que les portefeuilles ; une reprise après annulation vient en déduction).
        // Commissions des commerciaux hors ventes livrées (celles-ci sont imputées à leur vente
        // ci-dessus) : seulement ce qui reste non soldé — ex. commande repassée de « livrée » à un
        // autre statut sans reprise, ou commande supprimée. Une vente annulée dont la commission
        // a été reprise (crédit − reprise = 0) n'apparaît pas.
        $livrees = Commande::where('statut_commande', STATUT_COMMANDE_LIVREE)->pluck('id')->flip();
        $mouvements = self::mouvementsCommissionsCommerciaux()->with('commercial.user:id,nom,prenom')
            ->whereBetween('date_transaction', [$debut, $fin])
            ->get()
            ->reject(fn ($t) => isset($livrees[$t->commande_id ?? $t->commande_ajustee_id ?? 0]));
        $commandesConcernees = $mouvements->map(fn ($t) => $t->commande_id ?? $t->commande_ajustee_id)->filter()->unique()->values();
        $soldes = $commandesConcernees->isEmpty() ? collect() : self::mouvementsCommissionsCommerciaux()
            ->where(fn ($q) => $q->whereIn('commande_id', $commandesConcernees)->orWhereIn('commande_ajustee_id', $commandesConcernees))
            ->selectRaw('COALESCE(commande_id, commande_ajustee_id) as cle, SUM(CASE WHEN type = ? THEN montant ELSE -montant END) as montant', [TYPE_TRANSACTION_PORTEFEUILLE_CREDIT])
            ->groupByRaw('COALESCE(commande_id, commande_ajustee_id)')->pluck('montant', 'cle');
        $mouvements
            ->filter(function ($t) use ($soldes) {
                $commandeId = $t->commande_id ?? $t->commande_ajustee_id;

                return $commandeId === null || round((float) ($soldes[$commandeId] ?? 0), 2) != 0.0;
            })
            ->each(function ($t) use ($ajouter) {
                $credit = $t->type === TYPE_TRANSACTION_PORTEFEUILLE_CREDIT;
                $commandeId = $t->commande_id ?? $t->commande_ajustee_id;
                $ref = $commandeId ? "commande #{$commandeId} (non livrée)" : 'commande supprimée';
                $libelle = $credit ? "Commission {$ref}" : "Reprise de commission — {$ref}";
                $ajouter('commissions_commerciaux', $t->date_transaction, $credit ? (float) $t->montant : -(float) $t->montant, $libelle, self::nom($t->commercial?->user), $commandeId);
            });

        TransactionPortefeuille::with('client.user:id,nom,prenom')
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->whereBetween('date_transaction', [$debut, $fin])->get()
            ->each(fn ($t) => $ajouter('parrainage', $t->date_transaction, (float) $t->montant, $t->motif ?: 'Récompense de parrainage', self::nom($t->client?->user), $t->commande_id));

        // ---- Résultat : autres revenus.
        ApprovisionnementPartenaire::with('partenaire:user_id,nom_boutique')
            ->whereIn('statut', self::APPRO_PAYE)->whereBetween('paiement_valide_le', [$debut, $fin])->get()
            ->each(function ($a) use ($ajouter) {
                $ajouter('cessions_partenaires', $a->paiement_valide_le, (float) $a->montant_total, "Approvisionnement {$a->reference}", $a->partenaire?->nom_boutique, null, $a->reference);
                $ajouter('encaissement_partenaires', $a->paiement_valide_le, (float) $a->montant_total, "Paiement approvisionnement {$a->reference}", $a->partenaire?->nom_boutique, null, $a->reference_paiement ?: $a->reference);
            });

        AchatExterne::with('fournisseur:user_id,nom_entreprise', 'produit:id,nom_produit')
            ->whereIn('statut', [STATUT_ACHAT_EXTERNE_EN_ATTENTE, STATUT_ACHAT_EXTERNE_PAYE])
            ->whereBetween('date_vente', [$debut->copy()->startOfDay(), $fin])->get()
            ->each(fn ($a) => $ajouter('commissions_externes', $a->date_vente, (float) $a->commission_due, 'Commission vente externe — '.($a->produit?->nom_produit ?? 'produit'), $a->fournisseur?->nom_entreprise, null, $a->reference_paiement));

        AchatExterne::with('fournisseur:user_id,nom_entreprise')
            ->where('statut', STATUT_ACHAT_EXTERNE_PAYE)->whereBetween('updated_at', [$debut, $fin])->get()
            ->each(fn ($a) => $ajouter('encaissement_commissions_externes', $a->updated_at, (float) $a->commission_due, 'Commission vente externe réglée', $a->fournisseur?->nom_entreprise, null, $a->reference_paiement));

        AbonnementGarantix::with('formule:id,nom,prix_annuel', 'client.user:id,nom,prenom')
            ->where('statut_paiement', STATUT_PAIEMENT_CONFIRME)->whereBetween('date_paiement', [$debut, $fin])->get()
            ->each(function ($a) use ($ajouter) {
                $prix = (float) ($a->formule?->prix_annuel ?? 0);
                $libelle = 'Garantix '.($a->formule?->nom ?? '');
                $ajouter('garantix', $a->date_paiement, $prix, trim($libelle), self::nom($a->client?->user), null, $a->reference_transaction);
                $ajouter('encaissement_garantix', $a->date_paiement, $prix, trim($libelle), self::nom($a->client?->user), null, $a->reference_transaction);
            });

        RecruteurWalletTransaction::with('wallet.recruteur:id,nom,prenom')
            ->whereIn('type', ['instant_commission', 'weekly_payment'])->whereBetween('created_at', [$debut, $fin])->get()
            ->each(fn ($t) => $ajouter('remuneration_recruteurs', $t->created_at, (float) $t->amount, $t->description ?: 'Rémunération recruteur', self::nom($t->wallet?->recruteur)));

        // ---- Trésorerie : encaissements des ventes.
        Paiement::with('commande.client.user:id,nom,prenom', 'livreur.user:id,nom,prenom')
            ->where('statut_paiement', STATUT_PAIEMENT_CONFIRME)->whereBetween('date_paiement', [$debut, $fin])->get()
            ->each(function ($p) use ($ajouter) {
                $especes = $p->mode_paiement === MODE_PAIEMENT_ESPECES;
                $libelle = "Paiement commande #{$p->commande_id}".($especes && $p->livreur ? ' (encaissé par '.self::nom($p->livreur?->user).')' : '');
                $ajouter($especes ? 'encaissement_especes' : 'encaissement_mobile', $p->date_paiement, (float) $p->montant, $libelle, self::nom($p->commande?->client?->user), $p->commande_id, $p->reference_transaction);
            });

        AcompteConfirmation::with('commande.client.user:id,nom,prenom')
            ->where('statut', STATUT_PAIEMENT_CONFIRME)->whereBetween('date_paiement', [$debut, $fin])->get()
            ->each(fn ($a) => $ajouter('encaissement_acomptes', $a->date_paiement, (float) $a->montant, "Acompte commande #{$a->commande_id}", self::nom($a->commande?->client?->user), $a->commande_id));

        // ---- Trésorerie : décaissements.
        StockDetteFournisseur::with('fournisseur:user_id,nom_entreprise')
            ->where('statut', 'payee')->whereBetween('payee_le', [$debut, $fin])->get()
            ->groupBy(fn ($d) => $d->fournisseur_id.'|'.$d->payee_le?->toIso8601String().'|'.$d->reference_paiement)
            ->each(function ($g) use ($ajouter) {
                $d = $g->first();
                $libelle = 'Règlement fournisseur du stock'.($g->count() > 1 ? " ({$g->count()} dettes)" : '').($d->mode_paiement ? " — {$d->mode_paiement}" : '');
                $ajouter('paiement_fournisseurs_stock', $d->payee_le, (float) $g->sum('montant'), $libelle, $d->fournisseur?->nom_entreprise, $g->count() === 1 ? $d->commande_id : null, $d->reference_paiement);
            });
        TransactionPortefeuilleFournisseur::with('fournisseur:user_id,nom_entreprise')
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->whereBetween('date_transaction', [$debut, $fin])->get()
            ->each(fn ($t) => $ajouter('paiement_fournisseurs', $t->date_transaction, (float) $t->montant, $t->motif ?: 'Paiement fournisseur', $t->fournisseur?->nom_entreprise, null, $t->reference_paiement));

        DemandeRetrait::with('user:id,nom,prenom,type_utilisateur')
            ->where('statut', STATUT_RETRAIT_VALIDE)->whereBetween('traite_le', [$debut, $fin])->get()
            ->each(function ($r) use ($ajouter) {
                $categorie = $r->user?->type_utilisateur === ROLE_COMMERCIAL ? 'retraits_commerciaux' : 'retraits_apporteurs';
                $ajouter($categorie, $r->traite_le, (float) $r->montant, "Retrait {$r->operateur}", self::nom($r->user), null, $r->reference);
            });

        RecruteurWithdrawalRequest::with('recruteur:id,nom,prenom')
            ->where('status', 'valide')->whereBetween('updated_at', [$debut, $fin])->get()
            ->each(fn ($r) => $ajouter('retraits_recruteurs', $r->updated_at, (float) $r->amount, "Retrait {$r->method}", self::nom($r->recruteur), null, $r->reference));

        return $e->sortByDesc('date')->values()->map(fn ($x, $i) => ['id' => $i + 1] + $x);
    }

    // ============================================================== synthèse

    /** Compte de résultat et trésorerie d'une période (à partir de ses écritures). */
    public static function totaux(Collection $ecritures, Collection $ventes): array
    {
        $parCategorie = $ecritures->groupBy('categorie')->map(fn ($g) => round($g->sum('montant'), 2));
        $m = fn (string $c) => (float) ($parCategorie[$c] ?? 0);

        $resultat = collect(self::RESULTAT)->map(fn ($d, $cle) => ['cle' => $cle, 'libelle' => $d[0], 'nature' => $d[1], 'montant' => $m($cle)])->values();
        $tresorerie = collect(self::TRESORERIE)->map(fn ($d, $cle) => ['cle' => $cle, 'libelle' => $d[0], 'nature' => $d[1], 'montant' => $m($cle)])->values();

        $caNet = $m('ventes') - $m('remises') + $m('frais_livraison');
        // Coûts directs des ventes : fournisseurs, achat du stock, courses des livreurs, frais du stock.
        $margeVentes = $caNet - $m('part_fournisseurs') - $m('cout_achat') - $m('cout_livraisons') - $m('frais_stock')
            - $m('bonus_offerts') - $m('frais_mobile_money') - $m('cartons') + $m('montants_plus');
        $revenus = $margeVentes + $m('cessions_partenaires') + $m('commissions_externes') + $m('garantix');
        $charges = $m('commissions_commerciaux') + $m('commissions_points_relais') + $m('commissions_livreurs') + $m('remuneration_recruteurs') + $m('parrainage');
        $depensesEntreprise = $m('charges_fixes') + $m('depenses_variables') + $m('investissements_perdus') + $m('pertes_annulation');
        $benefice = $revenus - $charges - $depensesEntreprise;
        // Fiche de la direction : bénéfice de départ (ventes − fournisseurs − bonus) puis bénéfice final (après les frais des commandes).
        $beneficeDepart = $m('ventes') - $m('remises') - $m('part_fournisseurs') - $m('cout_achat') - $m('bonus_offerts');
        $livraisonNotreCharge = $m('cout_livraisons') - $m('frais_livraison');
        $fraisCommandes = $m('commissions_commerciaux') + $m('commissions_points_relais') + $m('commissions_livreurs') + $m('parrainage')
            + $livraisonNotreCharge + $m('frais_mobile_money') + $m('cartons') + $m('frais_stock') - $m('montants_plus');
        $beneficeFinal = $beneficeDepart - $fraisCommandes;
        // Revenus hors ventes du catalogue : cessions aux partenaires, commissions externes, Garantix, moins les recruteurs.
        $autresRevenus = $m('cessions_partenaires') + $m('commissions_externes') + $m('garantix') - $m('remuneration_recruteurs');
        $encaissements = $tresorerie->where('nature', self::ENCAISSEMENT)->sum('montant');
        $decaissements = $tresorerie->where('nature', self::DECAISSEMENT)->sum('montant');
        $sansCout = $ventes->where('cout_inconnu', true);
        $estimees = $ventes->where('part_estimee', true);

        return [
            'resultat' => $resultat,
            'tresorerie' => $tresorerie,
            'chiffres' => [
                'commandes_livrees' => $ventes->count(),
                'volume_ventes' => round($m('ventes') + $m('cessions_partenaires') + $m('garantix'), 2),
                'chiffre_affaires_net' => round($caNet, 2),
                'marge_ventes' => round($margeVentes, 2),
                'revenus' => round($revenus, 2),
                'charges' => round($charges, 2),
                'benefice' => round($benefice, 2),
                'benefice_depart' => round($beneficeDepart, 2),
                'benefice_final' => round($beneficeFinal, 2),
                'livraison_notre_charge' => round($livraisonNotreCharge, 2),
                'frais_commandes' => round($fraisCommandes, 2),
                'autres_revenus' => round($autresRevenus, 2),
                'depenses_entreprise' => round($depensesEntreprise, 2),
                'taux_benefice' => $caNet > 0 ? round($benefice / $caNet * 100, 1) : null,
                'encaissements' => round($encaissements, 2),
                'decaissements' => round($decaissements, 2),
                'flux_net' => round($encaissements - $decaissements, 2),
                'ventes_sans_cout' => ['commandes' => $sansCout->count(), 'montant' => round($sansCout->sum('ventes'), 2)],
                'parts_estimees' => ['commandes' => $estimees->count(), 'montant' => round($estimees->sum('part_fournisseurs'), 2)],
            ],
        ];
    }

    /**
     * Argent restant à la veille de $debut : tous les encaissements moins tous
     * les décaissements enregistrés depuis le début de l'activité.
     */
    public static function soldeTresorerieAvant(Carbon $debut): float
    {
        $avant = $debut->copy()->subSecond();
        $flux = self::ecritures(Carbon::create(2000, 1, 1), $avant, collect())
            ->whereIn('nature', [self::ENCAISSEMENT, self::DECAISSEMENT]);

        return round($flux->where('nature', self::ENCAISSEMENT)->sum('montant') - $flux->where('nature', self::DECAISSEMENT)->sum('montant'), 2);
    }

    /**
     * Ajoute à chaque écriture le solde après elle, dans l'ordre chronologique :
     * `solde_tresorerie` (argent disponible) pour les entrées/sorties d'argent,
     * `resultat_cumule` (bénéfice de la période jusque-là) pour les produits/charges.
     * L'ordre d'affichage (plus récent d'abord) est conservé.
     */
    public static function avecSoldesCourants(Collection $ecritures, float $ouverture): Collection
    {
        $tresorerie = $ouverture;
        $resultat = 0.0;
        $soldes = [];
        foreach ($ecritures->sortBy([['date', 'asc'], ['id', 'desc']]) as $e) {
            $signe = in_array($e['nature'], [self::PRODUIT, self::ENCAISSEMENT], true) ? 1 : -1;
            if (in_array($e['nature'], [self::ENCAISSEMENT, self::DECAISSEMENT], true)) {
                $tresorerie = round($tresorerie + $signe * $e['montant'], 2);
                $soldes[$e['id']] = ['solde_tresorerie' => $tresorerie, 'resultat_cumule' => null];
            } else {
                $resultat = round($resultat + $signe * $e['montant'], 2);
                $soldes[$e['id']] = ['solde_tresorerie' => null, 'resultat_cumule' => $resultat];
            }
        }

        return $ecritures->map(fn ($e) => $e + $soldes[$e['id']])->values();
    }

    /** Bénéfice, revenus et flux mois par mois sur les 12 derniers mois (jusqu'à $fin). */
    public static function evolution(Carbon $fin): array
    {
        $debut = $fin->copy()->startOfMonth()->subMonths(11);
        $ventes = self::ventes($debut, $fin->copy()->endOfDay());
        $ecritures = self::ecritures($debut, $fin->copy()->endOfDay(), $ventes);
        $ecrituresParMois = $ecritures->groupBy(fn ($x) => substr($x['date'], 0, 7));
        $ventesParMois = $ventes->groupBy(fn ($x) => substr($x['date'], 0, 7));

        $mois = [];
        for ($d = $debut->copy(); $d->lte($fin); $d->addMonth()) {
            $cle = $d->format('Y-m');
            $t = self::totaux($ecrituresParMois[$cle] ?? collect(), $ventesParMois[$cle] ?? collect())['chiffres'];
            $mois[] = ['mois' => $cle, 'chiffre_affaires_net' => $t['chiffre_affaires_net'], 'revenus' => $t['revenus'], 'benefice' => $t['benefice'], 'encaissements' => $t['encaissements'], 'decaissements' => $t['decaissements']];
        }

        return $mois;
    }

    // ===================================================== dettes et créances

    /** Ce qu'Ordi'Space doit et ce qu'on lui doit, à la date du jour. */
    public static function engagements(): array
    {
        $fournisseurs = Fournisseur::where('solde_portefeuille', '>', 0)->orderByDesc('solde_portefeuille')
            ->get(['user_id', 'nom_entreprise', 'solde_portefeuille'])
            ->map(fn ($f) => ['id' => $f->user_id, 'nom' => $f->nom_entreprise, 'montant' => (float) $f->solde_portefeuille]);

        $commerciaux = Commercial::with('user:id,nom,prenom')->where('solde_portefeuille', '>', 0)->orderByDesc('solde_portefeuille')->get()
            ->map(fn ($c) => ['id' => $c->user_id, 'nom' => self::nom($c->user), 'montant' => (float) $c->solde_portefeuille]);

        $livreurs = User::whereIn('id', VenteBoutique::distinct()->pluck('livreur_id'))->get(['id', 'nom', 'prenom'])
            ->map(function ($u) {
                $r = PortefeuilleCommissions::resume($u);

                return ['id' => $u->id, 'nom' => self::nom($u), 'montant' => round($r['disponible'] + $r['retrait_en_cours'], 2)];
            })->filter(fn ($l) => $l['montant'] > 0)->sortByDesc('montant')->values();

        $recruteurs = RecruteurWallet::with('recruteur:id,nom,prenom')->whereRaw('instant_balance + weekly_balance > 0')->get()
            ->map(fn ($w) => ['id' => $w->recruteur_id, 'nom' => self::nom($w->recruteur), 'montant' => (float) ($w->instant_balance + $w->weekly_balance)])
            ->sortByDesc('montant')->values();

        $clients = (float) Client::sum('solde_portefeuille');

        $achatsStock = StockDetteFournisseur::with('fournisseur:user_id,nom_entreprise')->horsPortefeuille()->where('statut', 'due')->get()
            ->groupBy('fournisseur_id')
            ->map(fn ($g) => ['id' => $g->first()->fournisseur_id, 'nom' => $g->first()->fournisseur?->nom_entreprise, 'montant' => round($g->sum('montant'), 2)])->values();

        // À recevoir.
        $especes = Paiement::with('livreur.user:id,nom,prenom')->where('mode_paiement', MODE_PAIEMENT_ESPECES)
            ->where('statut_paiement', STATUT_PAIEMENT_CONFIRME)->whereNotNull('livreur_id')->whereNull('date_depot')->get();
        $especesParLivreur = $especes->groupBy('livreur_id')->map(fn ($g) => [
            'id' => $g->first()->livreur_id,
            'nom' => self::nom($g->first()->livreur?->user),
            'montant' => round($g->sum('montant'), 2),
            'paiements' => $g->count(),
            'en_retard' => $g->filter(fn ($p) => $p->date_limite_depot && $p->date_limite_depot->isPast())->count(),
        ])->sortByDesc('montant')->values();

        $nonSoldees = self::ventesNonSoldees();

        $externes = AchatExterne::with('fournisseur:user_id,nom_entreprise')->where('statut', STATUT_ACHAT_EXTERNE_EN_ATTENTE)->get()
            ->groupBy('fournisseur_id')
            ->map(fn ($g) => ['id' => $g->first()->fournisseur_id, 'nom' => $g->first()->fournisseur?->nom_entreprise, 'montant' => round($g->sum('commission_due'), 2)])->values();

        $partenaires = ApprovisionnementPartenaire::with('partenaire:user_id,nom_boutique')->where('statut', STATUT_APPRO_PAIEMENT_DECLARE)->get()
            ->map(fn ($a) => ['id' => $a->id, 'nom' => ($a->partenaire?->nom_boutique ?? 'Partenaire')." — {$a->reference}", 'montant' => (float) $a->montant_total]);

        $wave = Paiement::where('statut_paiement', STATUT_PAIEMENT_EN_ATTENTE);

        $bloc = fn (string $cle, string $libelle, Collection $lignes, string $aide) => [
            'cle' => $cle, 'libelle' => $libelle, 'aide' => $aide, 'montant' => round($lignes->sum('montant'), 2), 'lignes' => $lignes->values(),
        ];

        $aPayer = [
            $bloc('fournisseurs', 'Fournisseurs (ventes à leur reverser)', $fournisseurs, 'Solde des portefeuilles fournisseurs : ventes livrées pas encore payées.'),
            $bloc('achats_stock', 'Fournisseurs du stock (achats, dépôts, sous-traitance)', $achatsStock, 'Achats validés et ventes en dépôt-vente ou sous-traitance du module stock, pas encore réglés.'),
            $bloc('commerciaux', 'Commerciaux (commissions non retirées)', $commerciaux, 'Solde des portefeuilles des commerciaux, demandes de retrait en attente comprises.'),
            $bloc('apporteurs', 'Apporteurs d’affaires (commissions Boutique)', $livreurs, 'Commissions acquises non encore versées, demandes en attente comprises.'),
            $bloc('recruteurs', 'Recruteurs', $recruteurs, 'Soldes retirables et hebdomadaires des recruteurs.'),
            ['cle' => 'clients', 'libelle' => 'Clients (crédits de parrainage)', 'aide' => 'Crédits de parrainage accumulés par les clients.', 'montant' => round($clients, 2), 'lignes' => []],
        ];
        $aRecevoir = [
            $bloc('especes_livreurs', 'Espèces encore chez les livreurs', $especesParLivreur, 'Paiements en espèces encaissés par les livreurs et pas encore déposés.'),
            $bloc('ventes_non_soldees', 'Ventes livrées pas encore payées', $nonSoldees, 'Commandes livrées sans paiement confirmé pour la totalité.'),
            $bloc('commissions_externes', 'Commissions externes dues par les fournisseurs', $externes, 'Ventes déclarées hors plateforme dont la commission n’est pas encore réglée.'),
            $bloc('partenaires', 'Paiements de partenaires à valider', $partenaires, 'Approvisionnements dont le partenaire a déclaré le paiement.'),
        ];

        $retraitsEnAttente = DemandeRetrait::where('statut', STATUT_RETRAIT_EN_ATTENTE)->sum('montant')
            + RecruteurWithdrawalRequest::where('status', 'enattente')->sum('amount');

        return [
            'a_payer' => $aPayer,
            'a_recevoir' => $aRecevoir,
            'total_a_payer' => round(collect($aPayer)->sum('montant'), 2),
            'total_a_recevoir' => round(collect($aRecevoir)->sum('montant'), 2),
            'retraits_en_attente' => round((float) $retraitsEnAttente, 2),
            'paiements_en_ligne_en_attente' => ['nombre' => (clone $wave)->count(), 'montant' => round((float) $wave->sum('montant'), 2)],
        ];
    }

    /** Commandes livrées dont le client n'a pas encore tout payé (paiement confirmé + acompte). */
    public static function ventesNonSoldees(): Collection
    {
        return Commande::where('statut_commande', STATUT_COMMANDE_LIVREE)
            ->with('paiement', 'acompte', 'client.user:id,nom,prenom')
            ->get()
            ->map(function (Commande $c) {
                $paye = ($c->paiement && $c->paiement->statut_paiement === STATUT_PAIEMENT_CONFIRME ? (float) $c->paiement->montant : 0.0) + $c->acomptePaye();

                return ['id' => $c->id, 'nom' => "Commande #{$c->id} — ".(self::nom($c->client?->user) ?? 'client'), 'montant' => round($c->montantNet() - $paye, 2)];
            })
            ->filter(fn ($l) => $l['montant'] > 0.5)
            ->sortByDesc('montant')->values();
    }

    // ======================================================= commissions

    /** Commissions gagnées et retraits par bénéficiaire sur la période, et soldes du jour. */
    public static function commissions(Carbon $debut, Carbon $fin): array
    {
        $retraits = DemandeRetrait::with('user:id,nom,prenom,type_utilisateur')->whereBetween('created_at', [$debut, $fin])->get()
            ->map(fn ($r) => [
                'id' => 'r'.$r->id, 'date' => $r->created_at?->toIso8601String(), 'beneficiaire' => self::nom($r->user),
                'role' => $r->user?->type_utilisateur, 'montant' => (float) $r->montant, 'moyen' => $r->operateur,
                'statut' => $r->statut, 'reference' => $r->reference, 'traite_le' => $r->traite_le?->toIso8601String(),
            ])
            ->concat(RecruteurWithdrawalRequest::with('recruteur:id,nom,prenom')->whereBetween('created_at', [$debut, $fin])->get()
                ->map(fn ($r) => [
                    'id' => 'q'.$r->id, 'date' => $r->created_at?->toIso8601String(), 'beneficiaire' => self::nom($r->recruteur),
                    'role' => 'recruteur', 'montant' => (float) $r->amount, 'moyen' => $r->method,
                    'statut' => match ($r->status) { 'enattente' => STATUT_RETRAIT_EN_ATTENTE, 'valide' => STATUT_RETRAIT_VALIDE, 'refuse' => STATUT_RETRAIT_REFUSE, default => $r->status },
                    'reference' => $r->reference, 'traite_le' => $r->status === 'valide' ? $r->updated_at?->toIso8601String() : null,
                ]))
            ->sortByDesc('date')->values();

        $retire = fn (string $role) => round($retraits->where('role', $role)->where('statut', STATUT_RETRAIT_VALIDE)->sum('montant'), 2);
        $enAttente = fn (string $role) => round($retraits->where('role', $role)->where('statut', STATUT_RETRAIT_EN_ATTENTE)->sum('montant'), 2);

        $apporteurs = $retraits->whereIn('role', roles_apporteurs_affaire());
        $retireApporteurs = round($apporteurs->where('statut', STATUT_RETRAIT_VALIDE)->sum('montant'), 2);
        $attenteApporteurs = round($apporteurs->where('statut', STATUT_RETRAIT_EN_ATTENTE)->sum('montant'), 2);

        $credits = self::mouvementsCommissionsCommerciaux()->whereBetween('date_transaction', [$debut, $fin]);
        $commerciauxGagnes = (float) (clone $credits)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->sum('montant');
        // Reprises (annulation, suppression) et baisses décidées par l'Admin.
        $commerciauxRepris = (float) (clone $credits)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->sum('montant');

        $livreursGagnes = (float) VenteBoutique::whereHas('commande', fn ($q) => $q->whereIn('statut_commande', VenteBoutique::statutsCommandeAcquerantCommission())->whereBetween('date_validation', [$debut, $fin]))->sum('commission');

        $recruteursGagnes = (float) RecruteurWalletTransaction::whereIn('type', ['instant_commission', 'weekly_payment'])->whereBetween('created_at', [$debut, $fin])->sum('amount');

        $engagements = self::engagements();
        $solde = fn (string $cle) => collect($engagements['a_payer'])->firstWhere('cle', $cle)['montant'] ?? 0;

        return [
            'beneficiaires' => [
                ['cle' => 'commerciaux', 'libelle' => 'Commerciaux', 'gagne' => round($commerciauxGagnes - $commerciauxRepris, 2), 'repris' => round($commerciauxRepris, 2), 'retire' => $retire(ROLE_COMMERCIAL), 'en_attente' => $enAttente(ROLE_COMMERCIAL), 'solde' => $solde('commerciaux')],
                ['cle' => 'apporteurs', 'libelle' => 'Apporteurs d’affaires (livreurs, revendeurs, techniciens)', 'gagne' => round($livreursGagnes, 2), 'repris' => 0, 'retire' => $retireApporteurs, 'en_attente' => $attenteApporteurs, 'solde' => $solde('apporteurs')],
                ['cle' => 'recruteurs', 'libelle' => 'Recruteurs', 'gagne' => round($recruteursGagnes, 2), 'repris' => 0, 'retire' => $retire('recruteur'), 'en_attente' => $enAttente('recruteur'), 'solde' => $solde('recruteurs')],
            ],
            'retraits' => $retraits,
        ];
    }

    // ============================================================ outils

    /**
     * Mouvements de commission des commerciaux : tout leur portefeuille sauf les
     * vrais retraits Mobile Money (décaissements, comptés en trésorerie).
     * Une reprise garde ainsi sa place même si sa commande a été supprimée.
     */
    private static function mouvementsCommissionsCommerciaux(): \Illuminate\Database\Eloquent\Builder
    {
        return TransactionPortefeuilleCommercial::query()->where(fn ($q) => $q
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
            ->orWhere('libelle', '!=', LIBELLE_RETRAIT_COMMERCIAL));
    }

    public static function nom(?object $user): ?string
    {
        if (! $user) {
            return null;
        }
        $nom = trim(($user->prenom ?? '').' '.($user->nom ?? ''));

        return $nom !== '' ? $nom : null;
    }
}
