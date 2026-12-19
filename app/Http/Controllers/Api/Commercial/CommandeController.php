<?php

namespace App\Http\Controllers\Api\Commercial;

use App\Http\Controllers\Controller;
use App\Models\Adresse;
use App\Models\Client;
use App\Models\Commande;
use App\Models\JournalAudit;
use App\Models\Localite;
use App\Models\Message;
use App\Models\NotificationOrdispace;
use App\Models\Produit;
use App\Models\User;
use App\Models\UtilisationPrivilege;
use App\Services\NotificationService as N;
use App\Services\Whatsapp\WhatsappBienvenueClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * App Commercial — le commercial corrige ou retire une commande qu'il a
 * envoyée. Règles dans Commande::estModifiableParCommercial() et
 * Commande::estSupprimableParCommercial(), revérifiées ici sous verrou.
 */
class CommandeController extends Controller
{
    /**
     * Correction du nom, du numéro, du lieu (localité + précision, frais) et
     * de la date de livraison. La commande pointe vers un compte client
     * partagé (retrouvé par numéro) : un nouveau numéro rattache la commande
     * au client qui porte ce numéro (créé s'il n'existe pas) sans jamais
     * réécrire un autre client ; un nom corrigé seul corrige le compte du
     * client actuel. Un nouveau lieu crée une nouvelle adresse (l'ancienne
     * peut servir à d'autres livraisons).
     */
    public function modifier(Request $request, Commande $commande): JsonResponse
    {
        abort_unless($commande->commercial_id === $request->user()->id, 403);

        $data = $request->validate([
            'nom' => ['sometimes', 'required', 'string', 'max:100'],
            'telephone' => ['sometimes', 'required', 'string', 'max:30'],
            'localite_id' => ['sometimes', 'required', 'exists:localites,id'],
            'precision' => ['sometimes', 'nullable', 'string', 'max:255'],
            'frais_livraison' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1000000'],
            // Clé présente à null = livraison immédiate.
            'date_livraison_prevue' => ['sometimes', 'nullable', 'date'],
        ]);

        if ($data === []) {
            throw ValidationException::withMessages(['commande' => ['Aucune modification envoyée.']]);
        }

        $resultat = DB::transaction(function () use ($commande, $data, $request) {
            $commande = Commande::whereKey($commande->id)->lockForUpdate()->firstOrFail();
            $commande->load(['client.user', 'livraison.adresse.localite']);

            if (! $commande->estModifiableParCommercial($request->user())) {
                throw ValidationException::withMessages([
                    'commande' => ['Cette commande ne peut plus être modifiée : elle est déjà prise en charge par un livreur, livrée ou annulée.'],
                ]);
            }

            $livraison = $commande->livraison;
            $toucheLivraison = array_intersect_key($data, array_flip(['localite_id', 'precision', 'frais_livraison', 'date_livraison_prevue'])) !== [];
            if ($toucheLivraison && ! $livraison) {
                throw ValidationException::withMessages(['commande' => ['Cette commande n\'a pas de livraison.']]);
            }

            $avant = $commande->versApercu();
            $changements = [];

            // --- Client : nom / numéro --------------------------------------
            $clientUser = $commande->client?->user;
            $clientChange = false;

            if (isset($data['telephone']) && normaliser_telephone($data['telephone']) !== $clientUser?->telephone) {
                $telephone = normaliser_telephone($data['telephone']);
                $cible = User::where('telephone', $telephone)->where('type_utilisateur', ROLE_CLIENT)->first();
                if (! $cible) {
                    $cible = Client::creerCompteMinimal(trim($data['nom'] ?? $clientUser?->nom ?? 'Client'), null, $telephone);
                    app(WhatsappBienvenueClient::class)->programmer($cible);
                }

                $commande->client_id = $cible->id;
                UtilisationPrivilege::where('commande_id', $commande->id)->update(['client_id' => $cible->id]);
                $clientChange = true;
                $changements[] = 'numéro du client';
            } elseif (isset($data['nom']) && $clientUser && trim($data['nom']) !== trim(($clientUser->prenom ?? '').' '.$clientUser->nom)) {
                // Le nom saisi est le nom complet (comme à la création) : il remplace nom + prénom.
                $clientUser->update(['nom' => trim($data['nom']), 'prenom' => null]);
                $changements[] = 'nom du client';
            }

            // --- Lieu de livraison --------------------------------------------
            if ($livraison) {
                $adresse = $livraison->adresse;
                $localiteId = (int) ($data['localite_id'] ?? $adresse?->localite_id);
                $precision = array_key_exists('precision', $data) ? $data['precision'] : $adresse?->precision_lieu;
                $precision = $precision !== null && trim($precision) !== '' ? trim($precision) : null;

                $lieuChange = $localiteId !== (int) $adresse?->localite_id || $precision !== $adresse?->precision_lieu;

                if ($clientChange || $lieuChange) {
                    if (! $localiteId) {
                        throw ValidationException::withMessages(['localite_id' => ['Choisis la localité de livraison.']]);
                    }

                    $nouvelle = Adresse::creerPourLocalite($commande->client_id, Localite::findOrFail($localiteId), $precision);
                    $livraison->adresse_id = $nouvelle->id;
                    if ($lieuChange) {
                        $changements[] = 'lieu de livraison';
                    }
                }

                if (array_key_exists('frais_livraison', $data) && $data['frais_livraison'] !== null
                    && (float) $data['frais_livraison'] !== (float) $commande->frais_livraison) {
                    $commande->frais_livraison = (float) $data['frais_livraison'];
                    $changements[] = 'frais de livraison';
                }

                // --- Date de livraison ----------------------------------------
                if (array_key_exists('date_livraison_prevue', $data)) {
                    $date = $data['date_livraison_prevue'] ? Carbon::parse($data['date_livraison_prevue']) : null;

                    if ($date && $date->isPast()) {
                        throw ValidationException::withMessages(['date_livraison_prevue' => ['La date de livraison doit être dans le futur.']]);
                    }

                    $ancienne = $livraison->date_livraison_prevue;
                    if (($ancienne?->getTimestamp()) !== ($date?->getTimestamp())) {
                        $livraison->date_livraison_prevue = $date;
                        if ($commande->statut_commande === STATUT_COMMANDE_REPORTEE) {
                            $commande->date_report = $date;
                        }
                        // Pas encore montrée à la coordination : sa transmission suit la
                        // nouvelle date (une heure avant), ou tout de suite sans date.
                        if ($commande->estEnAttenteDeTransmission()) {
                            $transmission = $date?->copy()->subHour();
                            $commande->date_transmission = $transmission && $transmission->isFuture() ? $transmission : now();
                        }
                        $changements[] = 'date de livraison';
                    }
                }

                $livraison->save();
            }

            if ($changements === []) {
                return ['commande' => $commande, 'changements' => [], 'transmettre' => false];
            }

            $commande->save();
            $commande->unsetRelation('client')->unsetRelation('livraison');
            $commande->load(['client.user', 'livraison.adresse.localite', 'lignes.produit.images']);

            // La carte « Nouvelle commande » du fil produit reprend les infos à jour
            // (elle sert de fiche à la coordination), et suit la date de transmission.
            $carte = $commande->messages()->where('type', TYPE_MESSAGE_COMMANDE_CREEE)->first();
            if ($carte) {
                $carte->donnees = $commande->versApercu();
                if ($commande->date_transmission && ! $commande->coordination_notifiee_le) {
                    $carte->date_envoi = $commande->date_transmission;
                }
                $carte->save();
            }

            $transmettre = ! $commande->coordination_notifiee_le
                && $commande->date_transmission !== null
                && ! $commande->date_transmission->isFuture()
                && in_array('date de livraison', $changements, true);

            // Déjà visible par la coordination : un message dans la discussion de la
            // commande la prévient (MessageObserver notifie les coordinateurs).
            if ($commande->coordination_notifiee_le || $commande->date_transmission === null) {
                Message::create([
                    'commande_id' => $commande->id,
                    'auteur_id' => $request->user()->id,
                    'type' => TYPE_MESSAGE_TEXTE,
                    'contenu' => 'Commande modifiée par le commercial : '.implode(', ', $changements).'.',
                    'date_envoi' => now(),
                ]);
            }

            JournalAudit::enregistrer(
                $commande->client_id,
                ACTION_COMMANDE_MODIFIEE,
                'commande',
                "Commande n°{$commande->id} modifiée par le commercial : ".implode(', ', $changements).'.',
                commandeId: $commande->id,
                donnees: ['avant' => $avant, 'apres' => $commande->versApercu(), 'changements' => $changements],
            );

            return ['commande' => $commande, 'changements' => $changements, 'transmettre' => $transmettre];
        });

        if ($resultat['transmettre']) {
            N::nouvelleCommandePourCoordination($resultat['commande']);
        }

        return $this->success(
            $resultat['commande']->fresh(['livraison']),
            meta: [
                'apercu' => $resultat['commande']->versApercu(),
                'changements' => $resultat['changements'],
            ],
        );
    }

    /**
     * Suppression définitive d'une commande dont le statut n'a jamais
     * changé. Le stock est remis ; lignes, livraison, carte et messages
     * partent en cascade (clés étrangères). Une trace reste au journal
     * d'audit du client. La coordination est prévenue si elle l'avait déjà
     * reçue.
     */
    public function supprimer(Request $request, Commande $commande): JsonResponse
    {
        abort_unless($commande->commercial_id === $request->user()->id, 403);

        $resultat = DB::transaction(function () use ($commande, $request) {
            $commande = Commande::whereKey($commande->id)->lockForUpdate()->firstOrFail();
            $commande->load(['lignes', 'livraison', 'client.user']);

            if (! $commande->estSupprimableParCommercial($request->user())) {
                throw ValidationException::withMessages([
                    'commande' => ['Cette commande ne peut plus être supprimée : son statut a déjà changé.'],
                ]);
            }

            foreach ($commande->lignes as $ligne) {
                Produit::whereKey($ligne->produit_id)->increment('quantite_stock', (int) $ligne->quantite);
            }

            $id = $commande->id;
            $etaitTransmise = $commande->coordination_notifiee_le !== null;
            $coordinateurs = $etaitTransmise ? N::coordinateursDe($commande) : [];
            $apercu = $commande->versApercu();

            // Plus de lien vers une commande qui n'existe plus (alerte « à valider »…).
            NotificationOrdispace::whereIn('lien', ["/commande/{$id}", "/mes-commandes/{$id}"])->delete();

            $commande->delete();

            JournalAudit::enregistrer(
                $commande->client_id,
                ACTION_COMMANDE_SUPPRIMEE,
                'commande',
                "Commande n°{$id} ({$apercu['nom_produit']}) supprimée par le commercial avant tout traitement.",
                donnees: ['commande_id' => $id, 'apercu' => $apercu],
            );

            return ['id' => $id, 'coordinateurs' => $coordinateurs, 'client' => $apercu['nom_client']];
        });

        if ($resultat['coordinateurs'] !== []) {
            DB::afterCommit(fn () => N::sansEchec(fn () => N::notifier(
                $resultat['coordinateurs'],
                'commande_supprimee',
                'Commande supprimée',
                "La commande n°{$resultat['id']} ({$resultat['client']}) a été supprimée par le commercial.",
            )));
        }

        return $this->success(['id' => $resultat['id']]);
    }
}
