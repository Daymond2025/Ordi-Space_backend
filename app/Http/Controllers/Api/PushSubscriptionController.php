<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PushSubscription;
use App\Services\PushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Abonnements Web Push — voir App\Services\PushNotificationService pour
 * l'envoi. Un compte peut avoir plusieurs abonnements (plusieurs
 * appareils/navigateurs) : store()/destroy() n'agissent jamais que sur
 * l'abonnement précis de l'appel (endpoint), jamais tous d'un coup.
 */
class PushSubscriptionController extends Controller
{
    /** Clé publique VAPID — le front en a besoin pour pushManager.subscribe(). */
    public function clePublique(): JsonResponse
    {
        return $this->success(['cle_publique' => config('services.vapid.public_key')]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'endpoint' => ['required', 'string', 'max:500'],
            'keys.p256dh' => ['required', 'string'],
            'keys.auth' => ['required', 'string'],
        ]);

        $abonnement = PushSubscription::updateOrCreate(
            ['endpoint_hash' => hash('sha256', $data['endpoint'])],
            [
                'user_id' => $request->user()->id,
                'endpoint' => $data['endpoint'],
                'p256dh' => $data['keys']['p256dh'],
                'auth' => $data['keys']['auth'],
            ]
        );

        return $this->success($abonnement, status: 201);
    }

    public function destroy(Request $request): JsonResponse
    {
        $data = $request->validate(['endpoint' => ['required', 'string']]);

        PushSubscription::where('user_id', $request->user()->id)
            ->where('endpoint_hash', hash('sha256', $data['endpoint']))
            ->delete();

        return $this->success(['message' => 'Abonnement supprimé.']);
    }

    /**
     * Vérification depuis le téléphone (écran Notifications) : le serveur
     * a-t-il ses clés VAPID, combien d'appareils sont abonnés pour ce compte,
     * et envoi immédiat d'une notification de test (priorité haute) — à
     * recevoir app fermée pour confirmer que tout est branché.
     */
    public function tester(Request $request, PushNotificationService $push): JsonResponse
    {
        $user = $request->user();
        if (! $push->estConfigure()) {
            return $this->success(['serveur_configure' => false, 'abonnements' => PushSubscription::where('user_id', $user->id)->count(), 'envoyes' => 0]);
        }

        $resultat = $push->envoyer(
            $user,
            "🔔 Test Ordi'Space",
            'Les notifications et les appels arrivent bien sur ce téléphone.',
            ['type' => 'test', 'tag' => 'ordispace-test', 'lien' => '/notifications'],
            PushNotificationService::optionsPour('urgente'),
        );

        return $this->success(['serveur_configure' => true] + $resultat);
    }
}
