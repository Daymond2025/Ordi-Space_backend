<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Appel;
use App\Models\Commande;
use App\Models\Commercial;
use App\Models\Fournisseur;
use App\Models\Message;
use App\Models\NotificationOrdispace;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\SignalAppel;
use App\Models\User;
use App\Services\NotificationService as N;
use App\Services\PushNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Appels depuis une discussion produit (icône téléphone) : Commercial et
 * Fournisseur joignent la Coordination, le Commercial aussi le Fournisseur du
 * produit, le Coordinateur le Fournisseur ou un Commercial de la discussion.
 *
 * Trois moyens par contact : appel interne (audio dans l'app, WebRTC), appel
 * opérateur (tel:) et WhatsApp. Pour la Coordination, les numéros sont ceux du
 * « Contact du service » fixés par l'Admin ; l'appel interne sonne chez tous
 * les coordinateurs, le premier qui décroche le prend.
 *
 * Pas de temps réel côté backend : l'app interroge /appels/entrant pour
 * savoir si ça sonne, puis /appels/{id}/signaux pendant l'appel (état +
 * signaux WebRTC de l'autre participant).
 */
class AppelController extends Controller
{
    private const ROLES_AUTORISES = [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR, ROLE_COMMERCIAL, ROLE_FOURNISSEUR];

    /** Personnes que l'utilisateur peut appeler depuis la discussion de ce produit. */
    public function contacts(Request $request, Produit $produit): JsonResponse
    {
        $this->autoriserDiscussion($request->user(), $produit);

        return $this->success($this->contactsPour($request->user(), $produit));
    }

    public function lancer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'produit_id' => ['required', 'integer', 'exists:produits,id'],
            'destinataire' => ['required', 'string', 'max:30'],
        ]);
        $moi = $request->user();
        $produit = Produit::findOrFail($data['produit_id']);
        $this->autoriserDiscussion($moi, $produit);

        $contact = collect($this->contactsPour($moi, $produit))->firstWhere('cle', $data['destinataire']);
        abort_unless($contact, 403, 'Vous ne pouvez pas appeler cette personne depuis cette discussion.');

        // Un seul appel à la fois : les précédents de l'appelant sont clos.
        Appel::where('appelant_id', $moi->id)->where('statut', STATUT_APPEL_SONNE)
            ->update(['statut' => STATUT_APPEL_ANNULE, 'fin_at' => now()]);

        $versCoordination = $contact['cle'] === 'coordination';
        $appel = Appel::create([
            'appelant_id' => $moi->id,
            'appele_id' => $versCoordination ? null : $contact['user_id'],
            'vers_coordination' => $versCoordination,
            'produit_id' => $produit->id,
            'statut' => STATUT_APPEL_SONNE,
            'vu_appelant_at' => now(),
        ]);

        $nom = $this->nomAffiche($moi);
        foreach ($this->destinatairesSonnerie($appel) as $destinataire) {
            N::sansEchec(fn () => N::notifier(
                $destinataire->id,
                'appel_entrant',
                '📞 Appel entrant',
                "{$nom} vous appelle — {$produit->nom_produit}",
                $this->lienDiscussion($destinataire, $produit->id)."?appel={$appel->id}",
            ));
        }

        return $this->success($this->formater($appel, $moi), status: 201);
    }

    /** L'appel qui sonne pour moi en ce moment (null sinon). Interrogé toutes les quelques secondes. */
    public function entrant(Request $request): JsonResponse
    {
        $moi = $request->user();
        $estCoordination = in_array($moi->type_utilisateur, [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR], true);

        $appels = Appel::where('statut', STATUT_APPEL_SONNE)
            ->where('appelant_id', '!=', $moi->id)
            ->where(function ($q) use ($moi, $estCoordination) {
                $q->where('appele_id', $moi->id);
                if ($estCoordination && $moi->type_utilisateur === ROLE_COORDINATEUR) {
                    $q->orWhere(fn ($q2) => $q2->where('vers_coordination', true)->whereNull('appele_id'));
                }
            })
            ->latest('id')
            ->get();

        foreach ($appels as $appel) {
            $this->rafraichir($appel);
            if ($appel->statut === STATUT_APPEL_SONNE) {
                return $this->success($this->formater($appel, $moi));
            }
        }

        return $this->success(null);
    }

    public function accepter(Request $request, Appel $appel): JsonResponse
    {
        $moi = $request->user();
        // Un coordinateur arrivé après un collègue sur un appel « Coordination » :
        // message clair (409) plutôt qu'un refus d'accès.
        if ($appel->vers_coordination && $moi->type_utilisateur === ROLE_COORDINATEUR && $appel->appele_id && $appel->appele_id !== $moi->id) {
            abort(409, $appel->statut === STATUT_APPEL_EN_COURS ? 'Un autre coordinateur a déjà décroché.' : "L'appel n'est plus disponible.");
        }
        $this->autoriserParticipant($moi, $appel);
        abort_if($appel->appelant_id === $moi->id, 422, 'Vous ne pouvez pas décrocher votre propre appel.');

        // Verrou : deux coordinateurs qui décrochent en même temps, un seul gagne.
        $pris = DB::transaction(function () use ($appel, $moi) {
            $courant = Appel::lockForUpdate()->find($appel->id);
            $this->rafraichir($courant);
            if ($courant->statut !== STATUT_APPEL_SONNE || ($courant->appele_id && $courant->appele_id !== $moi->id)) {
                return null;
            }
            $courant->update([
                'statut' => STATUT_APPEL_EN_COURS,
                'appele_id' => $moi->id,
                'debut_at' => now(),
                'vu_appele_at' => now(),
            ]);

            return $courant;
        });

        if (! $pris) {
            $appel->refresh();
            abort(409, $appel->statut === STATUT_APPEL_EN_COURS
                ? 'Un autre coordinateur a déjà décroché.'
                : "L'appel n'est plus disponible.");
        }

        return $this->success($this->formater($pris, $moi));
    }

    /** Refus de l'appelé. Pour un appel vers la Coordination, seul celui qui refuse arrête de sonner (côté app). */
    public function refuser(Request $request, Appel $appel): JsonResponse
    {
        $moi = $request->user();
        $this->autoriserParticipant($moi, $appel);

        if ($appel->statut === STATUT_APPEL_SONNE && ! $appel->vers_coordination && $appel->appele_id === $moi->id) {
            $appel->update(['statut' => STATUT_APPEL_REFUSE, 'fin_at' => now()]);
        }

        return $this->success($this->formater($appel->fresh(), $moi));
    }

    /** Raccrocher : annule un appel qui sonne encore (appelant) ou termine l'appel en cours. */
    public function raccrocher(Request $request, Appel $appel): JsonResponse
    {
        $moi = $request->user();
        $this->autoriserParticipant($moi, $appel);

        if ($appel->statut === STATUT_APPEL_SONNE && $appel->appelant_id === $moi->id) {
            $appel->update(['statut' => STATUT_APPEL_ANNULE, 'fin_at' => now()]);
            $this->notifierManque($appel);
        } elseif ($appel->statut === STATUT_APPEL_EN_COURS) {
            $appel->update(['statut' => STATUT_APPEL_TERMINE, 'fin_at' => now()]);
        }

        return $this->success($this->formater($appel->fresh(), $moi));
    }

    /** Envoi d'un signal WebRTC à l'autre participant. */
    public function envoyerSignal(Request $request, Appel $appel): JsonResponse
    {
        $moi = $request->user();
        $this->autoriserParticipant($moi, $appel);
        $data = $request->validate([
            'type' => ['required', Rule::in(TYPES_SIGNAL_APPEL)],
            'contenu' => ['required', 'string', 'max:20000'],
        ]);
        abort_if($appel->estTermine(), 409, "L'appel est terminé.");

        SignalAppel::create(['appel_id' => $appel->id, 'emetteur_id' => $moi->id, 'type' => $data['type'], 'contenu' => $data['contenu']]);

        return $this->success(['ok' => true], status: 201);
    }

    /** État de l'appel + signaux de l'autre participant reçus depuis `apres_id`. Sert aussi de signe de vie. */
    public function signaux(Request $request, Appel $appel): JsonResponse
    {
        $moi = $request->user();
        $this->autoriserParticipant($moi, $appel);

        if (! $appel->estTermine()) {
            $appel->update([$appel->appelant_id === $moi->id ? 'vu_appelant_at' : 'vu_appele_at' => now()]);
        }
        $this->rafraichir($appel);
        $this->relancerSonnerie($appel, $moi);

        $signaux = SignalAppel::where('appel_id', $appel->id)
            ->where('emetteur_id', '!=', $moi->id)
            ->where('id', '>', $request->integer('apres_id'))
            ->orderBy('id')
            ->get(['id', 'type', 'contenu']);

        return $this->success(['appel' => $this->formater($appel, $moi), 'signaux' => $signaux]);
    }

    /**
     * @return list<array{cle: string, user_id: int|null, nom: string, role: string, libelle: string, telephone: string|null, whatsapp_url: string|null, interne: bool}>
     */
    private function contactsPour(User $moi, Produit $produit): array
    {
        $contacts = [];

        if (in_array($moi->type_utilisateur, [ROLE_COMMERCIAL, ROLE_FOURNISSEUR], true)) {
            [$cleAppel, $cleWhatsapp] = $moi->type_utilisateur === ROLE_COMMERCIAL
                ? [PARAMETRE_CONTACT_COMMERCIAL_APPEL, PARAMETRE_CONTACT_COMMERCIAL_WHATSAPP]
                : [PARAMETRE_CONTACT_FOURNISSEUR_APPEL, PARAMETRE_CONTACT_FOURNISSEUR_WHATSAPP];
            $whatsapp = Parametre::lire($cleWhatsapp);
            $contacts[] = [
                'cle' => 'coordination',
                'user_id' => null,
                'nom' => "Coordination Ordi'Space",
                'role' => ROLE_COORDINATEUR,
                'libelle' => 'Coordinateur',
                'telephone' => Parametre::lire($cleAppel),
                'whatsapp_url' => lien_whatsapp($whatsapp),
                'interne' => true,
            ];
        }

        // Le Fournisseur du produit : pour le Commercial et la Coordination.
        if ($moi->type_utilisateur !== ROLE_FOURNISSEUR && $produit->fournisseur_id) {
            $fournisseur = Fournisseur::with('user')->find($produit->fournisseur_id);
            if ($fournisseur?->user && $fournisseur->user->statut_compte === STATUT_COMPTE_ACTIF) {
                $telephone = $fournisseur->telephone_gerant ?: ($fournisseur->contact_pro ?: $fournisseur->user->telephone);
                $contacts[] = $this->contactUtilisateur($fournisseur->user, 'Fournisseur', $fournisseur->nom_entreprise ?: null, $telephone);
            }
        }

        // Les commerciaux de la discussion : pour la Coordination seulement.
        if (in_array($moi->type_utilisateur, [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR], true)) {
            $ids = Commande::whereHas('lignes', fn ($q) => $q->where('produit_id', $produit->id))
                ->whereNotNull('commercial_id')->distinct()->pluck('commercial_id')
                ->merge(Message::where('produit_id', $produit->id)->distinct()->pluck('auteur_id'))
                ->unique();
            $humains = Commercial::whereIn('user_id', $ids)->where('type_commercial', '!=', TYPE_COMMERCIAL_IA)->pluck('user_id');
            $commerciaux = User::whereIn('id', $humains)
                ->where('type_utilisateur', ROLE_COMMERCIAL)
                ->where('statut_compte', STATUT_COMPTE_ACTIF)
                ->orderBy('nom')->limit(30)->get();
            foreach ($commerciaux as $commercial) {
                $contacts[] = $this->contactUtilisateur($commercial, 'Commercial', null, $commercial->telephone);
            }
        }

        return $contacts;
    }

    private function contactUtilisateur(User $user, string $libelle, ?string $nom, ?string $telephone): array
    {
        return [
            'cle' => (string) $user->id,
            'user_id' => $user->id,
            'nom' => $nom ?: (trim($user->prenom.' '.$user->nom) ?: $libelle),
            'role' => $user->type_utilisateur,
            'libelle' => $libelle,
            'telephone' => $telephone ?: null,
            'whatsapp_url' => $telephone ? lien_whatsapp($telephone) : null,
            'interne' => true,
        ];
    }

    /** Sonnerie dépassée → manqué ; participant muet trop longtemps pendant l'appel → terminé. */
    private function rafraichir(Appel $appel): void
    {
        if ($appel->statut === STATUT_APPEL_SONNE && $appel->created_at->lt(now()->subSeconds(APPEL_SONNERIE_SECONDES))) {
            $appel->update(['statut' => STATUT_APPEL_MANQUE, 'fin_at' => now()]);
            $this->notifierManque($appel);

            return;
        }

        if ($appel->statut === STATUT_APPEL_EN_COURS) {
            $limite = now()->subSeconds(APPEL_INACTIVITE_SECONDES);
            $muet = fn ($vu) => ! $vu || $vu->lt($limite);
            if ($muet($appel->vu_appelant_at) || $muet($appel->vu_appele_at)) {
                $appel->update(['statut' => STATUT_APPEL_TERMINE, 'fin_at' => now()]);
            }
        }
    }

    /**
     * Téléphone de l'appelé fermé ou en veille : une notification push ne
     * vibre qu'une fois. Tant que ça sonne, on la renvoie (même étiquette,
     * priorité haute) toutes les APPEL_RAPPEL_PUSH_SECONDES, en profitant de
     * l'interrogation de l'appelant — comme une vraie sonnerie.
     */
    private function relancerSonnerie(Appel $appel, User $moi): void
    {
        if ($appel->statut !== STATUT_APPEL_SONNE || $appel->appelant_id !== $moi->id) {
            return;
        }
        // Le premier envoi part avec la notification « Appel entrant » ; ensuite une relance par intervalle.
        if ($appel->created_at->gt(now()->subSeconds(APPEL_RAPPEL_PUSH_SECONDES))
            || ! Cache::add("appel-rappel-push-{$appel->id}", true, APPEL_RAPPEL_PUSH_SECONDES)) {
            return;
        }

        $produit = $appel->produit;
        $nom = $this->nomAffiche($moi);
        $destinataires = collect($this->destinatairesSonnerie($appel));
        defer(function () use ($destinataires, $appel, $produit, $nom) {
            $push = app(PushNotificationService::class);
            foreach ($destinataires as $destinataire) {
                N::sansEchec(fn () => $push->envoyer(
                    $destinataire,
                    '📞 Appel entrant',
                    "{$nom} vous appelle".($produit ? " — {$produit->nom_produit}" : ''),
                    [
                        'type' => 'appel_entrant',
                        'tag' => "appel-{$appel->id}",
                        'appel_id' => $appel->id,
                        'lien' => $produit ? $this->lienDiscussion($destinataire, $produit->id)."?appel={$appel->id}" : '/',
                    ],
                    PushNotificationService::optionsPour('appel', "appel-{$appel->id}"),
                ));
            }
        });
    }

    private function notifierManque(Appel $appel): void
    {
        $appelant = $appel->appelant;
        $produit = $appel->produit;
        if (! $appelant) {
            return;
        }
        $nom = $this->nomAffiche($appelant);
        // Créée directement : NotificationService écarte l'utilisateur connecté,
        // or c'est souvent l'app de l'appelé qui constate que l'appel a expiré.
        foreach ($this->destinatairesSonnerie($appel) as $destinataire) {
            N::sansEchec(fn () => NotificationOrdispace::create([
                'user_id' => $destinataire->id,
                'type_notification' => 'appel_manque',
                'titre' => 'Appel manqué',
                'contenu' => "{$nom} a essayé de vous joindre".($produit ? " — {$produit->nom_produit}" : '').'.',
                'lien' => $produit ? $this->lienDiscussion($destinataire, $produit->id)."?appel={$appel->id}" : null,
                'urgente' => false,
                'lu' => false,
                'date_envoi' => now(),
            ]));
        }
    }

    /** @return iterable<User> */
    private function destinatairesSonnerie(Appel $appel): iterable
    {
        if (! $appel->vers_coordination || $appel->appele_id) {
            return User::whereKey($appel->appele_id)->get();
        }

        return User::where('type_utilisateur', ROLE_COORDINATEUR)
            ->where('statut_compte', STATUT_COMPTE_ACTIF)
            ->whereKeyNot($appel->appelant_id)
            ->get();
    }

    private function formater(Appel $appel, User $moi): array
    {
        $appel->loadMissing(['appelant', 'appele', 'produit']);
        $personne = fn (?User $u) => $u ? ['id' => $u->id, 'nom' => $this->nomAffiche($u), 'role' => $u->type_utilisateur] : null;

        return [
            'id' => $appel->id,
            'statut' => $appel->statut,
            'vers_coordination' => $appel->vers_coordination,
            'est_appelant' => $appel->appelant_id === $moi->id,
            'appelant' => $personne($appel->appelant),
            'appele' => $appel->appele_id ? $personne($appel->appele) : ($appel->vers_coordination ? ['id' => null, 'nom' => "Coordination Ordi'Space", 'role' => ROLE_COORDINATEUR] : null),
            'produit' => $appel->produit ? ['id' => $appel->produit->id, 'nom' => $appel->produit->nom_produit] : null,
            'debut_at' => $appel->debut_at?->toIso8601String(),
            'fin_at' => $appel->fin_at?->toIso8601String(),
        ];
    }

    private function nomAffiche(User $user): string
    {
        $libelle = match ($user->type_utilisateur) {
            ROLE_COMMERCIAL => 'Commercial',
            ROLE_FOURNISSEUR => 'Fournisseur',
            ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR => 'Coordination',
            default => null,
        };
        $nom = $user->type_utilisateur === ROLE_FOURNISSEUR
            ? (Fournisseur::where('user_id', $user->id)->value('nom_entreprise') ?: trim($user->prenom.' '.$user->nom))
            : trim($user->prenom.' '.$user->nom);

        return trim(($nom ?: 'Quelqu\'un').($libelle ? " ({$libelle})" : ''));
    }

    /** Chemin de la discussion produit dans l'app du destinataire (/produits/{id} côté Fournisseur). */
    private function lienDiscussion(User $user, int $produitId): string
    {
        return $user->type_utilisateur === ROLE_FOURNISSEUR ? "/produits/{$produitId}" : "/produit/{$produitId}";
    }

    private function autoriserDiscussion(User $user, Produit $produit): void
    {
        abort_unless(in_array($user->type_utilisateur, self::ROLES_AUTORISES, true) && $produit->estAccessibleConversationPar($user), 403);
    }

    private function autoriserParticipant(User $user, Appel $appel): void
    {
        $participant = $appel->appelant_id === $user->id
            || $appel->appele_id === $user->id
            || ($appel->vers_coordination && ! $appel->appele_id && $user->type_utilisateur === ROLE_COORDINATEUR);

        abort_unless($participant, 403);
    }
}
