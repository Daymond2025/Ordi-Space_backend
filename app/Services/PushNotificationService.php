<?php

namespace App\Services;

use App\Models\Livreur;
use App\Models\PushSubscription;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Notifications push web (navigateur) — pas de websocket ni d'app native
 * dans ce projet, c'est la seule façon réelle d'alerter un utilisateur qui
 * n'a pas l'app ouverte (écran "Recherche d'un livreur", app Fournisseur).
 * Style volontairement plat, comme NotificationOrdispace::create() ailleurs
 * dans le projet — pas le système de Notifications Laravel (jamais utilisé
 * ici malgré le trait Notifiable sur User).
 */
class PushNotificationService
{
    private function client(): WebPush
    {
        return new WebPush([
            'VAPID' => [
                'subject' => config('services.vapid.subject'),
                'publicKey' => config('services.vapid.public_key'),
                'privateKey' => config('services.vapid.private_key'),
            ],
        ]);
    }

    /** Les clés VAPID sont-elles configurées ? Sans elles, aucun téléphone ne peut s'abonner ni recevoir. */
    public function estConfigure(): bool
    {
        return filled(config('services.vapid.public_key')) && filled(config('services.vapid.private_key'));
    }

    /**
     * Options d'envoi (en-têtes Web Push) selon l'importance : la priorité
     * « high » réveille un Android en veille (sinon le message peut attendre
     * le réveil du téléphone), le TTL borne la durée de vie d'un message pas
     * encore remis (un appel n'a plus de sens après la sonnerie), le topic
     * remplace un message du même sujet pas encore remis.
     *
     * @return array{TTL: int, urgency: string, topic?: string}
     */
    public static function optionsPour(string $importance, ?string $sujet = null): array
    {
        $options = match ($importance) {
            'appel' => ['TTL' => APPEL_SONNERIE_SECONDES, 'urgency' => 'high'],
            'urgente' => ['TTL' => 86400, 'urgency' => 'high'],
            default => ['TTL' => 3 * 86400, 'urgency' => 'normal'],
        };
        if ($sujet) {
            // Topic Web Push : 32 caractères max, alphabet base64 URL.
            $options['topic'] = substr(preg_replace('/[^A-Za-z0-9_-]/', '', $sujet), 0, 32);
        }

        return $options;
    }

    /**
     * Envoie à tous les abonnements de cet utilisateur (plusieurs appareils
     * possibles). Les abonnements expirés/révoqués (410/404) sont supprimés
     * au passage — un navigateur ne les renouvelle jamais de lui-même.
     *
     * @return array{abonnements: int, envoyes: int}
     */
    public function envoyer(User $user, string $titre, string $corps, array $donnees = [], array $options = []): array
    {
        $abonnements = PushSubscription::where('user_id', $user->id)->get();
        if ($abonnements->isEmpty() || ! $this->estConfigure()) {
            return ['abonnements' => $abonnements->count(), 'envoyes' => 0];
        }

        $webPush = $this->client();
        $payload = json_encode(['titre' => $titre, 'corps' => $corps, 'donnees' => $donnees]);
        $options = $options ?: self::optionsPour('normale');

        foreach ($abonnements as $abonnement) {
            $webPush->queueNotification(
                Subscription::create([
                    'endpoint' => $abonnement->endpoint,
                    'publicKey' => $abonnement->p256dh,
                    'authToken' => $abonnement->auth,
                ]),
                $payload,
                $options
            );
        }

        $envoyes = 0;
        foreach ($webPush->flush() as $rapport) {
            if ($rapport->isSuccess()) {
                $envoyes++;

                continue;
            }

            // Abonnement mort (navigateur désinstallé, permission révoquée...)
            // — on le supprime pour ne plus jamais réessayer dessus.
            if ($rapport->isSubscriptionExpired()) {
                PushSubscription::where('endpoint', $rapport->getEndpoint())->delete();

                continue;
            }

            // Toute autre erreur (clé VAPID mal configurée, service push
            // temporairement indisponible...) : on log sans faire échouer
            // l'action métier qui a déclenché l'envoi.
            Log::warning('Échec envoi notification push', [
                'endpoint' => $rapport->getEndpoint(),
                'raison' => $rapport->getReason(),
            ]);
        }

        return ['abonnements' => $abonnements->count(), 'envoyes' => $envoyes];
    }

    /**
     * Cible tous les livreurs actuellement "en ligne" (Livreur::disponible)
     * — seul signal réel de "cherche du travail maintenant" existant dans le
     * projet (zone_couverture est un texte libre jamais fiable pour filtrer,
     * voir Livreur::zone_couverture). Pas de notion de proximité géographique
     * réelle (aucune position GPS livreur en base).
     */
    public function envoyerAuxLivreursDisponibles(string $titre, string $corps, array $donnees = []): void
    {
        $livreurs = Livreur::where('disponible', true)->with('user')->get();

        foreach ($livreurs as $livreur) {
            if ($livreur->user) {
                $this->envoyer($livreur->user, $titre, $corps, $donnees);
            }
        }
    }
}
