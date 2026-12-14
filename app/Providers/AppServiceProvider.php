<?php

namespace App\Providers;

use App\Models\Commande;
use App\Models\Livraison;
use App\Models\Message;
use App\Models\Produit;
use App\Observers\CommandeObserver;
use App\Observers\LivraisonObserver;
use App\Observers\MessageObserver;
use App\Observers\ProduitObserver;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        // Notifications persistantes avec sonnerie (voir NotificationService).
        Commande::observe(CommandeObserver::class);
        Message::observe(MessageObserver::class);
        Livraison::observe(LivraisonObserver::class);
        Produit::observe(ProduitObserver::class);

        // Ligne de base sécurité : throttling global de l'API, par utilisateur
        // authentifié ou par IP pour les appels anonymes (cf. étude d'architecture).
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });

        // Appels internes : l'app interroge l'état de l'appel et les signaux
        // WebRTC environ chaque seconde pendant la mise en relation — hors de
        // la limite globale « api », avec une limite propre plus large.
        // Téléversement de vidéos de formation par morceaux (Admin).
        RateLimiter::for('televersements', function (Request $request) {
            return Limit::perMinute(240)->by('televersements:'.($request->user()?->id ?: $request->ip()));
        });

        RateLimiter::for('appels', function (Request $request) {
            return Limit::perMinute(240)->by('appels:'.($request->user()?->id ?: $request->ip()));
        });

        // verify-otp : le throttle par IP seul (route api.php) est
        // contournable en changeant d'IP entre chaque tentative — celui-ci
        // limite en plus par compte ciblé (user_id du body), quelle que soit
        // l'IP d'origine.
        RateLimiter::for('otp-verify', function (Request $request) {
            return Limit::perMinute(5)->by('otp-verify:'.$request->input('user_id'));
        });
    }
}
