<?php

namespace App\Services;

use App\Models\Commande;
use App\Models\Commercial;
use App\Models\TransactionPortefeuilleCommercial;
use Carbon\CarbonImmutable;

/**
 * Rapport des commissions des commerciaux (tableau de bord Admin) : par
 * commercial et par catégorie — interne (1 000 F par produit vendu) et
 * indépendant (2 500 F par défaut, réglable par produit).
 *
 * « Générée » = commissions des ventes de la période (commandes validées →
 * livrées, datées par date_commande) ; « créditée », « retirée » et
 * « solde » viennent du portefeuille (depuis toujours).
 */
class CommissionsCommerciauxRapport
{
    public function calculer(string $periode): array
    {
        $periode = in_array($periode, PerformanceCommerciaux::PERIODES, true) ? $periode : 'mois';
        ['debut' => $debut, 'fin' => $fin] = PerformanceCommerciaux::bornes($periode);

        $commerciaux = Commercial::with('user:id,nom,prenom,photo,statut_compte')
            ->where('type_commercial', TYPE_COMMERCIAL_HUMAIN)
            ->get()
            ->filter(fn (Commercial $c) => $c->user && $c->user->statut_compte !== STATUT_COMPTE_SUPPRIME)
            ->values();
        $ids = $commerciaux->pluck('user_id');

        $ventes = Commande::whereIn('commercial_id', $ids)
            ->whereIn('statut_commande', STATUTS_COMMISSION_COMMERCIAL_ACQUISE)
            ->when($debut, fn ($q) => $q->whereBetween('date_commande', [$debut, $fin]))
            ->with(['lignes.produit', 'commercial'])
            ->get()
            ->groupBy('commercial_id');

        $mouvements = TransactionPortefeuilleCommercial::whereIn('commercial_id', $ids)
            ->selectRaw('commercial_id, type, libelle, SUM(montant) as total')
            ->groupBy('commercial_id', 'type', 'libelle')
            ->get()
            ->groupBy('commercial_id');

        $lignes = $commerciaux->map(function (Commercial $c) use ($ventes, $mouvements) {
            $commandes = $ventes->get($c->user_id, collect());
            $produits = (int) $commandes->sum(fn (Commande $cmd) => $cmd->lignes->sum('quantite'));
            $generee = round((float) $commandes->sum(fn (Commande $cmd) => CommissionCommercial::montant($cmd, $c)), 2);
            $m = $mouvements->get($c->user_id, collect());
            $somme = fn (string $type, ?string $libelle = null) => round((float) $m
                ->where('type', $type)
                ->when($libelle, fn ($col) => $col->where('libelle', $libelle))
                ->sum('total'), 2);
            $independant = $c->estIndependant();

            return [
                'user_id' => $c->user_id,
                'nom' => $c->user->nom,
                'prenom' => $c->user->prenom,
                'photo' => $c->user->photo,
                'categorie_commercial' => $independant ? CATEGORIE_COMMERCIAL_INDEPENDANT : CATEGORIE_COMMERCIAL_INTERNE,
                'taux_reference' => $independant ? COMMISSION_COMMERCIAL_INDEPENDANT_DEFAUT : COMMISSION_COMMERCIAL_INTERNE,
                'ventes' => $commandes->count(),
                'produits_vendus' => $produits,
                'chiffre_affaires' => round((float) $commandes->sum('montant_total'), 2),
                'commission_generee' => $generee,
                'commission_par_produit' => $produits ? round($generee / $produits, 2) : 0,
                'commission_par_vente' => $commandes->count() ? round($generee / $commandes->count(), 2) : 0,
                'commission_creditee' => $somme(TYPE_TRANSACTION_PORTEFEUILLE_CREDIT),
                'commission_reprise' => $somme(TYPE_TRANSACTION_PORTEFEUILLE_DEBIT, 'Commande annulée'),
                'commission_retiree' => $somme(TYPE_TRANSACTION_PORTEFEUILLE_DEBIT, 'Retrait effectué'),
                'solde' => round((float) $c->solde_portefeuille, 2),
            ];
        })->sortByDesc('commission_generee')->values();

        $parCategorie = [];
        foreach ([CATEGORIE_COMMERCIAL_INTERNE, CATEGORIE_COMMERCIAL_INDEPENDANT] as $categorie) {
            $groupe = $lignes->where('categorie_commercial', $categorie);
            $vendeurs = $groupe->where('ventes', '>', 0)->count();
            $produits = (int) $groupe->sum('produits_vendus');
            $generee = round((float) $groupe->sum('commission_generee'), 2);
            $nbVentes = (int) $groupe->sum('ventes');

            $parCategorie[$categorie] = [
                'commerciaux' => $groupe->count(),
                'commerciaux_ayant_vendu' => $vendeurs,
                'taux_reference' => $categorie === CATEGORIE_COMMERCIAL_INDEPENDANT ? COMMISSION_COMMERCIAL_INDEPENDANT_DEFAUT : COMMISSION_COMMERCIAL_INTERNE,
                'ventes' => $nbVentes,
                'produits_vendus' => $produits,
                'chiffre_affaires' => round((float) $groupe->sum('chiffre_affaires'), 2),
                'commission_generee' => $generee,
                'commission_par_produit' => $produits ? round($generee / $produits, 2) : 0,
                'commission_par_vente' => $nbVentes ? round($generee / $nbVentes, 2) : 0,
                'commission_moyenne_par_commercial' => $vendeurs ? round($generee / $vendeurs, 2) : 0,
                // Poids de la commission dans le CA généré par la catégorie.
                'part_du_ca' => $groupe->sum('chiffre_affaires') > 0 ? round($generee / $groupe->sum('chiffre_affaires'), 4) : 0,
                'commission_creditee' => round((float) $groupe->sum('commission_creditee'), 2),
                'commission_retiree' => round((float) $groupe->sum('commission_retiree'), 2),
                'solde' => round((float) $groupe->sum('solde'), 2),
            ];
        }

        return [
            'periode' => [
                'cle' => $periode,
                'debut' => $debut?->toDateString(),
                'fin' => ($fin->greaterThan(CarbonImmutable::now()) ? CarbonImmutable::now() : $fin)->toDateString(),
            ],
            'totaux' => [
                'commission_generee' => round((float) $lignes->sum('commission_generee'), 2),
                'produits_vendus' => (int) $lignes->sum('produits_vendus'),
                'ventes' => (int) $lignes->sum('ventes'),
                'commission_creditee' => round((float) $lignes->sum('commission_creditee'), 2),
                'commission_retiree' => round((float) $lignes->sum('commission_retiree'), 2),
                'commission_reprise' => round((float) $lignes->sum('commission_reprise'), 2),
                'solde' => round((float) $lignes->sum('solde'), 2),
            ],
            'par_categorie' => $parCategorie,
            'par_commercial' => $lignes,
        ];
    }
}
