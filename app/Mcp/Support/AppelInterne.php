<?php

namespace App\Mcp\Support;

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Facade;

/**
 * Appelle une route de l'API admin (/api/v1/…) de l'intérieur, au nom de
 * l'administrateur du jeton MCP : mêmes validations, mêmes droits et mêmes
 * règles métier que l'écran de l'admin. Rien n'est dupliqué côté MCP.
 */
final class AppelInterne
{
    /** @return array{statut: int, corps: mixed} */
    public static function executer(User $user, string $methode, string $chemin, array $donnees = []): array
    {
        $app = app();
        $origine = $app->make('request');
        $methode = strtoupper($methode);
        $uri = '/api/v1/'.ltrim($chemin, '/');

        $requete = Request::create(
            $methode === 'GET' ? $uri.($donnees ? '?'.http_build_query($donnees) : '') : $uri,
            $methode,
            $methode === 'GET' ? [] : $donnees,
            server: ['HTTP_ACCEPT' => 'application/json', 'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $origine->ip()],
            content: $methode === 'GET' ? null : json_encode($donnees),
        );

        Auth::guard('web')->setUser($user);
        Auth::shouldUse('web');

        try {
            $reponse = $app->make(Kernel::class)->handle($requete);
        } finally {
            // La requête MCP d'origine redevient la requête courante.
            $app->instance('request', $origine);
            Facade::clearResolvedInstance('request');
            Auth::setUser($user);
        }

        $corps = json_decode((string) $reponse->getContent(), true);

        return ['statut' => $reponse->getStatusCode(), 'corps' => $corps ?? $reponse->getContent()];
    }
}
