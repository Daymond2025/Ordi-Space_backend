<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commande;
use App\Models\Paiement;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Écran « Rapports » de l'Admin : l'activité commerciale sur une période
 * (par défaut le mois en cours), comparée à la période précédente de même durée.
 *
 * Trois montants, aux définitions fixes et affichées telles quelles à l'écran :
 * - commandé : total à payer des commandes passées sur la période, hors annulées ;
 * - livré    : total à payer des commandes passées sur la période et livrées ;
 * - encaissé : paiements confirmés reçus sur la période (date du paiement).
 */
class RapportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'date_debut' => ['nullable', 'date'],
            'date_fin' => ['nullable', 'date', 'after_or_equal:date_debut'],
        ]);

        $debut = isset($data['date_debut']) ? Carbon::parse($data['date_debut'])->startOfDay() : now()->startOfMonth();
        $fin = isset($data['date_fin']) ? Carbon::parse($data['date_fin'])->endOfDay() : now()->endOfDay();
        abort_if($debut->diffInDays($fin) > 731, 422, 'Période limitée à deux ans.');

        $duree = (int) ceil($debut->diffInDays($fin));
        $debutPrecedent = $debut->copy()->subDays(max($duree, 1));
        $finPrecedente = $debut->copy()->subSecond();

        $commandes = Commande::with([
            'lignes.produit:id,nom_produit,categorie_id', 'lignes.produit.categorie:id,nom_categorie',
            'livraison.adresse.localite', 'commercial.user:id,nom,prenom', 'venteBoutique:id,commande_id,livreur_id',
            'canalVente', 'creePar:id,type_utilisateur',
        ])->whereBetween('date_commande', [$debut, $fin])->get();

        $precedentes = Commande::whereBetween('date_commande', [$debutPrecedent, $finPrecedente])
            ->get(['id', 'statut_commande', 'montant_total', 'montant_remise', 'frais_livraison']);

        return $this->success([
            'periode' => ['debut' => $debut->toDateString(), 'fin' => $fin->toDateString(), 'jours' => $duree],
            'periode_precedente' => ['debut' => $debutPrecedent->toDateString(), 'fin' => $finPrecedente->toDateString()],
            'indicateurs' => $this->indicateurs($commandes, $debut, $fin),
            'precedent' => $this->indicateurs($precedentes, $debutPrecedent, $finPrecedente, false),
            'par_statut' => $commandes->countBy('statut_commande'),
            'evolution' => $this->evolution($commandes, $debut, $fin),
            'top_produits' => $this->topProduits($commandes),
            'par_categorie' => $this->parCategorie($commandes),
            'par_ville' => $this->parVille($commandes),
            'par_commercial' => $this->parCommercial($commandes),
            'par_origine' => $this->parOrigine($commandes),
        ]);
    }

    private function indicateurs(Collection $commandes, Carbon $debut, Carbon $fin, bool $complet = true): array
    {
        $valides = $commandes->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE);
        $livrees = $commandes->where('statut_commande', STATUT_COMMANDE_LIVREE);
        $commande = round($valides->sum(fn (Commande $c) => $c->montantNet()), 2);

        $base = [
            'commandes' => $commandes->count(),
            'livrees' => $livrees->count(),
            'annulees' => $commandes->where('statut_commande', STATUT_COMMANDE_ANNULEE)->count(),
            'montant_commande' => $commande,
            'montant_livre' => round($livrees->sum(fn (Commande $c) => $c->montantNet()), 2),
            'montant_encaisse' => (float) Paiement::where('statut_paiement', STATUT_PAIEMENT_CONFIRME)
                ->whereBetween('date_paiement', [$debut, $fin])->sum('montant'),
            'panier_moyen' => $valides->count() ? round($commande / $valides->count()) : 0,
            'taux_annulation' => $commandes->count() ? round(100 * $commandes->where('statut_commande', STATUT_COMMANDE_ANNULEE)->count() / $commandes->count(), 1) : 0,
            'taux_livraison' => $valides->count() ? round(100 * $livrees->count() / $valides->count(), 1) : 0,
            'nouveaux_clients' => User::where('type_utilisateur', ROLE_CLIENT)->whereBetween('created_at', [$debut, $fin])->count(),
        ];

        if ($complet) {
            $base['produits_vendus'] = (int) $valides->sum(fn (Commande $c) => $c->lignes->sum('quantite'));
            // Commission créditée aux commerciaux : à la livraison uniquement.
            $base['commission_commerciaux'] = round((float) $livrees->sum('commission_commercial'), 2);
            $base['clients_acheteurs'] = $valides->pluck('client_id')->unique()->count();
        }

        return $base;
    }

    private function evolution(Collection $commandes, Carbon $debut, Carbon $fin): array
    {
        // Au-delà de deux mois, un point par mois reste lisible ; sinon un point par jour.
        $parMois = $debut->diffInDays($fin) > 62;
        $cle = fn ($date) => Carbon::parse($date)->format($parMois ? 'Y-m' : 'Y-m-d');
        $groupes = $commandes->groupBy(fn (Commande $c) => $cle($c->date_commande));

        $points = [];
        $curseur = $debut->copy();
        while ($curseur <= $fin) {
            $k = $curseur->format($parMois ? 'Y-m' : 'Y-m-d');
            $liste = $groupes->get($k, collect());
            $points[] = [
                'date' => $k,
                'commandes' => $liste->count(),
                'montant_commande' => round($liste->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)->sum(fn (Commande $c) => $c->montantNet()), 2),
                'montant_livre' => round($liste->where('statut_commande', STATUT_COMMANDE_LIVREE)->sum(fn (Commande $c) => $c->montantNet()), 2),
            ];
            $parMois ? $curseur->addMonthNoOverflow()->startOfMonth() : $curseur->addDay();
        }

        return ['granularite' => $parMois ? 'mois' : 'jour', 'points' => $points];
    }

    private function lignesValides(Collection $commandes): Collection
    {
        return $commandes->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)->flatMap(fn (Commande $c) => $c->lignes);
    }

    private function topProduits(Collection $commandes): array
    {
        return $this->lignesValides($commandes)
            ->groupBy('produit_id')
            ->map(fn (Collection $lignes) => [
                'produit_id' => $lignes->first()->produit_id,
                'nom' => $lignes->first()->produit?->nom_produit ?? 'Produit supprimé',
                'quantite' => (int) $lignes->sum('quantite'),
                'montant' => round($lignes->sum(fn ($l) => (float) $l->prix_unitaire * $l->quantite), 2),
            ])
            ->sortByDesc('montant')->take(10)->values()->all();
    }

    private function parCategorie(Collection $commandes): array
    {
        return $this->lignesValides($commandes)
            ->groupBy(fn ($l) => $l->produit?->categorie?->nom_categorie ?? 'Sans catégorie')
            ->map(fn (Collection $lignes, $nom) => [
                'nom' => $nom,
                'quantite' => (int) $lignes->sum('quantite'),
                'montant' => round($lignes->sum(fn ($l) => (float) $l->prix_unitaire * $l->quantite), 2),
            ])
            ->sortByDesc('montant')->take(8)->values()->all();
    }

    private function parVille(Collection $commandes): array
    {
        return $commandes->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)
            ->groupBy(fn (Commande $c) => $c->livraison?->adresse?->localite?->nom ?? $c->livraison?->adresse?->ville ?? 'Non renseigné')
            ->map(fn (Collection $liste, $ville) => [
                'nom' => $ville,
                'commandes' => $liste->count(),
                'montant' => round($liste->sum(fn (Commande $c) => $c->montantNet()), 2),
            ])
            ->sortByDesc('commandes')->take(10)->values()->all();
    }

    private function parCommercial(Collection $commandes): array
    {
        return $commandes->groupBy('commercial_id')
            ->map(function (Collection $liste) {
                $commercial = $liste->first()->commercial;
                $livrees = $liste->where('statut_commande', STATUT_COMMANDE_LIVREE);

                return [
                    'commercial_id' => $commercial?->user_id,
                    'nom' => $commercial?->user ? trim(($commercial->user->prenom ?? '').' '.($commercial->user->nom ?? '')) : 'Sans commercial',
                    'est_ia' => $commercial?->type_commercial !== null && $commercial->type_commercial !== TYPE_COMMERCIAL_HUMAIN,
                    'commandes' => $liste->count(),
                    'livrees' => $livrees->count(),
                    'annulees' => $liste->where('statut_commande', STATUT_COMMANDE_ANNULEE)->count(),
                    'montant_livre' => round($livrees->sum(fn (Commande $c) => $c->montantNet()), 2),
                    'commission' => round((float) $livrees->sum('commission_commercial'), 2),
                ];
            })
            ->sortByDesc('montant_livre')->values()->all();
    }

    private function parOrigine(Collection $commandes): array
    {
        return $commandes->groupBy(function (Commande $c) {
            if ($c->venteBoutique) {
                return 'Boutique des livreurs';
            }
            if (in_array($c->creePar?->type_utilisateur, [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR], true)) {
                return 'Vente coordinateur / admin';
            }

            return $c->canalVente?->nom_canal ? ucfirst($c->canalVente->nom_canal) : 'Application';
        })
            ->map(fn (Collection $liste, $nom) => [
                'nom' => $nom,
                'commandes' => $liste->count(),
                'montant' => round($liste->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)->sum(fn (Commande $c) => $c->montantNet()), 2),
            ])
            ->sortByDesc('commandes')->values()->all();
    }
}
