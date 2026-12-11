<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/**
 * Présence : enregistre la dernière activité de l'utilisateur connecté à
 * chaque appel API (les apps interrogent l'API en continu tant qu'elles sont
 * ouvertes). Écrit au plus une fois par minute et par utilisateur, sans
 * toucher à updated_at ni déclencher d'événement de modèle.
 */
class MarquerActiviteUtilisateur
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $user = $request->user();
        if ($user && (! $user->derniere_activite || $user->derniere_activite->lt(now()->subMinute()))) {
            DB::table('users')->where('id', $user->id)->update(['derniere_activite' => now()]);
        }

        return $response;
    }
}
