<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Message\StoreMessageRequest;
use App\Models\Adresse;
use App\Models\Commande;
use App\Models\ConsultationCommande;
use App\Models\ConsultationNegociationPrix;
use App\Models\ConsultationProduit;
use App\Models\JournalAudit;
use App\Models\LigneCommande;
use App\Models\Message;
use App\Models\PreferenceAccueilProduit;
use App\Models\Produit;
use App\Models\Scopes\CommandeTransmiseScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Discussion façon WhatsApp — Espace Coordinateur (Phase 2). Un seul
 * contrôleur pour les deux contextes (produit ET commande) : la logique
 * d'inférence de type/stockage de fichier est identique, seuls
 * l'autorisation et le FK cible diffèrent.
 */
class MessageController extends Controller
{
    public function indexProduit(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);

        $this->marquerConsulte($request, $produit);

        return $this->success($this->messagesPagines($this->messagesProduitVisibles($produit, $request->user()), $request));
    }

    public function storeProduit(StoreMessageRequest $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);

        return $this->success($this->creerMessage($request, ['produit_id' => $produit->id]), status: 201);
    }

    /**
     * Démarre une négociation de prix — fil séparé de la discussion produit
     * générale (Message.est_negociation_prix), réservé coordinateur/admin :
     * c'est la plateforme qui propose une contre-offre au fournisseur, pas
     * l'inverse. Instantané immuable {prix_liste, prix_propose}, même
     * mécanique que le message "commande_creee".
     */
    public function demarrerNegociationPrix(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);
        abort_unless(in_array($request->user()->type_utilisateur, [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR], true), 403);

        $data = $request->validate(['prix_propose' => ['required', 'numeric', 'min:0']]);

        $message = Message::create([
            'produit_id' => $produit->id,
            'auteur_id' => $request->user()->id,
            'type' => TYPE_MESSAGE_PROPOSITION_PRIX,
            'est_negociation_prix' => true,
            'donnees' => ['prix_liste' => $produit->prix, 'prix_propose' => $data['prix_propose']],
            'date_envoi' => now(),
        ]);

        return $this->success($message, status: 201);
    }

    public function negociationPrix(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);
        // Négociation plateforme ↔ fournisseur : jamais visible d'un commercial.
        abort_if($request->user()->type_utilisateur === ROLE_COMMERCIAL, 403);

        $this->marquerConsulteNegociation($request, $produit);

        return $this->success(
            $this->messagesPagines($produit->messages()->where('est_negociation_prix', true), $request)
        );
    }

    public function repondreNegociationPrix(StoreMessageRequest $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);
        abort_if($request->user()->type_utilisateur === ROLE_COMMERCIAL, 403);

        return $this->success(
            $this->creerMessage($request, ['produit_id' => $produit->id, 'est_negociation_prix' => true]),
            status: 201
        );
    }

    public function indexCommande(Request $request, Commande $commande): JsonResponse
    {
        abort_unless($commande->estAccessibleConversationPar($request->user()), 403);

        $this->marquerConsulteCommande($request, $commande);

        return $this->success($this->messagesPagines($commande->messages(), $request));
    }

    public function storeCommande(StoreMessageRequest $request, Commande $commande): JsonResponse
    {
        abort_unless($commande->estAccessibleConversationPar($request->user()), 403);

        return $this->success($this->creerMessage($request, ['commande_id' => $commande->id]), status: 201);
    }

    /**
     * Discussion produit : messages (vraiment paginés) fusionnés avec les
     * commandes de ce produit (plafonnées, non paginées séparément — une
     * vraie pagination unifiée sur deux tables hétérogènes demanderait une
     * UNION SQL, disproportionné pour un volume V1 réaliste), triés par date.
     * ?statut= filtre uniquement les cartes commande, jamais les messages.
     */
    public function conversationProduit(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);

        $this->marquerConsulte($request, $produit);
        $this->genererRapportQuotidienSiNecessaire($produit);

        $messages = $this->messagesPagines($this->messagesProduitVisibles($produit, $request->user()), $request);

        $estCommercial = $request->user()->type_utilisateur === ROLE_COMMERCIAL;

        $commandesQuery = Commande::whereHas('lignes', fn ($q) => $q->where('produit_id', $produit->id))
            ->with(['client.user', 'livraison.adresse.localite']);

        if ($estCommercial) {
            $commandesQuery->where('commercial_id', $request->user()->id);
        }

        if ($request->filled('statut') && $request->string('statut')->toString() !== 'tous') {
            $commandesQuery->whereIn('statut_commande', explode(',', $request->string('statut')));
        }

        $commandesCollection = $commandesQuery->latest('updated_at')->limit(50)->get();

        // Une seule carte par commande : quand la carte « Nouvelle commande »
        // est dans le fil, c'est elle qui porte le suivi en direct (statut,
        // activités, dernière action) — plus de carte de statut en double.
        $idsCartesNouvelleCommande = $messages->getCollection()
            ->where('type', TYPE_MESSAGE_COMMANDE_CREEE)
            ->pluck('commande_id')->filter()->unique()->values();
        $commandesSuivies = $idsCartesNouvelleCommande->isEmpty() ? collect() : Commande::whereIn('id', $idsCartesNouvelleCommande)
            ->when($estCommercial, fn ($q) => $q->where('commercial_id', $request->user()->id))
            ->with(['client.user', 'livraison.adresse.localite'])
            ->get();

        $commandeIds = $commandesCollection->pluck('id')->merge($commandesSuivies->pluck('id'))->unique()->values();

        // Badge non-lu et dernier événement du suivi — batchés (pas de N+1
        // sur les jusqu'à 50 cartes affichées).
        $consultationsCommande = ConsultationCommande::where('user_id', $request->user()->id)
            ->whereIn('commande_id', $commandeIds)
            ->pluck('consulte_le', 'commande_id');

        $messagesNonLusParCommande = Message::whereIn('commande_id', $commandeIds)
            ->where('auteur_id', '!=', $request->user()->id)
            ->get(['id', 'commande_id', 'date_envoi'])
            ->groupBy('commande_id');

        $dernierSuiviParCommande = JournalAudit::whereIn('commande_id', $commandeIds)
            ->with('acteur:id,nom,prenom')
            ->orderByDesc('date_heure')
            ->get()
            ->groupBy('commande_id')
            ->map(fn ($groupe) => $groupe->first());

        $carte = function ($commande) use ($produit, $consultationsCommande, $messagesNonLusParCommande, $dernierSuiviParCommande) {
            $consulteLe = $consultationsCommande->get($commande->id);
            $nouvellesActivites = ($messagesNonLusParCommande->get($commande->id) ?? collect())
                ->filter(fn ($m) => ! $consulteLe || $m->date_envoi > $consulteLe)
                ->count();

            return $this->formaterCommandeCarte($commande, $produit, $nouvellesActivites, $dernierSuiviParCommande->get($commande->id));
        };

        $suivis = $commandesSuivies->mapWithKeys(fn ($commande) => [$commande->id => $carte($commande)]);
        $commandes = $commandesCollection
            ->reject(fn ($commande) => $suivis->has($commande->id))
            ->map($carte);

        // Filtre de statut actif : la carte « Nouvelle commande » porte désormais
        // le statut — elle suit le filtre comme le faisait la carte de statut.
        $statutsFiltres = $request->filled('statut') && $request->string('statut')->toString() !== 'tous'
            ? explode(',', $request->string('statut'))
            : null;

        $items = $messages->getCollection()
            ->reject(fn ($m) => $statutsFiltres && $m->type === TYPE_MESSAGE_COMMANDE_CREEE
                && ! in_array($suivis->get($m->commande_id)['statut'] ?? null, $statutsFiltres, true))
            ->map(function ($m) use ($suivis) {
                $suivi = $m->type === TYPE_MESSAGE_COMMANDE_CREEE ? $suivis->get($m->commande_id) : null;
                $m->setAttribute('suivi_commande', $suivi);

                // La carte remonte dans le fil à chaque action sur la commande
                // (comme le faisait la carte de statut).
                $date = $suivi && $suivi['derniere_action'] > $m->date_envoi ? $suivi['derniere_action'] : $m->date_envoi;

                return ['type' => 'message', 'date' => $date, 'donnee' => $m];
            })
            ->concat($commandes->map(fn ($c) => ['type' => 'commande', 'date' => $c['derniere_action'], 'donnee' => $c]))
            ->sortByDesc('date')
            ->values();

        return $this->success([
            'items' => $items,
            // Un commercial ne voit que les compteurs de SES commandes.
            'en_tete' => $produit->statistiquesCommandes($estCommercial ? $request->user()->id : null),
        ], meta: [
            'messages' => [
                'current_page' => $messages->currentPage(), 'last_page' => $messages->lastPage(),
                'per_page' => $messages->perPage(), 'total' => $messages->total(),
            ],
            'commandes_cartes' => ['total_affiche' => $commandes->count(), 'limite' => 50],
        ]);
    }

    /**
     * Messages du fil d'un produit visibles par cet utilisateur :
     * - Commercial : uniquement ses messages et ceux de l'équipe Ordi'Space
     *   (coordination, fournisseur…), jamais ceux d'un autre commercial, ni
     *   les cartes de commandes qui ne sont pas les siennes, ni le rapport du
     *   jour (il compte les commandes de tout le monde).
     * - Coordination/fournisseur/livreur : pas encore les cartes des
     *   commandes programmées (date_envoi = date de transmission).
     */
    private function messagesProduitVisibles(Produit $produit, User $user): HasMany
    {
        $relation = $produit->messages()->where('est_negociation_prix', false);

        if ($user->type_utilisateur === ROLE_COMMERCIAL) {
            $mesCommandes = Commande::where('commercial_id', $user->id)->select('id');

            return $relation
                ->where('type', '!=', TYPE_MESSAGE_RAPPORT)
                ->where(fn ($q) => $q->whereNull('commande_id')->orWhereIn('commande_id', $mesCommandes))
                ->where(fn ($q) => $q->where('auteur_id', $user->id)
                    ->orWhereHas('auteur', fn ($a) => $a->where('type_utilisateur', '!=', ROLE_COMMERCIAL)));
        }

        if (in_array($user->type_utilisateur, CommandeTransmiseScope::ROLES_CONCERNES, true)) {
            $relation->where('date_envoi', '<=', now());
        }

        return $relation;
    }

    private function formaterCommandeCarte(Commande $commande, Produit $produit, int $nouvellesActivites, ?JournalAudit $dernierSuivi): array
    {
        return [
            'commande_id' => $commande->id,
            'photo' => $produit->images->first()?->url_image,
            'nom_produit' => $produit->nom_produit,
            'description' => $produit->description,
            'nom_client' => trim(($commande->client?->user?->prenom ?? '').' '.($commande->client?->user?->nom ?? '')),
            'zone_localite' => $this->formaterZoneLocalite($commande->livraison?->adresse),
            'telephone' => $commande->client?->user?->telephone,
            'derniere_action' => $commande->updated_at,
            'statut' => $commande->statut_commande,
            'nouvelles_activites' => $nouvellesActivites,
            'dernier_suivi' => $dernierSuivi ? [
                'texte' => $dernierSuivi->details,
                'acteur' => trim(($dernierSuivi->acteur?->prenom ?? '').' '.($dernierSuivi->acteur?->nom ?? '')),
                'date' => $dernierSuivi->date_heure,
            ] : null,
        ];
    }

    /**
     * "Ville, Localité" quand l'adresse a une localité reconnue (frais de
     * livraison) — sinon juste la ville, texte libre historique.
     */
    private function formaterZoneLocalite(?Adresse $adresse): ?string
    {
        if (! $adresse) {
            return null;
        }

        return $adresse->libelleZone();
    }

    /**
     * Génère à la demande (premier arrivant du jour) un message-rapport
     * résumant l'activité d'hier pour ce produit — pas de cron disponible
     * sur l'hébergement (contrainte actée en Phase 1). Limite assumée : les 5
     * compteurs reflètent le statut *actuel* des commandes reçues hier, pas
     * la date exacte du changement de statut (non tracée précisément).
     * `contenu` reste une phrase de repli courte (notifications) ; les
     * chiffres détaillés vivent dans `donnees` pour la carte "Rapport du
     * jour" côté front.
     */
    private function genererRapportQuotidienSiNecessaire(Produit $produit): void
    {
        $aDejaUnRapportAujourdHui = $produit->messages()
            ->where('type', TYPE_MESSAGE_RAPPORT)
            ->whereDate('date_envoi', today())
            ->exists();

        if ($aDejaUnRapportAujourdHui) {
            return;
        }

        $hier = today()->subDay();
        $commandesHier = Commande::whereHas('lignes', fn ($q) => $q->where('produit_id', $produit->id))
            ->whereDate('date_commande', $hier)
            ->get();

        if ($commandesHier->isEmpty()) {
            return;
        }

        $auteurId = User::where('email', AGENT_IA_EMAIL)->where('type_utilisateur', ROLE_COMMERCIAL)->value('id');

        if (! $auteurId) {
            return;
        }

        $validees = $commandesHier->whereIn('statut_commande', [
            STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_EN_LIVRAISON, STATUT_COMMANDE_LIVREE,
        ])->count();
        $reportees = $commandesHier->where('statut_commande', STATUT_COMMANDE_REPORTEE)->count();
        $nonLivre = $commandesHier->whereIn('statut_commande', [
            STATUT_COMMANDE_CLIENT_INJOIGNABLE, STATUT_COMMANDE_NUMERO_INCORRECT,
        ])->count();
        $annulees = $commandesHier->where('statut_commande', STATUT_COMMANDE_ANNULEE)->count();

        Message::create([
            'produit_id' => $produit->id,
            'auteur_id' => $auteurId,
            'type' => TYPE_MESSAGE_RAPPORT,
            'contenu' => sprintf(
                'Rapport du %s — %d commande(s) envoyée(s), %d validée(s), %d reportée(s), %d non livrée(s), %d annulée(s).',
                $hier->format('d/m/Y'),
                $commandesHier->count(),
                $validees,
                $reportees,
                $nonLivre,
                $annulees
            ),
            'donnees' => [
                'date' => $hier->toDateString(),
                'envoyees' => $commandesHier->count(),
                'validees' => $validees,
                'reportees' => $reportees,
                'non_livre' => $nonLivre,
                'annulees' => $annulees,
            ],
            'date_envoi' => now(),
        ]);
    }

    private function marquerConsulte(Request $request, Produit $produit): void
    {
        ConsultationProduit::updateOrCreate(
            ['user_id' => $request->user()->id, 'produit_id' => $produit->id],
            ['consulte_le' => now()]
        );
    }

    private function marquerConsulteCommande(Request $request, Commande $commande): void
    {
        ConsultationCommande::updateOrCreate(
            ['user_id' => $request->user()->id, 'commande_id' => $commande->id],
            ['consulte_le' => now()]
        );
    }

    /** Pointeur de lecture distinct de marquerConsulte() — voir ConsultationNegociationPrix. */
    private function marquerConsulteNegociation(Request $request, Produit $produit): void
    {
        ConsultationNegociationPrix::updateOrCreate(
            ['user_id' => $request->user()->id, 'produit_id' => $produit->id],
            ['consulte_le' => now()]
        );
    }

    /**
     * Fil "produits à activité récente" (Space — Accueil) : UNIQUEMENT les
     * produits ayant au moins une vraie commande (retour de test réel — un
     * produit sans commande, même avec des messages, n'apparaît plus),
     * épinglés en tête puis triés par activité la plus récente (dernier
     * message OU dernière commande, le plus récent des deux), plafonné à 100
     * (dashboard — pas de vraie pagination en V1). Le tri se fait en PHP
     * plutôt qu'en SQL (GREATEST()/MAX(a,b) ne sont pas portables
     * SQLite/MySQL) — volume attendu compatible avec cette approche.
     */
    public function produitsActifs(Request $request): JsonResponse
    {
        $user = $request->user();

        $produits = Produit::query()
            ->when($user->type_utilisateur === ROLE_FOURNISSEUR, fn ($q) => $q->where('fournisseur_id', $user->id))
            ->when($user->type_utilisateur !== ROLE_FOURNISSEUR && $request->filled('fournisseur_id'), fn ($q) => $q->where('fournisseur_id', $request->integer('fournisseur_id')))
            ->whereHas('lignesCommande')
            ->with('images')
            ->withMax('messages', 'date_envoi')
            ->get();

        if ($produits->isEmpty()) {
            return $this->success([]);
        }

        $produitIds = $produits->pluck('id');

        $dernieresCommandes = LigneCommande::join('commandes', 'commandes.id', '=', 'lignes_commande.commande_id')
            ->whereIn('lignes_commande.produit_id', $produitIds)
            ->selectRaw('lignes_commande.produit_id, MAX(commandes.updated_at) as derniere')
            ->groupBy('lignes_commande.produit_id')
            ->pluck('derniere', 'produit_id');

        $consultations = ConsultationProduit::where('user_id', $user->id)
            ->whereIn('produit_id', $produitIds)
            ->pluck('consulte_le', 'produit_id');

        $preferences = PreferenceAccueilProduit::where('user_id', $user->id)
            ->whereIn('produit_id', $produitIds)
            ->get()
            ->keyBy('produit_id');

        $resultats = $produits
            ->map(function (Produit $produit) use ($dernieresCommandes, $consultations, $preferences, $user) {
                $consulteLe = $consultations->get($produit->id);
                $preference = $preferences->get($produit->id);

                $derniereActivite = collect([$produit->messages_max_date_envoi, $dernieresCommandes->get($produit->id)])
                    ->filter()
                    ->max();

                return [
                    'produit_id' => $produit->id,
                    'nom_produit' => $produit->nom_produit,
                    'photo' => $produit->images->first()?->url_image,
                    'statistiques' => $produit->statistiquesCommandes(),
                    'derniere_activite' => $derniereActivite,
                    'nouvelles_activites' => Message::where('produit_id', $produit->id)
                        ->where('auteur_id', '!=', $user->id)
                        ->when($consulteLe, fn ($q) => $q->where('date_envoi', '>', $consulteLe))
                        ->count(),
                    'epingle' => (bool) $preference?->epingle,
                    'masque_depuis' => $preference?->masque_depuis,
                ];
            })
            // Masqué ("retiré") tant qu'aucune activité plus récente que le masquage n'est survenue — réapparaît comme une archive, jamais supprimé.
            ->filter(fn (array $item) => ! $item['masque_depuis'] || ($item['derniere_activite'] && $item['derniere_activite'] > $item['masque_depuis']))
            ->map(fn (array $item) => Arr::except($item, ['masque_depuis']))
            ->sort(function (array $a, array $b) {
                if ($a['epingle'] !== $b['epingle']) {
                    return $a['epingle'] ? -1 : 1;
                }

                return strcmp((string) $b['derniere_activite'], (string) $a['derniere_activite']);
            })
            ->take(100)
            ->values();

        return $this->success($resultats);
    }

    /** "Épingler" une carte du fil d'activité récente — reste toujours en tête, voir produitsActifs(). */
    public function epinglerProduitActif(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);

        PreferenceAccueilProduit::updateOrCreate(
            ['user_id' => $request->user()->id, 'produit_id' => $produit->id],
            ['epingle' => true]
        );

        return $this->success(['message' => 'Carte épinglée.']);
    }

    public function desepinglerProduitActif(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);

        PreferenceAccueilProduit::updateOrCreate(
            ['user_id' => $request->user()->id, 'produit_id' => $produit->id],
            ['epingle' => false]
        );

        return $this->success(['message' => 'Carte désépinglée.']);
    }

    /** "Retirer" une carte de l'accueil — masquée jusqu'à la prochaine activité (jamais supprimée), voir produitsActifs(). */
    public function retirerProduitActif(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($produit->estAccessibleConversationPar($request->user()), 403);

        PreferenceAccueilProduit::updateOrCreate(
            ['user_id' => $request->user()->id, 'produit_id' => $produit->id],
            ['masque_depuis' => now()]
        );

        return $this->success(['message' => 'Carte retirée.']);
    }

    private function messagesPagines(HasMany $relation, Request $request)
    {
        return $relation->with('auteur:id,nom,prenom,type_utilisateur')
            ->latest('date_envoi')
            ->paginate(paginate_per_page($request));
    }

    private function creerMessage(StoreMessageRequest $request, array $cible): Message
    {
        if ($request->hasFile('fichier')) {
            $donnees = self::inferTypeEtStocker($request->file('fichier'), $request->string('type')->toString() ?: null);
        } else {
            $donnees = ['type' => TYPE_MESSAGE_TEXTE, 'contenu' => $request->string('contenu')->toString()];
        }

        return Message::create([
            ...$cible,
            ...$donnees,
            'auteur_id' => $request->user()->id,
            'date_envoi' => now(),
        ]);
    }

    /**
     * Détermine le type de message à partir de l'extension du fichier, puis
     * vérifie son poids contre le plafond propre à ce type (le FormRequest
     * ne valide que l'appartenance globale aux mimes pris en charge — le
     * plafond dépend du type inféré, indisponible à ce stade-là).
     */
    public static function inferTypeEtStocker(UploadedFile $fichier, ?string $typeSouhaite): array
    {
        $extension = strtolower($fichier->getClientOriginalExtension());

        $correspondance = match (true) {
            // .webm est ambigu (VIDEO_MIMES_AUTORISES et AUDIO_MIMES_AUTORISES
            // le contiennent tous les deux — c'est le conteneur par défaut de
            // MediaRecorder côté navigateur pour l'audio) : un type souhaité
            // explicite tranche avant toute déduction par extension.
            $typeSouhaite === TYPE_MESSAGE_NOTE_VOCALE && in_array($extension, explode(',', AUDIO_MIMES_AUTORISES), true) => [TYPE_MESSAGE_NOTE_VOCALE, AUDIO_MAX_POIDS_KO, MESSAGE_AUDIO_DOSSIER],
            in_array($extension, explode(',', IMAGE_MIMES_AUTORISES), true) => [TYPE_MESSAGE_IMAGE, IMAGE_MAX_POIDS_KO, MESSAGE_IMAGE_DOSSIER],
            in_array($extension, explode(',', VIDEO_MIMES_AUTORISES), true) => [TYPE_MESSAGE_VIDEO, VIDEO_MAX_POIDS_KO, MESSAGE_VIDEO_DOSSIER],
            in_array($extension, explode(',', AUDIO_MIMES_AUTORISES), true) => [$typeSouhaite === TYPE_MESSAGE_NOTE_VOCALE ? TYPE_MESSAGE_NOTE_VOCALE : TYPE_MESSAGE_AUDIO, AUDIO_MAX_POIDS_KO, MESSAGE_AUDIO_DOSSIER],
            in_array($extension, explode(',', DOCUMENT_MIMES_AUTORISES), true) => [TYPE_MESSAGE_DOCUMENT, DOCUMENT_MAX_POIDS_KO, MESSAGE_DOCUMENT_DOSSIER],
            default => throw ValidationException::withMessages(['fichier' => ['Type de fichier non pris en charge.']]),
        };

        [$type, $maxKo, $dossier] = $correspondance;
        $poidsKo = $fichier->getSize() / 1024;

        if ($poidsKo > $maxKo) {
            throw ValidationException::withMessages([
                'fichier' => ["Ce fichier dépasse la taille maximale autorisée ({$maxKo} Ko) pour ce type de contenu."],
            ]);
        }

        return ['type' => $type, 'fichier' => $fichier->store($dossier, IMAGE_PRODUIT_DISQUE)];
    }
}
