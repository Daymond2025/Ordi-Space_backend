<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Commande\StoreCommandeRequest;
use App\Models\Adresse;
use App\Models\Client;
use App\Models\Commande;
use App\Models\FraisLivraisonProduit;
use App\Models\Garantie;
use App\Models\JournalAudit;
use App\Models\LigneCommande;
use App\Models\Livraison;
use App\Models\Message;
use App\Models\CanalVente;
use App\Models\Privilege;
use App\Models\Produit;
use App\Models\User;
use App\Models\UtilisationPrivilege;
use App\Services\NotificationService;
use App\Services\PushNotificationService;
use App\Services\Whatsapp\WhatsappBienvenueClient;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommandeController extends Controller
{
    public function __construct(private readonly PushNotificationService $push) {}

    /**
     * Transitions "problème" autorisées pour un coordinateur, avant
     * validation définitive — voir traiterProbleme(). Un retour direct
     * problème→VALIDEE n'est jamais permis : il faut repasser par EN_ATTENTE
     * puis valider(), pour ne pas dupliquer ses effets de bord (Garantie,
     * raccourci commande 100% numérique).
     */
    private const TRANSITIONS_PROBLEME = [
        STATUT_COMMANDE_EN_ATTENTE => [
            STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_CLIENT_INJOIGNABLE, STATUT_COMMANDE_NUMERO_INCORRECT,
        ],
        STATUT_COMMANDE_REPORTEE => [STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_ANNULEE],
        STATUT_COMMANDE_CLIENT_INJOIGNABLE => [STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_ANNULEE],
        STATUT_COMMANDE_NUMERO_INCORRECT => [STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_ANNULEE],
    ];

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = Commande::with(['client.user', 'commercial.user', 'canalVente', 'lignes.produit.images', 'lignes.produit.categorie', 'livraison']);

        match ($user->type_utilisateur) {
            ROLE_CLIENT => $query->where('client_id', $user->id),
            ROLE_COMMERCIAL => $query->where('commercial_id', $user->id),
            ROLE_COORDINATEUR => $this->filtrerPourCoordinateur($query, $request),
            ROLE_LIVREUR => $query->whereHas('livraison', fn ($q) => $q->where('livreur_id', $user->id)),
            default => null, // administrateur : aucun filtre.
        };

        return $this->success($query->latest('date_commande')->paginate(paginate_per_page($request)));
    }

    /**
     * Comportement par défaut (sans ?statut=) inchangé : file d'attente des
     * commandes en_attente. Nouveau : ?statut=tous (aucune restriction) et
     * ?statut=a,b,c (plusieurs statuts), en plus du filtre à un seul statut
     * déjà existant — la vision globale du coordinateur (cahier des charges
     * Espace Coordinateur) sans casser un usage déjà en place côté Admin_Web.
     */
    private function filtrerPourCoordinateur($query, Request $request)
    {
        if (! $request->filled('statut')) {
            return $query->where('statut_commande', STATUT_COMMANDE_EN_ATTENTE);
        }

        $statut = $request->string('statut')->toString();

        if ($statut === 'tous') {
            return $query;
        }

        return $query->whereIn('statut_commande', explode(',', $statut));
    }

    public function show(Request $request, Commande $commande): JsonResponse
    {
        $this->autoriserAcces($request, $commande);

        $relations = ['lignes.produit.images', 'lignes.produit.categorie', 'livraison', 'paiement', 'canalVente'];
        $estCoordinateurOuAdmin = in_array($request->user()->type_utilisateur, [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR], true);
        // Écran détail commande (apps Fournisseur et Commercial) — même
        // "apercu" que Coordinateur/Admin (client.user + livraison.adresse.
        // localite suffisent à Commande::versApercu()), jamais les relations
        // strictement internes au staff ci-dessous (commission, parrain...).
        // ROLE_COMMERCIAL ajouté (retour de test réel, première app
        // Commercial) : sans lui, meta.apercu restait vide pour ce rôle et
        // l'écran détail commande restait bloqué sur "Chargement…".
        $estStaffOuFournisseur = $estCoordinateurOuAdmin
            || in_array($request->user()->type_utilisateur, [ROLE_FOURNISSEUR, ROLE_COMMERCIAL], true);

        if ($estStaffOuFournisseur) {
            $relations = array_merge($relations, ['client.user', 'livraison.adresse.localite']);
        }

        if ($estCoordinateurOuAdmin) {
            $relations = array_merge($relations, [
                'commercial.user', 'coordinateur.user', 'parrain.user', 'privilege',
                'lignes.produit.fournisseur.user', 'livraison.livreur.user',
            ]);
        }

        $commande->load($relations);

        // "apercu" (écran détail Coordinateur/Admin/Fournisseur) : mêmes
        // champs que l'instantané figé du message "commande_creee", mais
        // recalculés à la demande pour refléter l'état courant — voir
        // Commande::versApercu().
        $meta = $estStaffOuFournisseur ? ['apercu' => $commande->versApercu()] : [];

        // App Commercial : boutons « Modifier » / « Supprimer » de l'écran détail,
        // plus la localité et la précision actuelles pour préremplir la correction.
        if ($request->user()->type_utilisateur === ROLE_COMMERCIAL) {
            $adresse = $commande->livraison?->adresse;
            $meta['actions'] = [
                'modifiable' => $commande->estModifiableParCommercial($request->user()),
                'supprimable' => $commande->estSupprimableParCommercial($request->user()),
            ];
            // Bouton WhatsApp vers le client (WhatsApp du commercial) : lien de
            // l'app client, numéro prérempli, à glisser dans le message.
            $telephoneClient = $commande->client?->user?->telephone;
            $meta['lien_app_client'] = $telephoneClient ? app(WhatsappBienvenueClient::class)->lienApp($telephoneClient) : null;
            $meta['livraison'] = $commande->livraison ? [
                'localite_id' => $adresse?->localite_id,
                'precision' => $adresse?->precision_lieu,
                'date_livraison_prevue' => $commande->livraison->date_livraison_prevue,
                'frais_livraison' => (float) $commande->frais_livraison,
            ] : null;
        }

        return $this->success($commande, meta: $meta);
    }

    /**
     * Un coordinateur signale un problème rencontré avant validation (numéro
     * incorrect, client injoignable, report) ou reprend/abandonne une
     * commande déjà signalée — voir TRANSITIONS_PROBLEME.
     */
    public function traiterProbleme(Request $request, Commande $commande): JsonResponse
    {
        abort_unless($request->user()->can(PERMISSION_COMMANDES_TRAITER), 403);

        $data = $request->validate([
            'statut_commande' => ['required', 'in:'.implode(',', [
                STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_CLIENT_INJOIGNABLE,
                STATUT_COMMANDE_NUMERO_INCORRECT, STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_ANNULEE,
            ])],
            'motif' => ['nullable', 'string', 'max:500'],
            'date_report' => ['nullable', 'date', 'after:now'],
        ]);

        $cible = $data['statut_commande'];
        $autorises = self::TRANSITIONS_PROBLEME[$commande->statut_commande] ?? [];

        if (! in_array($cible, $autorises, true)) {
            throw ValidationException::withMessages([
                'statut_commande' => ["Transition de « {$commande->statut_commande} » vers « {$cible} » non autorisée."],
            ]);
        }

        DB::transaction(function () use ($commande, $cible, $data, $request) {
            $commande->enregistrerSuiviClient(
                $cible,
                $data['motif'] ?? null,
                isset($data['date_report']) ? \Illuminate\Support\Carbon::parse($data['date_report']) : null,
                $request->user()->id,
            );

            // Seule une annulation libère le stock réservé — les autres
            // statuts "problème" laissent la commande vivante, en attente
            // de résolution (même logique que Admin\CommandeController::changerStatut()).
            if ($cible === STATUT_COMMANDE_ANNULEE) {
                foreach ($commande->lignes()->with('produit')->get() as $ligne) {
                    $ligne->produit?->increment('quantite_stock', $ligne->quantite);
                }
            }

            $commande->update(['statut_commande' => $cible]);
        });

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Statut de la commande n°{$commande->id} changé à « {$cible} » par un coordinateur."
                .(($data['motif'] ?? null) ? " Motif : {$data['motif']}." : ''),
            commandeId: $commande->id,
            donnees: ['statut_apres' => $cible],
        );

        return $this->success($commande->fresh());
    }

    /**
     * Écran détail commande (Espace Coordinateur) : liberté totale de statut,
     * sans passer par la machine à états stricte de traiterProbleme() — un
     * coordinateur sur le terrain doit pouvoir par exemple annuler une
     * commande en pleine livraison. `en_livraison` est volontairement exclu :
     * cette transition a toujours besoin d'un livreur, donc passe par
     * assignerLivreur() (déjà l'action "Envoyer à un livreur"/"Livraison en
     * cours" côté front).
     *
     * App Commercial (retour de test réel) : même écran/même bouton, mais
     * périmètre volontairement réduit (décision PDG) — seulement 3 statuts
     * (en_attente/reportee/annulee, jamais valider/préparer/livrer, qui
     * restent la main du Coordinateur), et seulement sur SES PROPRES
     * commandes (jamais celles d'un autre commercial). Vérifié ici, pas
     * seulement caché côté front : PERMISSION_COMMANDES_CHANGER_STATUT seule
     * ne suffit pas à distinguer les deux rôles.
     */
    public function changerStatut(Request $request, Commande $commande): JsonResponse
    {
        abort_unless($request->user()->can(PERMISSION_COMMANDES_CHANGER_STATUT), 403);

        $estCommercial = $request->user()->type_utilisateur === ROLE_COMMERCIAL;

        if ($estCommercial) {
            abort_unless($commande->commercial_id === $request->user()->id, 403);
        }

        $statutsAutorises = $estCommercial
            ? [STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_ANNULEE]
            : [
                STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION,
                STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE, STATUT_COMMANDE_REPORTEE,
                STATUT_COMMANDE_CLIENT_INJOIGNABLE, STATUT_COMMANDE_NUMERO_INCORRECT,
            ];

        $data = $request->validate([
            'statut_commande' => ['required', 'in:'.implode(',', $statutsAutorises)],
            'motif' => ['nullable', 'string', 'max:500'],
            // Livraison reportée : nouvelle date convenue avec le client.
            'date_report' => ['nullable', 'date', 'after:now'],
        ]);

        $cible = $data['statut_commande'];
        DB::transaction(function () use ($commande, $cible, $data, $request) {
            $commande->enregistrerSuiviClient(
                $cible,
                $data['motif'] ?? null,
                isset($data['date_report']) ? \Illuminate\Support\Carbon::parse($data['date_report']) : null,
                $request->user()->id,
            );
            $commande->appliquerChangementStatut($cible, coordinateurId: $request->user()->id);
        });

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Statut de la commande n°{$commande->id} changé à « {$cible} » par un ".($estCommercial ? 'commercial' : 'coordinateur').'.'
                .(($data['motif'] ?? null) ? " Motif : {$data['motif']}." : ''),
            commandeId: $commande->id,
            donnees: ['statut_apres' => $cible],
        );

        return $this->success($commande->fresh(['livraison', 'lignes.garantie']));
    }

    /**
     * Étape 1-2 du processus de commande : le client (ou le commercial en
     * son nom) passe la commande ; elle attend ensuite la validation du
     * coordinateur (statut "en_attente").
     */
    public function store(StoreCommandeRequest $request): JsonResponse
    {
        $commande = DB::transaction(function () use ($request) {
            $produits = Produit::whereIn('id', collect($request->input('lignes'))->pluck('produit_id'))
                ->where('statut_produit', STATUT_PRODUIT_VALIDE)
                ->lockForUpdate()
                ->get()
                ->keyBy('id');

            $montantTotal = 0;
            $lignesAPersister = [];
            $necessiteLivraison = false;

            foreach ($request->input('lignes') as $ligne) {
                $produit = $produits->get($ligne['produit_id']);

                if (! $produit) {
                    throw ValidationException::withMessages([
                        'lignes' => ["Le produit #{$ligne['produit_id']} n'est pas disponible à la vente."],
                    ]);
                }

                if ($produit->quantite_stock < $ligne['quantite']) {
                    throw ValidationException::withMessages([
                        'lignes' => ["Stock insuffisant pour « {$produit->nom_produit} »."],
                    ]);
                }

                if (! $produit->estNumerique()) {
                    $necessiteLivraison = true;
                }

                // prix_vente (fixé à la publication) est ce que paie le
                // client ; prix (partenaire) n'est snapshotté séparément que
                // si le produit est passé par le nouvel écran de publication
                // (prix_vente non nul) — sinon prix_partenaire_unitaire reste
                // null pour que crediterFournisseursSiEligible() retombe sur
                // l'ancien calcul taux_commission (produits publiés avant
                // cette fonctionnalité).
                $prixVente = $produit->prix_vente ?? $produit->prix;

                // Un Admin peut négocier le prix pour une vente enregistrée
                // manuellement (ex. accord téléphonique, "Enregistrer un
                // achat" sur la fiche client) — tous les autres rôles
                // restent au prix catalogue, même s'ils envoient ce champ
                // (ignoré silencieusement). N'affecte jamais
                // prix_partenaire_unitaire ci-dessous : la commission du
                // fournisseur reste calculée sur le vrai prix du produit.
                if ($request->user()->type_utilisateur === ROLE_ADMINISTRATEUR && isset($ligne['prix_unitaire'])) {
                    $prixVente = (float) $ligne['prix_unitaire'];
                }

                $sousTotal = $prixVente * $ligne['quantite'];
                $montantTotal += $sousTotal;

                // Même garde Admin-only que prix_unitaire ci-dessus — durée
                // négociée pour une vente enregistrée manuellement (écran
                // "Nouvelle commande"). Absente, Garantie::genererPourCommande()
                // retombe sur Produit::duree_garantie_mois comme avant. Une
                // durée courte (semaines) arrive en jours plutôt qu'en mois —
                // jamais les deux à la fois pour une même ligne.
                $estAdmin = $request->user()->type_utilisateur === ROLE_ADMINISTRATEUR;
                $dureeGarantieMois = $estAdmin && isset($ligne['duree_garantie_mois']) ? (int) $ligne['duree_garantie_mois'] : null;
                $dureeGarantieJours = $estAdmin && isset($ligne['duree_garantie_jours']) ? (int) $ligne['duree_garantie_jours'] : null;

                $lignesAPersister[] = [
                    'produit_id' => $produit->id,
                    'quantite' => $ligne['quantite'],
                    'prix_unitaire' => $prixVente,
                    'prix_partenaire_unitaire' => $produit->prix_vente !== null ? $produit->prix : null,
                    'duree_garantie_mois' => $dureeGarantieMois,
                    'duree_garantie_jours' => $dureeGarantieJours,
                ];

                $produit->decrement('quantite_stock', $ligne['quantite']);
            }

            // Un panier 100% numérique (logiciels) n'a rien à livrer ; sinon
            // une adresse valide est obligatoire.
            if ($necessiteLivraison && ! $request->filled('adresse_id')) {
                throw ValidationException::withMessages([
                    'adresse_id' => ['Une adresse de livraison est requise pour cette commande.'],
                ]);
            }

            $clientId = $request->clientIdResolu();

            [$privilege, $montantRemise] = $this->resoudrePrivilege(
                $request->input('code_promo'),
                $clientId,
                $montantTotal
            );

            $livraisonGratuite = $this->estDeuxiemeCommandeEligible($clientId);

            // Frais saisis à la main par un Admin, un Commercial ou un
            // Coordinateur qui vend (écran "Nouvelle commande" : les frais
            // proposés restent corrigeables). Sinon, toujours le calcul
            // automatique (barème FraisLivraisonProduit).
            $peutFixerFrais = in_array($request->user()->type_utilisateur, [ROLE_ADMINISTRATEUR, ROLE_COMMERCIAL, ROLE_COORDINATEUR], true);
            if ($peutFixerFrais && $necessiteLivraison && $request->filled('frais_livraison')) {
                $fraisLivraison = (float) $request->input('frais_livraison');
            } else {
                $fraisLivraison = $necessiteLivraison
                    ? $this->calculerFraisLivraison(
                        Adresse::findOrFail($request->integer('adresse_id')),
                        $lignesAPersister,
                        $produits,
                        $livraisonGratuite
                    )
                    : 0.0;
            }

            $dateTransmission = $this->resoudreDateTransmission($request);

            $commande = Commande::create([
                'client_id' => $clientId,
                'commercial_id' => $this->resoudreCommercial($request->user()),
                'cree_par_id' => $request->user()->id,
                'canal_vente_id' => $this->resoudreCanalVente($request),
                'privilege_id' => $privilege?->id,
                'parrain_id' => $this->resoudreParrain($request->input('code_parrainage'), $clientId),
                'livraison_gratuite_appliquee' => $livraisonGratuite,
                'statut_commande' => STATUT_COMMANDE_EN_ATTENTE,
                'montant_total' => $montantTotal,
                'montant_remise' => $montantRemise,
                'frais_livraison' => $fraisLivraison,
                'bonus_offerts' => $request->input('bonus_offerts'),
                'notes' => $request->input('notes'),
                'date_commande' => now(),
                'date_transmission' => $dateTransmission,
            ]);

            foreach ($lignesAPersister as $ligne) {
                LigneCommande::create([...$ligne, 'commande_id' => $commande->id]);
            }

            if ($necessiteLivraison) {
                Livraison::create([
                    'commande_id' => $commande->id,
                    'adresse_id' => $request->integer('adresse_id'),
                    'statut_livraison' => STATUT_LIVRAISON_EN_PREPARATION,
                    // Renseignée uniquement par l'écran "Nouvelle commande" —
                    // colonne existante, jusqu'ici jamais alimentée.
                    'date_livraison_prevue' => $request->input('date_livraison_prevue'),
                ]);
            }

            if ($privilege) {
                UtilisationPrivilege::create([
                    'privilege_id' => $privilege->id,
                    'client_id' => $clientId,
                    'commande_id' => $commande->id,
                    'montant_remise' => $montantRemise,
                    'date_utilisation' => now(),
                ]);
            }

            $this->publierMessageCommandeCreee($request, $commande, $produits->get($lignesAPersister[0]['produit_id']));

            return $commande;
        });

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_CREEE,
            'commande',
            "A passé une commande de {$commande->montant_total} CFA (n°{$commande->id}).",
            commandeId: $commande->id,
        );

        if ($commande->privilege_id) {
            JournalAudit::enregistrer(
                $commande->client_id,
                ACTION_PRIVILEGE_UTILISE,
                'privilege',
                "A utilisé un code promo sur la commande n°{$commande->id}."
            );
        }

        return $this->success($commande->load('lignes.produit'), status: 201);
    }

    /**
     * Publie dans la discussion produit un instantané immuable de la
     * commande au moment de sa création (prix, client, livraison, bonus) —
     * distinct de la pastille de suivi de statut (MessageController::
     * formaterCommandeCarte()), qui elle continue d'évoluer en direct.
     * Seul type de message à renseigner les deux FK à la fois (contrairement
     * à la convention "l'un des deux" des messages plats) : `produit_id` pour
     * apparaître dans le fil principal comme un message normal, `commande_id`
     * pour compter dans le badge non-lu de cette commande précise.
     */
    private function publierMessageCommandeCreee(StoreCommandeRequest $request, Commande $commande, Produit $produit): void
    {
        Message::create([
            'produit_id' => $produit->id,
            'commande_id' => $commande->id,
            'auteur_id' => $request->user()->id,
            'type' => TYPE_MESSAGE_COMMANDE_CREEE,
            // Commande programmée : la carte n'apparaît dans le fil de la
            // coordination qu'au moment de la transmission (voir
            // MessageController::messagesProduitVisibles()).
            'date_envoi' => $commande->date_transmission ?? now(),
            'donnees' => $commande->versApercu(),
        ]);
    }

    /**
     * Étape 3 : le coordinateur valide la commande, ce qui débloque sa
     * préparation par le fournisseur. Statut re-vérifié sous verrou (audit
     * sécurité) : sans ça, deux requêtes "valider" quasi simultanées sur la
     * même commande (double-clic, retry réseau) pouvaient toutes les deux
     * lire "en_attente" avant qu'aucune n'ait commité son update, et donc
     * toutes les deux créditer la commission commerciale.
     */
    public function valider(Request $request, Commande $commande): JsonResponse
    {
        abort_unless($request->user()->can(PERMISSION_COMMANDES_VALIDER), 403);

        $commande = DB::transaction(function () use ($request, $commande) {
            // Re-sélection sous verrou : $commande (chargé avant la
            // transaction par le route model binding) peut être périmé.
            $commande = Commande::where('id', $commande->id)->lockForUpdate()->first();

            if ($commande->statut_commande !== STATUT_COMMANDE_EN_ATTENTE) {
                throw ValidationException::withMessages([
                    'statut_commande' => ['Cette commande a déjà été traitée.'],
                ]);
            }

            $estNumerique = ! $commande->livraison;

            $commande->update([
                'coordinateur_id' => $request->user()->id,
                'date_validation' => now(),
                // Une commande 100% numérique n'a rien à préparer ni à livrer :
                // elle est directement considérée "livrée" une fois validée.
                'statut_commande' => $estNumerique ? STATUT_COMMANDE_LIVREE : STATUT_COMMANDE_VALIDEE,
            ]);

            if ($estNumerique) {
                Garantie::genererPourCommande($commande);
            }

            // "Commande validé" ("Mes paiements", app Commercial) — chemin
            // principal de validation, ne passe pas par appliquerChangementStatut().
            $commande->crediterCommissionCommercialSiEligible();

            return $commande;
        });

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Commande n°{$commande->id} validée par le coordinateur.",
            commandeId: $commande->id,
            donnees: ['statut_apres' => $commande->statut_commande],
        );

        return $this->success($commande->fresh());
    }

    /**
     * Étape 4 : le fournisseur signale que le colis est prêt — la livraison
     * devient visible dans le vivier des livreurs.
     */
    public function marquerPreparee(Request $request, Commande $commande): JsonResponse
    {
        $livraison = $commande->livraison;
        $estFournisseurConcerne = $commande->lignes()
            ->whereHas('produit', fn ($q) => $q->where('fournisseur_id', $request->user()->id))
            ->exists();

        abort_unless($livraison && $estFournisseurConcerne, 403);

        if ($commande->statut_commande !== STATUT_COMMANDE_VALIDEE) {
            throw ValidationException::withMessages([
                'statut_commande' => ['La commande doit être validée avant préparation.'],
            ]);
        }

        $commande->update(['statut_commande' => STATUT_COMMANDE_EN_PREPARATION]);
        $livraison->update(['statut_livraison' => STATUT_LIVRAISON_EN_ATTENTE_LIVREUR]);

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Commande n°{$commande->id} marquée prête par le fournisseur.",
            commandeId: $commande->id,
        );

        $this->notifierLivreursDisponibles($commande->fresh('livraison'));

        return $this->success($commande->fresh('livraison'));
    }

    /**
     * Écran "Recherche d'un livreur" (app Fournisseur) — le fournisseur
     * renonce à la mise en recherche avant qu'un livreur n'ait accepté.
     * Symétrique exact de marquerPreparee() : remet commande/livraison dans
     * l'état où elles étaient juste avant (voir CommandeController::store(),
     * une livraison naît toujours en STATUT_LIVRAISON_EN_PREPARATION).
     */
    public function annulerRecherche(Request $request, Commande $commande): JsonResponse
    {
        $livraison = $commande->livraison;
        $estFournisseurConcerne = $commande->lignes()
            ->whereHas('produit', fn ($q) => $q->where('fournisseur_id', $request->user()->id))
            ->exists();

        abort_unless($livraison && $estFournisseurConcerne, 403);

        if ($commande->statut_commande !== STATUT_COMMANDE_EN_PREPARATION || $livraison->statut_livraison !== STATUT_LIVRAISON_EN_ATTENTE_LIVREUR) {
            throw ValidationException::withMessages([
                'statut_commande' => ["Cette commande n'est pas en recherche de livreur."],
            ]);
        }

        $commande->update(['statut_commande' => STATUT_COMMANDE_VALIDEE]);
        $livraison->update(['statut_livraison' => STATUT_LIVRAISON_EN_PREPARATION]);

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Recherche de livreur annulée par le fournisseur pour la commande n°{$commande->id}.",
            commandeId: $commande->id,
        );

        return $this->success($commande->fresh('livraison'));
    }

    /**
     * Écran "Recherche d'un livreur" (app Fournisseur) — relève le frais de
     * livraison d'un pas fixe pour inciter les livreurs disponibles à
     * accepter plus vite, et les notifie à nouveau (voir FRAIS_LIVRAISON_INCREMENT).
     */
    public function augmenterFraisLivraison(Request $request, Commande $commande): JsonResponse
    {
        $livraison = $commande->livraison;
        $estFournisseurConcerne = $commande->lignes()
            ->whereHas('produit', fn ($q) => $q->where('fournisseur_id', $request->user()->id))
            ->exists();

        abort_unless($livraison && $estFournisseurConcerne, 403);
        abort_unless($livraison->statut_livraison === STATUT_LIVRAISON_EN_ATTENTE_LIVREUR, 422);

        $commande->update(['frais_livraison' => (float) $commande->frais_livraison + FRAIS_LIVRAISON_INCREMENT]);

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Frais de livraison relevés à {$commande->frais_livraison} FCFA par le fournisseur pour la commande n°{$commande->id}.",
            commandeId: $commande->id,
        );

        $this->notifierLivreursDisponibles($commande->fresh('livraison'));

        return $this->success($commande->fresh());
    }

    /**
     * "Assigner une nouvelle mission" (feuille détail livreur, app
     * Fournisseur) — contrairement à assignerLivreur() (Coordinateur,
     * réassignation managériale libre depuis n'importe quel statut), ici le
     * fournisseur choisit un livreur précis pour SA PROPRE commande, mais
     * UNIQUEMENT depuis le vivier (`EN_ATTENTE_LIVREUR`, pas encore prise) —
     * jamais une réaffectation arbitraire. Reste cohérent avec "Envoyer à un
     * livreur" (EcranRechercheLivreur.tsx) qui n'autorise pas de choix
     * manuel : ici c'est un choix manuel, mais borné au vivier de SES
     * propres commandes, pas un pouvoir de réaffectation générale.
     */
    public function assignerLivreurParFournisseur(Request $request, Commande $commande): JsonResponse
    {
        $livraison = $commande->livraison;
        $estFournisseurConcerne = $commande->lignes()
            ->whereHas('produit', fn ($q) => $q->where('fournisseur_id', $request->user()->id))
            ->exists();

        abort_unless($livraison && $estFournisseurConcerne, 403);
        abort_unless($livraison->statut_livraison === STATUT_LIVRAISON_EN_ATTENTE_LIVREUR, 422);

        $data = $request->validate(['livreur_id' => ['required', 'exists:livreurs,user_id']]);

        DB::transaction(function () use ($commande, $data) {
            $commande->livraison->update([
                'livreur_id' => $data['livreur_id'],
                'statut_livraison' => STATUT_LIVRAISON_ASSIGNEE,
            ]);
            $commande->update(['statut_commande' => STATUT_COMMANDE_EN_LIVRAISON]);
        });

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Commande n°{$commande->id} assignée au livreur (user #{$data['livreur_id']}) par le fournisseur.",
            commandeId: $commande->id,
            donnees: ['statut_apres' => STATUT_COMMANDE_EN_LIVRAISON, 'livreur_id' => $data['livreur_id']],
        );

        return $this->success($commande->fresh('livraison'));
    }

    /**
     * "Les livreurs les plus proches reçoivent comme un appel" — le projet
     * n'a aucune position GPS livreur ni notion fiable de proximité
     * (Livreur::zone_couverture est un texte libre jamais utilisé pour
     * filtrer ailleurs) : on cible tous les livreurs actuellement "en ligne"
     * (Livreur::disponible), seul signal réel de "cherche du travail
     * maintenant" qui existe déjà dans le projet.
     */
    private function notifierLivreursDisponibles(Commande $commande): void
    {
        $adresse = $commande->livraison?->adresse;
        $zone = $adresse ? ($adresse->localite ? "{$adresse->ville}, {$adresse->localite->nom}" : $adresse->ville) : null;
        $frais = number_format((float) $commande->frais_livraison, 0, ',', '.');

        $corps = "Commande n°{$commande->id}".($zone ? " — {$zone}" : '')." — {$frais} FCFA de frais de livraison.";

        NotificationService::notifier(
            NotificationService::livreursDisponibles(),
            'livraison_disponible',
            'Nouvelle livraison disponible',
            $corps,
            '/',
            urgente: true,
        );
    }

    /**
     * Onglet "Suivi" (Espace Coordinateur) — timeline chronologique des
     * changements de statut de cette commande, avec l'acteur.
     */
    public function suivi(Request $request, Commande $commande): JsonResponse
    {
        $this->autoriserAcces($request, $commande);

        return $this->success(
            JournalAudit::where('commande_id', $commande->id)
                ->with('acteur:id,nom,prenom,type_utilisateur')
                ->orderBy('date_heure')
                ->get(['id', 'action', 'details', 'donnees', 'date_heure', 'acteur_id'])
        );
    }

    /**
     * Action rapide "transmettre à un livreur" (Espace Coordinateur) —
     * réassignation managériale, à la différence de LivraisonController::
     * affecter() (un livreur qui prend lui-même une livraison libre).
     */
    public function assignerLivreur(Request $request, Commande $commande): JsonResponse
    {
        abort_unless($request->user()->can(PERMISSION_LIVRAISONS_ASSIGNER), 403);

        $data = $request->validate(['livreur_id' => ['required', 'exists:livreurs,user_id']]);

        $commande->loadMissing('livraison');
        abort_unless($commande->livraison, 422);

        // Aucune restriction de statut source : un coordinateur sur le
        // terrain doit pouvoir transmettre à un livreur depuis n'importe quel
        // statut (y compris en_attente ou un statut "problème" fraîchement
        // résolu), pas seulement validee/en_preparation/en_livraison — même
        // philosophie de liberté totale que changerStatut(). Seule contrainte
        // réelle : la commande doit avoir une livraison (pas 100% numérique).
        // 'assignee' (pas 'en_cours' directement) : le livreur doit accepter
        // la mission avant qu'elle ne devienne active — voir LivraisonController
        // ::accepter(). date_prise_en_charge n'est posée qu'à ce moment-là.
        DB::transaction(function () use ($commande, $data) {
            $commande->livraison->update([
                'livreur_id' => $data['livreur_id'],
                'statut_livraison' => STATUT_LIVRAISON_ASSIGNEE,
            ]);
            $commande->update(['statut_commande' => STATUT_COMMANDE_EN_LIVRAISON]);
        });

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Commande n°{$commande->id} transmise au livreur (user #{$data['livreur_id']}) par le coordinateur.",
            commandeId: $commande->id,
            donnees: ['statut_apres' => STATUT_COMMANDE_EN_LIVRAISON, 'livreur_id' => $data['livreur_id']],
        );

        return $this->success($commande->fresh('livraison'));
    }

    /**
     * Livraison programmée par un commercial : la commande n'est transmise
     * à la coordination qu'une heure avant la date choisie. Livraison
     * immédiate (pas de date), date trop proche ou autre rôle : transmise
     * tout de suite (null).
     */
    private function resoudreDateTransmission(StoreCommandeRequest $request): ?\Illuminate\Support\Carbon
    {
        if ($request->user()->type_utilisateur !== ROLE_COMMERCIAL || ! $request->filled('date_livraison_prevue')) {
            return null;
        }

        $dateLivraison = \Illuminate\Support\Carbon::parse($request->input('date_livraison_prevue'));

        if ($dateLivraison->isPast()) {
            throw ValidationException::withMessages([
                'date_livraison_prevue' => ['La date de livraison doit être dans le futur.'],
            ]);
        }

        $transmission = $dateLivraison->copy()->subHour();

        return $transmission->isFuture() ? $transmission : null;
    }

    /**
     * Un commercial humain enregistre sous son propre identifiant ; un client
     * qui commande lui-même depuis l'appli est rattaché à l'agent IA système
     * (aucun commercial humain n'intervient) — voir DatabaseSeeder::seedAgentIa().
     */
    private function resoudreCommercial(User $user): int
    {
        if ($user->type_utilisateur === ROLE_COMMERCIAL) {
            return $user->id;
        }

        $agentId = User::where('email', AGENT_IA_EMAIL)->where('type_utilisateur', ROLE_COMMERCIAL)->value('id');

        abort_unless($agentId, 500, "Agent IA système introuvable — relancez le seeder.");

        return $agentId;
    }

    /**
     * Un commercial ou un coordinateur (qui relaie une vente WhatsApp/Facebook
     * via l'Espace Coordinateur) peut préciser le canal d'origine ; un client
     * qui commande lui-même passe toujours par la boutique de l'appli.
     */
    private function resoudreCanalVente(Request $request): int
    {
        if (in_array($request->user()->type_utilisateur, [ROLE_COMMERCIAL, ROLE_COORDINATEUR], true)
            && $request->filled('canal_vente_id')) {
            return $request->integer('canal_vente_id');
        }

        $canalId = CanalVente::where('nom_canal', CANAL_VENTE_BOUTIQUE_APPLICATION)->value('id');

        abort_unless($canalId, 500, 'Canal "Boutique application" introuvable — relancez le seeder.');

        return $canalId;
    }

    /**
     * Vérifie et calcule l'effet d'un code Privilège Space, s'il est fourni.
     *
     * @return array{0: ?Privilege, 1: float}
     */
    private function resoudrePrivilege(?string $code, int $clientId, float $montantTotal): array
    {
        if (! $code) {
            return [null, 0.0];
        }

        $privilege = Privilege::where('code_promo', $code)->first();

        if (! $privilege || ! $privilege->actif || ! $privilege->estValidePourDate()) {
            throw ValidationException::withMessages([
                'code_promo' => ['Ce code promo est invalide ou expiré.'],
            ]);
        }

        if ($privilege->limite_utilisation_par_client !== null) {
            $dejaUtilise = UtilisationPrivilege::where('privilege_id', $privilege->id)
                ->where('client_id', $clientId)
                ->count();

            if ($dejaUtilise >= $privilege->limite_utilisation_par_client) {
                throw ValidationException::withMessages([
                    'code_promo' => ['Ce privilège a déjà été utilisé le nombre maximal de fois autorisé.'],
                ]);
            }
        }

        return [$privilege, $privilege->calculerRemise($montantTotal)];
    }

    /**
     * Résout le code de parrainage personnel d'un client ("Carte invitation").
     * Le filleul le saisit ; le parrain sera crédité sur son portefeuille à
     * la livraison — voir LivraisonController::livrer().
     */
    private function resoudreParrain(?string $code, int $clientId): ?int
    {
        if (! $code) {
            return null;
        }

        $parrain = Client::where('code_parrainage', $code)->first();

        if (! $parrain) {
            throw ValidationException::withMessages([
                'code_parrainage' => ['Code de parrainage introuvable.'],
            ]);
        }

        if ($parrain->user_id === $clientId) {
            throw ValidationException::withMessages([
                'code_parrainage' => ['Vous ne pouvez pas utiliser votre propre code de parrainage.'],
            ]);
        }

        return $parrain->user_id;
    }

    /**
     * "Carte free" : livraison gratuite automatique à la 2e commande d'un
     * client, si l'Admin a activé ce privilège dans le catalogue — neutralise
     * le frais de livraison calculé par calculerFraisLivraison() ci-dessous.
     */
    private function estDeuxiemeCommandeEligible(int $clientId): bool
    {
        $privilegeActif = Privilege::where('type_privilege', TYPE_PRIVILEGE_LIVRAISON_GRATUITE)
            ->where('actif', true)
            ->exists();

        if (! $privilegeActif) {
            return false;
        }

        $nombreCommandesPrecedentes = Commande::where('client_id', $clientId)->count();

        return ($nombreCommandesPrecedentes + 1) === SEUIL_COMMANDE_LIVRAISON_GRATUITE;
    }

    /**
     * Frais de livraison : somme, une fois par ligne produit physique (pas
     * multiplié par la quantité — coût forfaitaire par produit/expédition),
     * du tarif défini par le fournisseur/admin pour la localité de l'adresse
     * choisie. Aucun tarif défini pour une localité → commande bloquée
     * (décision PDG : pas de repli silencieux à 0).
     *
     * @param  array<int, array{produit_id: int, quantite: int, prix_unitaire: mixed}>  $lignesAPersister
     * @param  \Illuminate\Support\Collection<int, Produit>  $produits
     */
    private function calculerFraisLivraison(Adresse $adresse, array $lignesAPersister, $produits, bool $livraisonGratuite): float
    {
        if ($livraisonGratuite) {
            return 0.0;
        }

        if ($adresse->localite_id === null) {
            throw ValidationException::withMessages([
                'adresse_id' => ["Cette adresse ne précise pas de localité reconnue — ajoutez une nouvelle adresse avec une localité pour commander un produit à livraison physique."],
            ]);
        }

        $total = 0.0;

        foreach ($lignesAPersister as $ligne) {
            $produit = $produits->get($ligne['produit_id']);

            if ($produit->estNumerique()) {
                continue;
            }

            $frais = FraisLivraisonProduit::where('produit_id', $produit->id)
                ->where('localite_id', $adresse->localite_id)
                ->value('montant');

            if ($frais === null) {
                throw ValidationException::withMessages([
                    'lignes' => ["Aucun frais de livraison n'est défini pour « {$produit->nom_produit} » vers « {$adresse->localite->nom} »."],
                ]);
            }

            $total += (float) $frais;
        }

        return $total;
    }

    private function autoriserAcces(Request $request, Commande $commande): void
    {
        abort_unless($commande->estAccessiblePar($request->user()), 403);
    }
}
