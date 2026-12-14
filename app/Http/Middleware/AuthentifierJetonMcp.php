<?php

namespace App\Http\Middleware;

use App\Models\JetonMcp;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accès au serveur MCP (connecteur Claude) : jeton `Authorization: Bearer
 * osmcp_…` créé dans l'Admin. Refusé si le jeton est inconnu ou révoqué, ou si
 * son administrateur n'est plus un super-admin actif. Jamais de jeton dans
 * l'URL. Chaque appel d'outil est journalisé.
 */
class AuthentifierJetonMcp
{
    public function handle(Request $request, Closure $next): Response
    {
        // « Authorization: Bearer osmcp_… » (recommandé), « Authorization: osmcp_… » ou « x-api-key: osmcp_… ».
        $valeur = (string) ($request->bearerToken() ?: trim((string) $request->header('Authorization')) ?: $request->header('x-api-key'));

        $jeton = str_starts_with($valeur, JetonMcp::PREFIXE)
            ? JetonMcp::with('user.administrateur')->where('empreinte', JetonMcp::empreinte($valeur))->whereNull('revoque_le')->first()
            : null;
        $user = $jeton?->user;

        $autorise = $user
            && $user->type_utilisateur === ROLE_ADMINISTRATEUR
            && $user->statut_compte === STATUT_COMPTE_ACTIF
            && ($user->administrateur?->est_super_admin ?? true);

        if (! $autorise) {
            return response()->json([
                'jsonrpc' => '2.0',
                'error' => ['code' => -32001, 'message' => 'Jeton MCP absent, invalide ou révoqué.'],
            ], 401);
        }

        Auth::setUser($user);
        $request->setUserResolver(fn () => $user);

        if ($request->input('method') === 'tools/call') {
            Log::info('mcp.tools.call', [
                'jeton_id' => $jeton->id,
                'user_id' => $user->id,
                'outil' => $request->input('params.name'),
                'ip' => $request->ip(),
            ]);
        }

        // Lecture seule garantie par la base : tout ce qu'un outil écrirait,
        // même par erreur, est annulé à la fin de la requête.
        DB::beginTransaction();
        try {
            $response = $next($request);
        } finally {
            DB::rollBack();
        }

        if (! $jeton->derniere_utilisation || $jeton->derniere_utilisation->lt(now()->subMinute())) {
            DB::table('jetons_mcp')->where('id', $jeton->id)->update(['derniere_utilisation' => now()]);
        }

        return $response;
    }
}
