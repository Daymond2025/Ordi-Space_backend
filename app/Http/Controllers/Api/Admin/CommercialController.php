<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commande;
use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\Parametre;
use App\Models\TransactionPortefeuilleCommercial;
use App\Models\User;
use App\Services\CommissionCommercial;
use App\Services\CommissionsCommerciauxRapport;
use App\Services\PerformanceCommerciaux;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * KPIs agrégés pour le "Tableau de bord" de l'espace Commerciaux — même
 * esprit qu'Admin\LivreurController::tableauDeBord() (comptes, inscriptions
 * par semaine, répartitions), complété par les indicateurs propres au
 * métier de commercial (humain uniquement — un agent IA ne figure pas dans
 * cette vue "équipe", voir CommercialController::liste()) : pipeline des
 * commandes saisies, commissions (créditées/reprises/retirées) et demandes
 * de retrait.
 */
class CommercialController extends Controller
{
    public function tableauDeBord(): JsonResponse
    {
        $idsHumains = Commercial::where('type_commercial', TYPE_COMMERCIAL_HUMAIN)->pluck('user_id');

        $comptes = User::query()->where('type_utilisateur', ROLE_COMMERCIAL)
            ->whereIn('id', $idsHumains)
            ->get(['id', 'nom', 'prenom', 'photo', 'created_at', 'statut_compte', 'derniere_activite', 'derniere_connexion']);

        // Présence : app ouverte = activité API récente (MarquerActiviteUtilisateur).
        $categories = Commercial::whereIn('user_id', $idsHumains)->pluck('categorie_commercial', 'user_id');
        $presence = $comptes
            ->filter(fn (User $u) => $u->statut_compte !== STATUT_COMPTE_SUPPRIME && ($u->derniere_activite || $u->derniere_connexion))
            ->sortByDesc(fn (User $u) => $u->derniere_activite ?? $u->derniere_connexion)
            ->map(fn (User $u) => [
                'user_id' => $u->id,
                'nom' => $u->nom,
                'prenom' => $u->prenom,
                'photo' => $u->photo,
                'categorie_commercial' => $categories[$u->id] ?? null,
                'en_ligne' => $u->estEnLigne(),
                'derniere_activite' => $u->derniere_activite ?? $u->derniere_connexion,
            ])
            ->values();

        $inscriptionsParSemaine = [];
        for ($i = 7; $i >= 0; $i--) {
            $debut = now()->subWeeks($i)->startOfWeek();
            $fin = now()->subWeeks($i)->endOfWeek();
            $inscriptionsParSemaine[] = [
                'semaine' => $debut->format('d/m'),
                'total' => $comptes->whereBetween('created_at', [$debut, $fin])->count(),
            ];
        }

        $commandesParStatut = Commande::whereIn('commercial_id', $idsHumains)
            ->selectRaw('statut_commande, count(*) as total')->groupBy('statut_commande')->pluck('total', 'statut_commande');

        $statutsRetrait = [STATUT_RETRAIT_EN_ATTENTE, STATUT_RETRAIT_VALIDE, STATUT_RETRAIT_REFUSE, STATUT_RETRAIT_ANNULE];
        $retraitsParStatut = [];
        foreach ($statutsRetrait as $statut) {
            $requete = DemandeRetrait::whereIn('user_id', $idsHumains)->where('statut', $statut);
            $retraitsParStatut[$statut] = ['nombre' => (clone $requete)->count(), 'montant' => (float) $requete->sum('montant')];
        }

        $commissions = CommissionCommercial::totauxLivreesParCommercial($idsHumains);

        $topCommerciaux = Commercial::with('user:id,nom,prenom')
            ->where('type_commercial', TYPE_COMMERCIAL_HUMAIN)
            ->get()
            ->map(fn (Commercial $c) => [
                'user_id' => $c->user_id,
                'nom' => $c->user->nom,
                'prenom' => $c->user->prenom,
                'categorie_commercial' => $c->categorie_commercial,
                'commission_totale' => (float) ($commissions[$c->user_id] ?? 0),
            ])
            ->sortByDesc('commission_totale')
            ->take(5)
            ->values();

        return $this->success([
            'commerciaux' => [
                'total' => $comptes->count(),
                'actifs' => $comptes->where('statut_compte', STATUT_COMPTE_ACTIF)->count(),
                'suspendus' => $comptes->where('statut_compte', STATUT_COMPTE_SUSPENDU)->count(),
                'desactives' => $comptes->where('statut_compte', STATUT_COMPTE_DESACTIVE)->count(),
                'supprimes' => $comptes->where('statut_compte', STATUT_COMPTE_SUPPRIME)->count(),
                'nouveaux_7j' => $comptes->where('created_at', '>=', now()->subDays(7))->count(),
                'nouveaux_30j' => $comptes->where('created_at', '>=', now()->subDays(30))->count(),
            ],
            'presence' => [
                'en_ligne' => $presence->where('en_ligne', true)->count(),
                'actifs_aujourdhui' => $presence->filter(fn ($p) => $p['derniere_activite']->isToday())->count(),
                'actifs_7j' => $presence->filter(fn ($p) => $p['derniere_activite']->gte(now()->subDays(7)))->count(),
                'seuil_secondes' => PRESENCE_EN_LIGNE_SECONDES,
                // En ligne d'abord, puis les plus récemment vus.
                'recents' => $presence->take(12)->values(),
            ],
            'inscriptions_par_semaine' => $inscriptionsParSemaine,
            'commandes' => [
                'total' => $commandesParStatut->sum(),
                'validees' => (int) ($commandesParStatut[STATUT_COMMANDE_VALIDEE] ?? 0),
                'livrees' => (int) ($commandesParStatut[STATUT_COMMANDE_LIVREE] ?? 0),
                'annulees' => (int) ($commandesParStatut[STATUT_COMMANDE_ANNULEE] ?? 0),
            ],
            'commissions' => [
                'total_credite' => (float) TransactionPortefeuilleCommercial::whereIn('commercial_id', $idsHumains)
                    ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->sum('montant'),
                'total_repris' => (float) TransactionPortefeuilleCommercial::whereIn('commercial_id', $idsHumains)
                    ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->where('libelle', 'Commande annulée')->sum('montant'),
                'total_retire' => (float) TransactionPortefeuilleCommercial::whereIn('commercial_id', $idsHumains)
                    ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->where('libelle', 'Retrait effectué')->sum('montant'),
                'solde_total_portefeuilles' => (float) Commercial::where('type_commercial', TYPE_COMMERCIAL_HUMAIN)->sum('solde_portefeuille'),
            ],
            'retraits' => ['par_statut' => $retraitsParStatut],
            'top_commerciaux' => $topCommerciaux,
        ]);
    }

    /**
     * Performance & classements : métriques par commercial sur la période
     * (?periode=semaine|mois|mois_dernier|30j|trimestre|annee|tout,
     * ?categorie=interne|independant), score, statut, objectifs et séries.
     */
    public function performance(Request $request, PerformanceCommerciaux $performance): JsonResponse
    {
        $data = $request->validate([
            'periode' => ['nullable', Rule::in(PerformanceCommerciaux::PERIODES)],
            'categorie' => ['nullable', Rule::in(CATEGORIES_COMMERCIAL)],
        ]);

        return $this->success($performance->calculer($data['periode'] ?? 'mois', $data['categorie'] ?? null));
    }

    /**
     * Commissions des commerciaux par catégorie (interne 1 000 F / indépendant
     * 2 500 F par produit vendu) et par commercial (?periode=…).
     */
    public function commissions(Request $request, CommissionsCommerciauxRapport $rapport): JsonResponse
    {
        $data = $request->validate(['periode' => ['nullable', Rule::in(PerformanceCommerciaux::PERIODES)]]);

        return $this->success($rapport->calculer($data['periode'] ?? 'mois'));
    }

    /** Objectifs mensuels par défaut, par catégorie (ventes et chiffre d'affaires ; 0 = pas d'objectif). */
    public function modifierObjectifs(Request $request): JsonResponse
    {
        $regles = [];
        foreach (CATEGORIES_COMMERCIAL as $categorie) {
            $regles["{$categorie}.ventes"] = ['required', 'integer', 'min:0', 'max:100000'];
            $regles["{$categorie}.ca"] = ['required', 'numeric', 'min:0', 'max:100000000000'];
        }
        $data = $request->validate($regles);

        $objectifs = [];
        foreach (CATEGORIES_COMMERCIAL as $categorie) {
            $objectifs[$categorie] = ['ventes' => (int) $data[$categorie]['ventes'], 'ca' => (float) $data[$categorie]['ca']];
        }
        Parametre::ecrire(PerformanceCommerciaux::CLE_OBJECTIFS, json_encode($objectifs));

        return $this->success(PerformanceCommerciaux::objectifsParDefaut());
    }

    /** Objectif mensuel propre à un commercial (null = objectif par défaut de sa catégorie). */
    public function modifierObjectifCommercial(Request $request, Commercial $commercial): JsonResponse
    {
        abort_if($commercial->type_commercial !== TYPE_COMMERCIAL_HUMAIN, 422, 'Les objectifs ne concernent que les commerciaux humains.');

        $data = $request->validate([
            'objectif_ventes_mensuel' => ['present', 'nullable', 'integer', 'min:0', 'max:100000'],
            'objectif_ca_mensuel' => ['present', 'nullable', 'numeric', 'min:0', 'max:100000000000'],
        ]);

        $commercial->update($data);

        return $this->success($commercial->only(['user_id', 'objectif_ventes_mensuel', 'objectif_ca_mensuel']));
    }
}
