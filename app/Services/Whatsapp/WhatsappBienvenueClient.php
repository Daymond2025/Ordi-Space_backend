<?php

namespace App\Services\Whatsapp;

use App\Models\Client as ClientOrdispace;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;
use function Illuminate\Support\defer;
use Twilio\Rest\Client;

/**
 * Message WhatsApp de bienvenue au client créé par un admin, un commercial ou
 * un coordinateur lors d'une vente : le lien de l'app client, numéro déjà
 * prérempli (/connexion?telephone=…) — le client n'a plus qu'à valider le
 * code reçu. Remplace l'envoi manuel du lien par l'admin (bouton WhatsApp de
 * la fiche client, toujours là en secours).
 *
 * Un client existant ne le reçoit jamais une seconde fois
 * (clients.bienvenue_whatsapp_envoye_le). L'envoi part après le commit (rien
 * si la création est annulée) et après la réponse HTTP (l'écran n'attend pas
 * Twilio). Un échec n'interrompt jamais la vente : il est seulement journalisé.
 */
class WhatsappBienvenueClient
{
    public function programmer(User $client): void
    {
        $clientId = $client->id;

        // defer() : exécuté après l'envoi de la réponse, dans le même processus
        // (aucun worker de file d'attente requis sur l'hébergement).
        DB::afterCommit(static fn () => defer(static fn () => app(self::class)->envoyer($clientId)));
    }

    public function lienApp(string $telephone): string
    {
        return rtrim((string) config('plateformes.client'), '/').'/connexion?telephone='.urlencode($telephone);
    }

    /** true si Twilio a accepté le message. */
    public function envoyer(int $clientId): bool
    {
        $client = ClientOrdispace::with('user')->find($clientId);
        $telephone = $client?->user?->telephone;

        if (! $client || ! $telephone || $client->bienvenue_whatsapp_envoye_le) {
            return false;
        }

        $sid = config('services.twilio.sid');
        $token = config('services.twilio.auth_token');
        $from = config('services.twilio.whatsapp_from');
        $nom = trim(($client->user->prenom ?? '').' '.$client->user->nom) ?: 'cher client';
        $lien = $this->lienApp($telephone);

        if (! $sid || ! $token || ! $from) {
            Log::info("[Bienvenue WhatsApp — Twilio non configuré] {$telephone} : {$lien}");

            return false;
        }

        $params = ['from' => $from];
        $contentSid = config('services.twilio.whatsapp_bienvenue_content_sid');

        if ($contentSid) {
            $params['contentSid'] = $contentSid;
            $params['contentVariables'] = json_encode(['1' => $nom, '2' => $lien]);
        } else {
            $params['body'] = "Bonjour {$nom}, merci pour votre achat chez Ordi'Space ! "
                ."Suivez votre commande et vos garanties depuis votre espace client : {$lien} "
                .'Connectez-vous avec ce numéro de téléphone, un code de connexion vous sera envoyé ici.';
        }

        try {
            $this->transmettre($sid, $token, "whatsapp:{$telephone}", $params);
        } catch (Throwable $e) {
            Log::warning("Échec du message WhatsApp de bienvenue pour {$telephone} : {$e->getMessage()}");

            return false;
        }

        $client->forceFill(['bienvenue_whatsapp_envoye_le' => now()])->save();

        return true;
    }

    /** Seul appel réseau (Twilio) — remplacé dans les tests. */
    protected function transmettre(string $sid, string $token, string $destinataire, array $params): void
    {
        (new Client($sid, $token))->messages->create($destinataire, $params);
    }
}
