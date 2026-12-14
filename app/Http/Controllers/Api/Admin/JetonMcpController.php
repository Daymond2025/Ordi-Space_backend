<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\JetonMcp;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Jetons du connecteur Claude (serveur MCP lecture seule, /mcp) — réservés
 * au super-admin. Le jeton en clair n'est renvoyé qu'à la création.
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
            'jetons' => JetonMcp::with('user:id,nom,prenom')->latest('id')->get()->map(fn (JetonMcp $j) => [
                'id' => $j->id,
                'nom' => $j->nom,
                'fin_du_jeton' => $j->fin_du_jeton,
                'cree_par' => trim(($j->user?->prenom ? $j->user->prenom.' ' : '').$j->user?->nom),
                'cree_le' => $j->created_at,
                'derniere_utilisation' => $j->derniere_utilisation,
                'revoque_le' => $j->revoque_le,
                'actif' => $j->estActif(),
            ]),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->exigerSuperAdmin($request);
        $data = $request->validate(['nom' => ['required', 'string', 'max:100']]);

        [$jeton, $clair] = JetonMcp::generer($request->user(), $data['nom']);

        return $this->success([
            'id' => $jeton->id,
            'nom' => $jeton->nom,
            'jeton' => $clair,
            'url_serveur' => url('/mcp'),
        ], status: 201);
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
