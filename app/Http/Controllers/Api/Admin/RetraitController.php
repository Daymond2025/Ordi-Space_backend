<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\NotificationOrdispace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Traitement des demandes de retrait de commissions par l'Administrateur.
 * L'argent est envoyé hors de l'app (Mobile Money) : "valider" enregistre que
 * le transfert est fait (avec sa référence), "refuser" rend le montant au
 * livreur (avec le motif). Dans les deux cas le livreur est notifié.
 */
class RetraitController extends Controller
{
    /**
     * Liste, plus récentes d'abord ; `statut` filtre (toutes si absent).
     * `role` filtre par rôle du demandeur (ex. "livreur"/"commercial") —
     * sans lui, les demandes des deux rôles se mélangeraient (aucun champ
     * dédié sur DemandeRetrait, le rôle se déduit de `user.type_utilisateur`).
     * Les totaux par statut (nombre + montant) respectent aussi ce filtre
     * `role` (mais pas `statut`) — ils alimentent l'en-tête de la page.
     */
    public function index(Request $request): JsonResponse
    {
        $statuts = [STATUT_RETRAIT_EN_ATTENTE, STATUT_RETRAIT_VALIDE, STATUT_RETRAIT_REFUSE, STATUT_RETRAIT_ANNULE];
        $data = $request->validate([
            'statut' => ['nullable', Rule::in($statuts)],
            'role' => ['nullable', Rule::in([ROLE_LIVREUR, ROLE_TECHNICIEN_MAINTENANCE, ROLE_COMMERCIAL, ROLE_REVENDEUR])],
        ]);

        $baseQuery = fn () => DemandeRetrait::query()
            ->when($data['role'] ?? null, fn ($q, $role) => $q->whereHas('user', fn ($q2) => $q2->where('type_utilisateur', $role)));

        $stats = [];
        foreach ($statuts as $statut) {
            $requete = $baseQuery()->where('statut', $statut);
            $stats[$statut] = ['nombre' => (clone $requete)->count(), 'montant' => (float) $requete->sum('montant')];
        }

        $retraits = $baseQuery()
            ->with('user:id,nom,prenom,telephone,type_utilisateur', 'user.commercial:user_id,solde_portefeuille')
            ->when($data['statut'] ?? null, fn ($q, $statut) => $q->where('statut', $statut))
            ->latest('id')
            ->paginate(paginate_per_page($request))
            ->through(fn (DemandeRetrait $retrait) => [
                'id' => $retrait->id,
                'livreur' => trim(($retrait->user->prenom ?? '').' '.($retrait->user->nom ?? '')),
                'livreur_telephone' => $retrait->user->telephone,
                // Commercial : solde actuel de son portefeuille (le retrait payé en sera déduit).
                'solde_portefeuille' => $retrait->user->type_utilisateur === ROLE_COMMERCIAL ? (float) ($retrait->user->commercial?->solde_portefeuille ?? 0) : null,
                'montant' => (float) $retrait->montant,
                'operateur' => $retrait->operateur,
                'telephone' => $retrait->telephone,
                'statut' => $retrait->statut,
                'reference' => $retrait->reference,
                'remarque' => $retrait->remarque,
                'created_at' => $retrait->created_at,
                'traite_le' => $retrait->traite_le,
            ]);

        return $this->success(['stats' => $stats, 'retraits' => $retraits]);
    }

    public function valider(Request $request, DemandeRetrait $retrait): JsonResponse
    {
        $data = $request->validate(['reference' => ['required', 'string', 'max:100']]);

        // Verrou sur la demande (et le portefeuille) : un double clic sur
        // « Marquer payé » ne peut pas débiter deux fois le commercial.
        $retrait = DB::transaction(function () use ($retrait, $data, $request) {
            $retrait = DemandeRetrait::with('user')->whereKey($retrait->id)->lockForUpdate()->firstOrFail();
            $this->verifierEnAttente($retrait);

            // Le portefeuille Boutique du livreur n'est jamais stocké (toujours
            // recalculé depuis ses ventes et ses demandes de retrait — voir
            // PortefeuilleCommissions) : le changement de statut suffit. Celui du
            // commercial est stocké (Commercial::solde_portefeuille) : le retrait
            // payé en est déduit, sinon l'argent resterait affiché sur son compte.
            if ($retrait->user->type_utilisateur === ROLE_COMMERCIAL) {
                $commercial = Commercial::whereKey($retrait->user_id)->lockForUpdate()->first();
                if (! $commercial) {
                    throw ValidationException::withMessages(['statut' => ['Fiche commercial introuvable : le retrait ne peut pas être déduit de son portefeuille.']]);
                }
                if ((float) $retrait->montant > (float) $commercial->solde_portefeuille + 0.001) {
                    throw ValidationException::withMessages(['statut' => [
                        'Le portefeuille de ce commercial n’a plus que '.number_format((float) $commercial->solde_portefeuille, 0, ',', ' ')
                        .' FCFA (commission reprise après une annulation depuis sa demande). Refusez cette demande : il pourra en refaire une du bon montant.',
                    ]]);
                }
                $commercial->debiterPortefeuille((float) $retrait->montant, LIBELLE_RETRAIT_COMMERCIAL, null, null, null);
            }

            $retrait->update([
                'statut' => STATUT_RETRAIT_VALIDE,
                'reference' => $data['reference'],
                'admin_id' => $request->user()->id,
                'traite_le' => now(),
            ]);

            return $retrait;
        });

        $this->notifier($retrait, 'retrait_valide', 'Retrait effectué',
            'Ton retrait de '.number_format((float) $retrait->montant, 0, ',', ' ')." FCFA a été envoyé sur {$retrait->operateur} {$retrait->telephone} (réf. {$retrait->reference}).");

        return $this->success($retrait->fresh());
    }

    public function refuser(Request $request, DemandeRetrait $retrait): JsonResponse
    {
        $data = $request->validate(['remarque' => ['required', 'string', 'max:255']]);
        $retrait = DB::transaction(function () use ($retrait, $data, $request) {
            $retrait = DemandeRetrait::whereKey($retrait->id)->lockForUpdate()->firstOrFail();
            $this->verifierEnAttente($retrait);

            $retrait->update([
                'statut' => STATUT_RETRAIT_REFUSE,
                'remarque' => $data['remarque'],
                'admin_id' => $request->user()->id,
                'traite_le' => now(),
            ]);

            return $retrait;
        });

        $this->notifier($retrait, 'retrait_refuse', 'Retrait refusé',
            'Ton retrait de '.number_format((float) $retrait->montant, 0, ',', ' ')." FCFA a été refusé : {$retrait->remarque}. Le montant est de nouveau disponible.");

        return $this->success($retrait->fresh());
    }

    private function verifierEnAttente(DemandeRetrait $retrait): void
    {
        if (! $retrait->estEnAttente()) {
            throw ValidationException::withMessages(['statut' => ['Cette demande a déjà été traitée.']]);
        }
    }

    private function notifier(DemandeRetrait $retrait, string $type, string $titre, string $contenu): void
    {
        NotificationOrdispace::create([
            'user_id' => $retrait->user_id,
            'type_notification' => $type,
            'titre' => $titre,
            'contenu' => $contenu,
            'lu' => false,
            'date_envoi' => now(),
        ]);
    }
}
