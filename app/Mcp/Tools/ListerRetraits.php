<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\DemandeRetrait;
use App\Models\RecruteurWithdrawalRequest;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('lister_retraits')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Demandes de retrait de commissions (commerciaux, livreurs, revendeurs, techniciens, recruteurs), les plus récentes d'abord, filtrables par statut et par rôle. Lecture seule : la validation se fait dans l'Admin.")]
class ListerRetraits extends Tool
{
    private const STATUTS = ['en_attente', 'valide', 'refuse', 'annule'];

    private const ROLES = [ROLE_COMMERCIAL, ROLE_LIVREUR, ROLE_REVENDEUR, ROLE_TECHNICIEN_MAINTENANCE, ROLE_RECRUTEUR];

    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'statut' => ['nullable', 'in:'.implode(',', self::STATUTS)],
            'role' => ['nullable', 'in:'.implode(',', self::ROLES)],
            'limite' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $limite = $data['limite'] ?? 20;
        $statut = $data['statut'] ?? null;
        $role = $data['role'] ?? null;
        $retraits = collect();

        if ($role !== ROLE_RECRUTEUR) {
            $retraits = DemandeRetrait::with('user:id,nom,prenom,type_utilisateur')
                ->when($statut, fn ($q) => $q->where('statut', $statut))
                ->when($role, fn ($q) => $q->whereHas('user', fn ($u) => $u->where('type_utilisateur', $role)))
                ->latest('id')->take($limite)->get()
                ->map(fn (DemandeRetrait $r) => [
                    'id' => (string) $r->id,
                    'beneficiaire' => OutilsMcp::nom($r->user),
                    'role' => $r->user?->type_utilisateur,
                    'montant' => OutilsMcp::montant($r->montant),
                    'operateur' => $r->operateur,
                    'statut' => $r->statut,
                    'reference' => $r->reference,
                    'demande_le' => $r->created_at?->toDateTimeString(),
                    'traite_le' => $r->traite_le?->toDateTimeString(),
                ]);
        }

        if ($role === null || $role === ROLE_RECRUTEUR) {
            $statutRecruteur = ['en_attente' => 'enattente', 'valide' => 'valide', 'refuse' => 'refuse', 'annule' => 'annule'][$statut] ?? null;
            $retraits = $retraits->concat(RecruteurWithdrawalRequest::with('recruteur:id,nom,prenom')
                ->when($statutRecruteur, fn ($q) => $q->where('status', $statutRecruteur))
                ->latest('id')->take($limite)->get()
                ->map(fn (RecruteurWithdrawalRequest $r) => [
                    'id' => 'R'.$r->id,
                    'beneficiaire' => OutilsMcp::nom($r->recruteur),
                    'role' => ROLE_RECRUTEUR,
                    'montant' => OutilsMcp::montant($r->amount),
                    'operateur' => $r->method,
                    'statut' => $r->status === 'enattente' ? 'en_attente' : $r->status,
                    'reference' => $r->reference,
                    'demande_le' => $r->created_at?->toDateTimeString(),
                    'traite_le' => null,
                ]));
        }

        $retraits = $retraits->sortByDesc('demande_le')->take($limite)->values();

        return Response::json([
            'nombre' => $retraits->count(),
            'montant_total' => OutilsMcp::montant($retraits->sum('montant')),
            'retraits' => $retraits,
            'devise' => 'FCFA',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'statut' => $schema->string()->enum(self::STATUTS)->description('en_attente, valide (payé), refuse ou annule.'),
            'role' => $schema->string()->enum(self::ROLES)->description('Rôle du bénéficiaire.'),
            'limite' => $schema->integer()->min(1)->max(50)->default(20),
        ];
    }
}
