<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Mcp\Support\CatalogueActions;
use App\Models\JetonMcp;
use App\Models\JournalAudit;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Jetons du connecteur Claude (serveur MCP, /mcp) — réservés au super-admin.
 * Le jeton en clair n'est renvoyé qu'à la création. modules_actions : modules
 * dans lesquels Claude peut agir (vide = lecture seule), modifiables ensuite.
 */
class JetonMcpController extends Controller
{
    private function exigerSuperAdmin(Request $request): void
    {
        abort_unless($request->user()->administrateur?->est_super_admin ?? true, 403, 'Réservé au super-administrateur.');
    }

    public function index(Request $request): JsonResponse
    {
        $this->exigerSuperAdmin($request);

        return $this->success([
            'url_serveur' => url('/mcp'),
            'modules' => collect(CatalogueActions::MODULES)->map(fn ($libelle, $cle) => [
                'cle' => $cle, 'libelle' => $libelle,
                'actions' => collect(CatalogueActions::pour([$cle]))->map(fn ($a) => $a['description'])->values(),
            ])->values(),
            'jetons' => JetonMcp::with('user:id,nom,prenom')->latest('id')->get()->map(fn (JetonMcp $j) => [
                'id' => $j->id,
                'nom' => $j->nom,
                'fin_du_jeton' => $j->fin_du_jeton,
                'cree_par' => trim(($j->user?->prenom ? $j->user->prenom.' ' : '').$j->user?->nom),
                'cree_le' => $j->created_at,
                'derniere_utilisation' => $j->derniere_utilisation,
                'revoque_le' => $j->revoque_le,
                'actif' => $j->estActif(),
                'modules_actions' => $j->modulesActions(),
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->exigerSuperAdmin($request);
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:100'],
            'modules_actions' => ['nullable', 'array'],
            'modules_actions.*' => ['string', Rule::in(array_keys(CatalogueActions::MODULES))],
        ]);

        [$jeton, $clair] = JetonMcp::generer($request->user(), $data['nom'], array_unique($data['modules_actions'] ?? []));

        return $this->success([
            'id' => $jeton->id,
            'nom' => $jeton->nom,
            'jeton' => $clair,
            'modules_actions' => $jeton->modulesActions(),
            'url_serveur' => url('/mcp'),
        ], status: 201);
    }

    /** Modules dans lesquels Claude peut agir avec ce jeton (vide = lecture seule). */
    public function modifier(Request $request, JetonMcp $jeton): JsonResponse
    {
        $this->exigerSuperAdmin($request);
        $data = $request->validate([
            'modules_actions' => ['present', 'array'],
            'modules_actions.*' => ['string', Rule::in(array_keys(CatalogueActions::MODULES))],
        ]);
        abort_unless($jeton->estActif(), 422, 'Ce jeton est révoqué.');

        $avant = $jeton->modulesActions();
        $jeton->update(['modules_actions' => array_values(array_unique($data['modules_actions']))]);
        JournalAudit::enregistrer($request->user()->id, ACTION_MCP_ACTION, 'mcp',
            "Connecteur Claude « {$jeton->nom} » : modules confiés ".($jeton->modulesActions() ? implode(', ', $jeton->modulesActions()) : 'aucun (lecture seule)'),
            donnees: ['jeton_id' => $jeton->id, 'avant' => $avant, 'apres' => $jeton->modulesActions()]);

        return $this->success(['id' => $jeton->id, 'modules_actions' => $jeton->modulesActions()]);
    }

    public function revoquer(Request $request, JetonMcp $jeton): JsonResponse
    {
        $this->exigerSuperAdmin($request);

        if ($jeton->estActif()) {
            $jeton->update(['revoque_le' => now()]);
        }

        return $this->success(['id' => $jeton->id, 'revoque_le' => $jeton->revoque_le]);
    }
}
