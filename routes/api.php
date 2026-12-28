<?php

use App\Http\Controllers\Api\Admin\AdministrateurController;
use App\Http\Controllers\Api\Admin\ApprovisionnementPartenaireController as AdminApprovisionnementPartenaireController;
use App\Http\Controllers\Api\Admin\AssistantIaController as AdminAssistantIaController;
use App\Http\Controllers\Api\Admin\BoutiqueController as AdminBoutiqueController;
use App\Http\Controllers\Api\Admin\ClientController;
use App\Http\Controllers\Api\Admin\CommandeController as AdminCommandeController;
use App\Http\Controllers\Api\Admin\CommercialController as AdminCommercialController;
use App\Http\Controllers\Api\Admin\CoordinateurController as AdminCoordinateurController;
use App\Http\Controllers\Api\Admin\FideliteController;
use App\Http\Controllers\Api\Admin\ImportClientController;
use App\Http\Controllers\Api\Admin\JetonMcpController as AdminJetonMcpController;
use App\Http\Controllers\Api\Admin\LivreurController as AdminLivreurController;
use App\Http\Controllers\Api\Admin\NouvelleCommandeClientController as AdminNouvelleCommandeClientController;
use App\Http\Controllers\Api\Admin\PartenaireController as AdminPartenaireController;
use App\Http\Controllers\Api\Admin\QrCommercesController as AdminQrCommercesController;
use App\Http\Controllers\Api\Admin\RetraitController as AdminRetraitController;
use App\Http\Controllers\Api\Admin\StatistiqueController;
use App\Http\Controllers\Api\Admin\RechercheController as AdminRechercheController;
use App\Http\Controllers\Api\Admin\RapportController as AdminRapportController;
use App\Http\Controllers\Api\Admin\JournalAuditController as AdminJournalAuditController;
use App\Http\Controllers\Api\Admin\Stock;
use App\Http\Controllers\Api\Admin\UtilisateurController;
use App\Http\Controllers\Api\AppelController;
use App\Http\Controllers\Api\AssistantIaController;
use App\Http\Controllers\Api\Auth\AuthController;
use App\Http\Controllers\Api\Auth\TelephoneAuthController;
use App\Http\Controllers\Api\BoutiqueController;
use App\Http\Controllers\Api\BoutiquePubliqueController;
use App\Http\Controllers\Api\CategorieController;
use App\Http\Controllers\Api\ClientRapideController;
use App\Http\Controllers\Api\CommandeController;
use App\Http\Controllers\Api\CommandePartenaireClientController;
use App\Http\Controllers\Api\Commercial\CommandeController as CommercialCommandeController;
use App\Http\Controllers\Api\Commercial\EspaceController as CommercialEspaceController;
use App\Http\Controllers\Api\CommercialController;
use App\Http\Controllers\Api\Coordinateur\EspaceController as CoordinateurEspaceController;
use App\Http\Controllers\Api\Coordinateur\PortefeuilleController as CoordinateurPortefeuilleController;
use App\Http\Controllers\Api\FournisseurController;
use App\Http\Controllers\Api\GarantieController;
use App\Http\Controllers\Api\Garantix\AbonnementController;
use App\Http\Controllers\Api\Garantix\ExclusionController;
use App\Http\Controllers\Api\Garantix\FormuleController;
use App\Http\Controllers\Api\LivraisonController;
use App\Http\Controllers\Api\LivreurController;
use App\Http\Controllers\Api\LocaliteController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\MoiController;
use App\Http\Controllers\Api\PaiementController;
use App\Http\Controllers\Api\PanierController;
use App\Http\Controllers\Api\ParametreController;
use App\Http\Controllers\Api\Partenaire\ApprovisionnementController as PartenaireApprovisionnementController;
use App\Http\Controllers\Api\Partenaire\CommandeController as PartenaireCommandeController;
use App\Http\Controllers\Api\Partenaire\ConversationController as PartenaireConversationController;
use App\Http\Controllers\Api\Partenaire\EspacePartenaireController;
use App\Http\Controllers\Api\Partenaire\SavController as PartenaireSavController;
use App\Http\Controllers\Api\PortefeuilleController;
use App\Http\Controllers\Api\PrivilegeController;
use App\Http\Controllers\Api\ProduitController;
use App\Http\Controllers\Api\PushSubscriptionController;
use App\Http\Controllers\Api\QuestionFrequenteController;
use App\Http\Controllers\Api\ReclamationController;
use App\Http\Controllers\Api\Recruteur\RecruteurController;
use App\Http\Controllers\Api\ReponseRapideController;
use App\Http\Controllers\Api\RetourController;
use App\Http\Controllers\Api\Sav\DemandeSavController;
use App\Http\Controllers\Api\Sav\InterventionController;
use App\Http\Controllers\Api\Sav\RendezVousController;
use App\Http\Controllers\Api\TutorielController;
use App\Http\Controllers\Api\WaveWebhookController;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| API OrdiSpace — un seul namespace versionné, organisé par ressource
| métier (et non par application cliente) : Client, Fournisseur, Livreur,
| Coordinateur, Commercial et Admin consomment les mêmes endpoints, chacun
| recevant une vue adaptée à son rôle. Voir étude d'architecture technique.
|--------------------------------------------------------------------------
*/

Route::prefix('v1')->group(function () {

    Route::prefix('auth')->group(function () {
        Route::post('register', [AuthController::class, 'register']);
        Route::post('login', [AuthController::class, 'login'])->middleware('throttle:5,1');
        Route::post('verify-otp', [AuthController::class, 'verifyOtp'])->middleware(['throttle:5,1', 'throttle:otp-verify']);

        // Mot de passe oublié (personnel e-mail/mot de passe — pas le Client,
        // qui se connecte par téléphone/OTP). Voir AuthController.
        Route::prefix('mot-de-passe')->middleware('throttle:5,1')->group(function () {
            Route::post('oublie', [AuthController::class, 'oublierMotDePasse']);
            Route::post('reinitialiser', [AuthController::class, 'reinitialiserMotDePasse']);
        });

        // Connexion Client par téléphone (WhatsApp + OTP) — voir
        // TelephoneAuthController. La dernière étape réutilise verify-otp
        // ci-dessus, générique à tout utilisateur.
        Route::prefix('telephone')->middleware('throttle:5,1')->group(function () {
            Route::post('otp', [TelephoneAuthController::class, 'demanderOtp']);
            Route::post('inscription', [TelephoneAuthController::class, 'inscrire']);
        });

        Route::middleware('auth:sanctum')->group(function () {
            Route::post('logout', [AuthController::class, 'logout']);
            Route::get('me', [AuthController::class, 'me']);
        });
    });

    // Webhook Wave (encaissement Mobile Money à la livraison) — public par
    // nature (appelé par Wave, pas par un utilisateur connecté), sécurisé par
    // la signature "Wave-Signature" plutôt que par auth:sanctum. Voir
    // WaveWebhookController et App\Services\Wave\WaveCheckoutService.
    Route::post('webhooks/wave', [WaveWebhookController::class, 'handle']);

    // Catalogue public — navigation libre, sans compte (décision produit :
    // "entrée libre", seules les actions comme commander exigent un compte).
    Route::get('categories', [CategorieController::class, 'index']);
    Route::get('categories/filtres', [CategorieController::class, 'filtres']);
    Route::get('produits', [ProduitController::class, 'index']);
    // Doit être déclarée avant produits/{produit} ci-dessous : sinon la
    // liaison de modèle de route absorbe "activite-recente" comme un ID.
    Route::get('produits/activite-recente', [MessageController::class, 'produitsActifs'])
        ->middleware(['auth:sanctum', 'permission:'.PERMISSION_MESSAGES_PRODUIT_GERER]);
    // Même précaution d'ordre que activite-recente ci-dessus.
    Route::get('produits/statistiques', [ProduitController::class, 'statistiques'])
        ->middleware(['auth:sanctum', 'permission:'.PERMISSION_PRODUITS_CONSULTER]);
    // withTrashed : la fiche d'un produit retiré reste lisible depuis l'historique (filtré dans show()).
    Route::get('produits/{produit}', [ProduitController::class, 'show'])->withTrashed();
    // "Copier les infos / télécharger les images" (fiche produit, app
    // Commercial — voir EcranDetailProduit.tsx) : la photo est déjà publique
    // via /storage/**, mais ce chemin-là n'est jamais passé par le Kernel
    // Laravel (fichier statique servi tel quel) donc jamais par CORS — un
    // fetch() cross-origin échouerait. Cette route API (sous api/*, donc
    // couverte par HandleCors) ne fait que forcer le téléchargement du même
    // fichier, sans rien exposer de plus que ce que la fiche affiche déjà.
    Route::get('produits/{produit}/images/{image}/telecharger', [ProduitController::class, 'telechargerImage']);
    // Référentiel des localités (communes d'Abidjan + villes de CI) — lu par
    // fournisseur/admin (barème produit) et client/commercial (adresse).
    Route::get('localites', [LocaliteController::class, 'index']);

    // Page d'arrivée de l'acheteur (dossier page_commande) — sans compte.
    // Les compteurs de visite et la commande sont limités par IP.
    Route::prefix('public')->group(function () {
        Route::get('liens/{code}', [BoutiquePubliqueController::class, 'lien']);
        Route::get('vitrines/{code}', [BoutiquePubliqueController::class, 'vitrine']);
        Route::get('vitrines/{code}/produits/{produit}', [BoutiquePubliqueController::class, 'produitVitrine']);
        Route::post('liens/{code}/vue', [BoutiquePubliqueController::class, 'vueLien'])->middleware('throttle:30,1');
        Route::post('vitrines/{code}/vue', [BoutiquePubliqueController::class, 'vueVitrine'])->middleware('throttle:30,1');
        Route::post('confirmations', [BoutiquePubliqueController::class, 'initierConfirmation'])->middleware('throttle:10,1');
        Route::get('confirmations/{token}', [BoutiquePubliqueController::class, 'confirmation'])->middleware('throttle:60,1');
    });

    Route::middleware('auth:sanctum')->group(function () {

        // Appels depuis une discussion produit (appel interne WebRTC, opérateur,
        // WhatsApp) — voir AppelController. Limite propre (interrogation rapide).
        Route::middleware('throttle:appels')->withoutMiddleware(ThrottleRequests::class.':api')->group(function () {
            Route::get('produits/{produit}/contacts-appel', [AppelController::class, 'contacts']);
            Route::post('appels', [AppelController::class, 'lancer']);
            Route::get('appels/entrant', [AppelController::class, 'entrant']);
            Route::post('appels/{appel}/accepter', [AppelController::class, 'accepter']);
            Route::post('appels/{appel}/refuser', [AppelController::class, 'refuser']);
            Route::post('appels/{appel}/raccrocher', [AppelController::class, 'raccrocher']);
            Route::get('appels/{appel}/signaux', [AppelController::class, 'signaux']);
            Route::post('appels/{appel}/signaux', [AppelController::class, 'envoyerSignal']);
        });

        // Clé publique VAPID (Web Push) — n'importe quel compte connecté peut
        // la lire, elle n'a rien de secret (c'est la clé PRIVÉE qui l'est).
        Route::get('push/cle-publique', [PushSubscriptionController::class, 'clePublique']);

        Route::prefix('moi')->group(function () {
            Route::get('profil', [MoiController::class, 'profil']);
            Route::patch('profil', [MoiController::class, 'modifierProfil']);
            Route::post('profil/photo', [MoiController::class, 'modifierPhoto']);
            Route::get('portefeuille', [MoiController::class, 'portefeuille']);
            Route::get('adresses', [MoiController::class, 'adresses']);
            Route::post('adresses', [MoiController::class, 'ajouterAdresse']);
            Route::delete('adresses/{adresse}', [MoiController::class, 'supprimerAdresse']);
            Route::get('achats', [MoiController::class, 'achats']);
            Route::get('achats/{ligne}', [MoiController::class, 'achat']);
            Route::get('activites', [MoiController::class, 'activites']);
            Route::get('notifications', [MoiController::class, 'notifications']);
            Route::get('notifications/etat', [MoiController::class, 'etatNotifications']);
            Route::patch('notifications/tout-lu', [MoiController::class, 'marquerToutesNotificationsLues']);
            Route::patch('notifications/{notification}/lue', [MoiController::class, 'marquerNotificationLue']);
            Route::get('privileges-utilises', [MoiController::class, 'privilegesUtilises']);
            Route::get('paiements', [MoiController::class, 'paiements']);
            Route::post('paiements/reverser', [MoiController::class, 'reverserPaiements']);
            Route::get('recapitulatif-jour', [MoiController::class, 'recapitulatifJour']);
            Route::patch('disponibilite', [MoiController::class, 'basculerDisponibilite']);
            Route::patch('vehicule', [MoiController::class, 'modifierVehicule']);

            // Abonnements Web Push — voir App\Services\PushNotificationService.
            Route::post('push-subscriptions', [PushSubscriptionController::class, 'store']);
            Route::delete('push-subscriptions', [PushSubscriptionController::class, 'destroy']);
            Route::post('push/test', [PushSubscriptionController::class, 'tester']);

            Route::get('panier', [PanierController::class, 'index']);
            Route::post('panier/lignes', [PanierController::class, 'ajouter']);
            Route::put('panier/lignes/{ligne}', [PanierController::class, 'modifier']);
            Route::delete('panier/lignes/{ligne}', [PanierController::class, 'supprimer']);
            Route::delete('panier', [PanierController::class, 'vider']);
        });

        // "Boutique" — le Livreur revend des produits publiés par
        // Fournisseur/Coordinateur/Admin (commission par vente, lien
        // affilié partageable). Voir BoutiqueController.
        // Support Ordi'Space (numéro fixé par l'Admin) — lisible par tout compte connecté.
        Route::get('support', [ParametreController::class, 'support']);
        Route::get('contact-commercial', [ParametreController::class, 'contactCommercial']);
        Route::get('contact-fournisseur', [ParametreController::class, 'contactFournisseur']);

        Route::prefix('boutique')->group(function () {
            Route::post('produits/{produit}/lien', [BoutiqueController::class, 'genererLien']);
            Route::get('produits/{produit}/fournisseur', [BoutiqueController::class, 'fournisseurProduit']);
            Route::get('fournisseurs', [BoutiqueController::class, 'fournisseurs']);
            Route::post('commandes', [BoutiqueController::class, 'commander'])->middleware('throttle:20,1');
            Route::get('ventes', [BoutiqueController::class, 'ventes']);
            Route::get('profil', [BoutiqueController::class, 'profil']);
            Route::get('portefeuille', [PortefeuilleController::class, 'resume']);
            Route::get('portefeuille/commissions', [PortefeuilleController::class, 'commissions']);
            Route::get('retraits', [PortefeuilleController::class, 'retraits']);
            Route::post('retraits', [PortefeuilleController::class, 'demander']);
            Route::put('retraits/{retrait}/annuler', [PortefeuilleController::class, 'annuler']);
            Route::get('liens', [BoutiqueController::class, 'liens']);
            Route::get('liens/{lien}', [BoutiqueController::class, 'lien']);
        });

        // Côté client : partenaires de sa ville pour un produit, et commandes
        // passées chez eux (voir CommandePartenaireClientController).
        Route::get('produits/{produit}/partenaires', [CommandePartenaireClientController::class, 'partenairesPourProduit']);
        Route::prefix('commandes-partenaire')->group(function () {
            Route::get('/', [CommandePartenaireClientController::class, 'index']);
            Route::post('/', [CommandePartenaireClientController::class, 'store'])->middleware('throttle:20,1');
            Route::get('{commande}', [CommandePartenaireClientController::class, 'show']);
            Route::post('{commande}/annuler', [CommandePartenaireClientController::class, 'annuler']);
        });

        // Espace Partenaire (app Partenaire) — tout part du partenaire du
        // jeton courant, voir Api\Partenaire\ControleurPartenaire.
        // Espace Recruteur (système QR Commerces repris de Daymond) — voir Recruteur\RecruteurController.
        Route::prefix('recruteur')->middleware('role:'.ROLE_RECRUTEUR)->group(function () {
            Route::get('dashboard', [RecruteurController::class, 'dashboard']);
            Route::get('qr/check/{qrIdentifier}', [RecruteurController::class, 'verifierQr']);
            Route::post('qr/check-affiliate', [RecruteurController::class, 'verifierCommercant']);
            Route::post('qr/associate', [RecruteurController::class, 'associer']);
            Route::get('commerces', [RecruteurController::class, 'commerces']);
            Route::post('commerces', [RecruteurController::class, 'enregistrerCommerce'])->middleware('throttle:30,1');
            Route::get('commerces/{id}', [RecruteurController::class, 'commerce'])->whereNumber('id');
            Route::get('wallet', [RecruteurController::class, 'portefeuille']);
            Route::get('wallet/withdrawals', [RecruteurController::class, 'retraits']);
            Route::post('wallet/withdrawal', [RecruteurController::class, 'demanderRetrait'])->middleware('throttle:10,1');
            Route::put('wallet/withdrawals/{id}/annuler', [RecruteurController::class, 'annulerRetrait'])->whereNumber('id');
        });

        Route::prefix('partenaire')->middleware('role:'.ROLE_PARTENAIRE)->group(function () {
            Route::get('moi', [EspacePartenaireController::class, 'moi']);
            Route::get('accueil', [EspacePartenaireController::class, 'accueil']);
            Route::get('profil', [EspacePartenaireController::class, 'profil']);
            Route::get('statistiques', [EspacePartenaireController::class, 'statistiques']);
            Route::patch('profil', [EspacePartenaireController::class, 'modifierProfil']);
            Route::get('catalogue', [EspacePartenaireController::class, 'catalogue']);
            Route::get('catalogue/{produit}', [EspacePartenaireController::class, 'produit']);
            Route::put('catalogue/{produit}/offre', [EspacePartenaireController::class, 'definirOffre']);
            Route::get('stock', [EspacePartenaireController::class, 'stock']);
            Route::get('stock/mouvements', [EspacePartenaireController::class, 'mouvements']);
            Route::post('stock/{produit}/sortie', [EspacePartenaireController::class, 'ajusterStock']);

            Route::get('approvisionnements', [PartenaireApprovisionnementController::class, 'index']);
            Route::post('approvisionnements', [PartenaireApprovisionnementController::class, 'store'])->middleware('throttle:20,1');
            Route::get('approvisionnements/{approvisionnement}', [PartenaireApprovisionnementController::class, 'show']);
            Route::post('approvisionnements/{approvisionnement}/paiement', [PartenaireApprovisionnementController::class, 'declarerPaiement']);
            Route::post('approvisionnements/{approvisionnement}/confirmer', [PartenaireApprovisionnementController::class, 'confirmerPaiement']);
            Route::get('approvisionnements/{approvisionnement}/preuve', [PartenaireApprovisionnementController::class, 'preuve']);
            Route::post('approvisionnements/{approvisionnement}/annuler', [PartenaireApprovisionnementController::class, 'annuler']);
            Route::post('approvisionnements/{approvisionnement}/reception', [PartenaireApprovisionnementController::class, 'confirmerReception']);

            // Suivi des commandes — même processus que le circuit Ordi'Space.
            Route::get('produits-actifs', [PartenaireConversationController::class, 'produitsActifs']);
            Route::get('produits/{produit}/conversation', [PartenaireConversationController::class, 'conversation']);
            Route::post('produits/{produit}/messages', [PartenaireConversationController::class, 'envoyerMessage']);
            Route::get('commandes', [PartenaireCommandeController::class, 'index']);
            Route::post('commandes', [PartenaireCommandeController::class, 'store'])->middleware('throttle:20,1');
            Route::get('commandes/{commande}', [PartenaireCommandeController::class, 'show']);
            Route::get('commandes/{commande}/suivi', [PartenaireCommandeController::class, 'suivi']);
            Route::get('commandes/{commande}/messages', [PartenaireCommandeController::class, 'messages']);
            Route::post('commandes/{commande}/messages', [PartenaireCommandeController::class, 'envoyerMessage']);
            Route::post('commandes/{commande}/statut', [PartenaireCommandeController::class, 'changerStatut']);

            Route::get('sav', [PartenaireSavController::class, 'index']);
            Route::get('sav/{demandeSav}', [PartenaireSavController::class, 'show']);
            Route::patch('sav/{demandeSav}/statut', [PartenaireSavController::class, 'changerStatut']);
            Route::post('sav/{demandeSav}/transferer', [PartenaireSavController::class, 'transferer']);
        });

        // Espace Fournisseur en libre-service (app Fournisseur) — mêmes vues
        // que le Centre des opérations du Coordinateur (fournisseurs/{id}/...
        // plus bas), rejouées sur le fournisseur du jeton courant. Voir
        // FournisseurController::monFournisseur().
        Route::prefix('fournisseur')->middleware('role:'.ROLE_FOURNISSEUR)->group(function () {
            Route::get('moi', [FournisseurController::class, 'moiDetail']);
            Route::get('moi/produits', [FournisseurController::class, 'moiProduits']);
            Route::get('moi/commandes', [FournisseurController::class, 'moiCommandes']);
            Route::get('lieux-depot', [FournisseurController::class, 'lieuxDepot']);
            Route::get('moi/portefeuille', [FournisseurController::class, 'moiPortefeuille']);
            Route::get('moi/statistiques', [FournisseurController::class, 'moiStatistiques']);
            // Onglet "Paiement" (bottombar) — vue globale, voir FournisseurController::moiPaiements().
            Route::get('moi/paiements', [FournisseurController::class, 'moiPaiements']);
            Route::patch('moi/profil', [FournisseurController::class, 'modifierMonProfil']);
            // Onglet "Livreurs" (bottombar) — voir LivreurController::listePourFournisseur().
            Route::get('moi/livreurs', [LivreurController::class, 'listePourFournisseur']);
            Route::get('moi/livreurs/{livreur}', [LivreurController::class, 'detailPourFournisseur']);
            Route::get('moi/livraisons-disponibles', [LivreurController::class, 'livraisonsDisponiblesPourFournisseur']);
        });

        // Catalogue (Opérations) — écriture réservée fournisseur/coordinateur/
        // admin selon permission ; espace:operations ne s'applique qu'aux
        // acteurs de type administrateur (no-op pour les autres rôles).
        Route::middleware('espace:operations')->group(function () {
            Route::post('categories', [CategorieController::class, 'store']);
            Route::put('categories/{categorie}', [CategorieController::class, 'update']);

            // Catalogue PRODUIT : ordinateurs (fournisseur → coordinateur) ET
            // accessoires/logiciels (Admin, publiés directement) — même endpoint.
            // Lecture (index/show) publique, voir plus haut.
            Route::post('produits', [ProduitController::class, 'store'])->middleware('permission:'.PERMISSION_PRODUITS_CREER);
            Route::put('produits/{produit}', [ProduitController::class, 'update'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER);
            Route::delete('produits/{produit}', [ProduitController::class, 'destroy'])->middleware('permission:'.PERMISSION_PRODUITS_SUPPRIMER);
            Route::post('produits/{produit}/valider', [ProduitController::class, 'valider'])->middleware('permission:'.PERMISSION_PRODUITS_VALIDER);
            Route::post('produits/{produit}/publier', [ProduitController::class, 'publier'])->middleware('permission:'.PERMISSION_PRODUITS_VALIDER);
            // Barème des commissions des commerciaux, pour la marge estimée à la publication.
            Route::get('commissions-commerciaux/defaut', [ProduitController::class, 'commissionsParDefaut'])->middleware('permission:'.PERMISSION_PRODUITS_VALIDER);
            Route::patch('produits/{produit}/prix', [ProduitController::class, 'modifierPrix'])->middleware('permission:'.PERMISSION_PRODUITS_VALIDER);
            // "Paramètres boutique" d'un produit déjà publié (prix de vente, commissions, prix barré, réduction, état) — voir ProduitController::modifierBoutique().
            Route::patch('produits/{produit}/boutique', [ProduitController::class, 'modifierBoutique'])->middleware('permission:'.PERMISSION_PRODUITS_VALIDER);
            Route::patch('produits/{produit}/fiche', [ProduitController::class, 'modifierFiche'])->middleware('permission:'.PERMISSION_PRODUITS_VALIDER);
            Route::post('produits/{produit}/images', [ProduitController::class, 'ajouterImages'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER.'|'.PERMISSION_PRODUITS_VALIDER);
            Route::delete('produits/{produit}/images/{image}', [ProduitController::class, 'supprimerImage'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER.'|'.PERMISSION_PRODUITS_VALIDER);
            Route::patch('produits/{produit}/booster', [ProduitController::class, 'basculerBoost'])->middleware('permission:'.PERMISSION_PRODUITS_BOOSTER);
            Route::patch('produits/{produit}/stock', [ProduitController::class, 'modifierStock'])->middleware('permission:'.PERMISSION_PRODUITS_GERER_STOCK);
            Route::get('produits/{produit}/frais-livraison', [ProduitController::class, 'previsualiserFraisLivraison'])->middleware('permission:'.PERMISSION_COMMANDES_CREER);
            // "Centre de paiement des commissions" (app Fournisseur, icône
            // "Paiement" de la discussion produit) — réservé au fournisseur
            // propriétaire, voir ProduitController::centrePaiement().
            Route::get('produits/{produit}/centre-paiement', [ProduitController::class, 'centrePaiement'])->middleware('permission:'.PERMISSION_PRODUITS_CONSULTER);
            Route::get('produits/{produit}/centre-paiement/jour', [ProduitController::class, 'detailTransactionsJour'])->middleware('permission:'.PERMISSION_PRODUITS_CONSULTER);
            Route::post('produits/{produit}/achats-externes', [ProduitController::class, 'declarerAchatExterne'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER);
            Route::post('produits/{produit}/achats-externes/{achat}/demander-modification', [ProduitController::class, 'demanderModificationAchatExterne'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER);

            // Discussion produit façon WhatsApp — Espace Coordinateur (Phase 2).
            Route::middleware('permission:'.PERMISSION_MESSAGES_PRODUIT_GERER)->group(function () {
                Route::get('produits/{produit}/messages', [MessageController::class, 'indexProduit'])->withTrashed();
                Route::post('produits/{produit}/messages', [MessageController::class, 'storeProduit']);
                Route::get('produits/{produit}/conversation', [MessageController::class, 'conversationProduit'])->withTrashed();
                Route::post('produits/{produit}/negociation-prix', [MessageController::class, 'demarrerNegociationPrix']);
                Route::get('produits/{produit}/negociation-prix', [MessageController::class, 'negociationPrix']);
                Route::post('produits/{produit}/negociation-prix/messages', [MessageController::class, 'repondreNegociationPrix']);
                // "Épingler"/"retirer" une carte du fil "activité récente" de l'accueil (app Fournisseur) — voir MessageController::produitsActifs().
                Route::post('produits/{produit}/epingler-accueil', [MessageController::class, 'epinglerProduitActif']);
                Route::delete('produits/{produit}/epingler-accueil', [MessageController::class, 'desepinglerProduitActif']);
                Route::post('produits/{produit}/retirer-accueil', [MessageController::class, 'retirerProduitActif']);
            });
        });

        // Fournisseurs — Espace Coordinateur (Centre des opérations).
        Route::prefix('fournisseurs')->middleware('espace:fournisseurs')->group(function () {
            Route::middleware('permission:'.PERMISSION_FOURNISSEURS_CONSULTER)->group(function () {
                Route::get('/', [FournisseurController::class, 'index']);
                Route::get('{fournisseur}', [FournisseurController::class, 'show']);
                Route::get('{fournisseur}/produits', [FournisseurController::class, 'produits']);
                Route::get('{fournisseur}/commandes', [FournisseurController::class, 'commandes']);
                Route::get('{fournisseur}/portefeuille', [FournisseurController::class, 'portefeuille']);
                Route::get('{fournisseur}/statistiques', [FournisseurController::class, 'statistiques']);
                // Même vue fusionnée (achats externes + crédits) que l'onglet
                // "Paiement" du fournisseur, voir FournisseurController::paiements().
                Route::get('{fournisseur}/paiements', [FournisseurController::class, 'paiements']);
            });
            Route::post('{fournisseur}/portefeuille/paiement', [FournisseurController::class, 'enregistrerPaiement'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_PORTEFEUILLE_GERER);
            Route::post('{fournisseur}/portefeuille/payer-tout', [FournisseurController::class, 'payerTout'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_PORTEFEUILLE_GERER);
            // Bouton « Payer » (fiche, comptabilité, stock) — voir PaiementFournisseur.
            Route::get('{fournisseur}/a-payer', [FournisseurController::class, 'aPayer'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_PORTEFEUILLE_GERER);
            Route::post('{fournisseur}/payer', [FournisseurController::class, 'payer'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_PORTEFEUILLE_GERER);
            Route::patch('{fournisseur}/commission', [FournisseurController::class, 'modifierCommission'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_COMMISSION_GERER);
            // Fiche entreprise (dont nom_entreprise) — réservée Admin, comme la
            // commission ci-dessus : CRUD complet côté admin, comme pour un client.
            Route::patch('{fournisseur}/profil', [FournisseurController::class, 'modifierProfilAdmin'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_COMMISSION_GERER);
            // Suppression définitive (Admin) — voir SuppressionFournisseur.
            Route::get('{fournisseur}/suppression', [FournisseurController::class, 'apercuSuppression'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_COMMISSION_GERER);
            Route::delete('{fournisseur}', [FournisseurController::class, 'supprimer'])
                ->middleware('permission:'.PERMISSION_FOURNISSEURS_COMMISSION_GERER);
        });

        // Enregistrement d'une vente pour un client sans compte préalable
        // (canal Commercial/Agent IA) — donne un client_id utilisable
        // immédiatement par POST /commandes ci-dessous. Voir ClientRapideController.
        Route::post('clients/creation-rapide', [ClientRapideController::class, 'store'])
            ->middleware('permission:'.PERMISSION_CLIENTS_CREATION_RAPIDE);
        // Paste-parse (Ajout d'une commande depuis une discussion produit) —
        // extrait nom+téléphone d'un texte collé, voir ExtractionClientService.
        Route::post('clients/extraction', [ClientRapideController::class, 'extraire'])
            ->middleware('permission:'.PERMISSION_CLIENTS_CREATION_RAPIDE);
        // Adresse créée pour le client au nom duquel le Commercial/Coordinateur
        // saisit une commande — distinct du self-service MoiController::ajouterAdresse().
        Route::post('clients/{client}/adresses', [ClientRapideController::class, 'creerAdresse'])
            ->middleware('permission:'.PERMISSION_CLIENTS_CREATION_RAPIDE);

        Route::get('commandes', [CommandeController::class, 'index'])->middleware('permission:'.PERMISSION_COMMANDES_CONSULTER);
        Route::post('commandes', [CommandeController::class, 'store'])->middleware('permission:'.PERMISSION_COMMANDES_CREER);
        // Détail/suivi : accessible aussi au Fournisseur (permission.commande
        // gérer, déjà accordée pour la discussion) — Commande::estAccessiblePar()
        // fait ensuite le tri fin (seulement ses propres commandes).
        Route::get('commandes/{commande}', [CommandeController::class, 'show'])->middleware('permission:'.PERMISSION_COMMANDES_CONSULTER.'|'.PERMISSION_MESSAGES_COMMANDE_GERER);
        Route::post('commandes/{commande}/valider', [CommandeController::class, 'valider'])->middleware('permission:'.PERMISSION_COMMANDES_VALIDER);
        Route::post('commandes/{commande}/traiter-probleme', [CommandeController::class, 'traiterProbleme'])->middleware('permission:'.PERMISSION_COMMANDES_TRAITER);
        Route::post('commandes/{commande}/preparee', [CommandeController::class, 'marquerPreparee'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER);
        // Écran "Recherche d'un livreur" (app Fournisseur) — annuler la mise
        // en recherche, ou relever le frais de livraison pour inciter les
        // livreurs disponibles à accepter plus vite.
        Route::post('commandes/{commande}/annuler-recherche', [CommandeController::class, 'annulerRecherche'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER);
        Route::post('commandes/{commande}/frais-livraison/augmenter', [CommandeController::class, 'augmenterFraisLivraison'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER);
        // "Assigner une nouvelle mission" (feuille détail livreur, app
        // Fournisseur) — choix manuel d'un livreur, mais borné au vivier de
        // SES propres commandes, voir CommandeController::assignerLivreurParFournisseur().
        Route::post('commandes/{commande}/assigner-livreur-fournisseur', [CommandeController::class, 'assignerLivreurParFournisseur'])->middleware('permission:'.PERMISSION_PRODUITS_MODIFIER);
        Route::get('commandes/{commande}/suivi', [CommandeController::class, 'suivi'])->middleware('permission:'.PERMISSION_COMMANDES_CONSULTER.'|'.PERMISSION_MESSAGES_COMMANDE_GERER);
        Route::post('commandes/{commande}/assigner-livreur', [CommandeController::class, 'assignerLivreur'])->middleware('permission:'.PERMISSION_LIVRAISONS_ASSIGNER);
        Route::post('commandes/{commande}/statut', [CommandeController::class, 'changerStatut'])->middleware('permission:'.PERMISSION_COMMANDES_CHANGER_STATUT);
        Route::get('livreurs', [LivreurController::class, 'index'])->middleware('permission:'.PERMISSION_LIVRAISONS_ASSIGNER);
        Route::middleware('permission:'.PERMISSION_MESSAGES_COMMANDE_GERER)->group(function () {
            Route::get('commandes/{commande}/messages', [MessageController::class, 'indexCommande']);
            Route::post('commandes/{commande}/messages', [MessageController::class, 'storeCommande']);
        });
        // Pas de middleware permission ici : livreur (physique) et client
        // (commande 100% numérique) sont tous deux autorisés à encaisser,
        // le contrôleur distingue les deux cas lui-même.
        Route::post('commandes/{commande}/paiement', [PaiementController::class, 'encaisser']);
        Route::post('commandes/{commande}/paiement/wave', [PaiementController::class, 'initierPaiementWave']);
        Route::get('commandes/{commande}/paiement', [PaiementController::class, 'show'])->middleware('permission:'.PERMISSION_COMMANDES_CONSULTER);
        Route::post('paiements/{paiement}/deposer', [PaiementController::class, 'deposer']);
        Route::post('paiements/{paiement}/confirmer-manuellement', [PaiementController::class, 'confirmerManuellement']);

        Route::post('lignes-commande/{ligneCommande}/retour', [RetourController::class, 'store']);
        Route::get('retours', [RetourController::class, 'index']);
        Route::post('retours/{retour}/traiter', [RetourController::class, 'traiter'])->middleware('permission:'.PERMISSION_RETOURS_TRAITER);

        Route::middleware('permission:'.PERMISSION_LIVRAISONS_GERER)->group(function () {
            Route::get('livraisons', [LivraisonController::class, 'index']);
            Route::post('livraisons/{livraison}/affecter', [LivraisonController::class, 'affecter']);
            Route::post('livraisons/{livraison}/accepter', [LivraisonController::class, 'accepter']);
            Route::post('livraisons/{livraison}/recuperer', [LivraisonController::class, 'recuperer']);
            Route::post('livraisons/{livraison}/demarrer-livraison', [LivraisonController::class, 'demarrerLivraison']);
            Route::post('livraisons/{livraison}/arriver', [LivraisonController::class, 'arriver']);
            Route::post('livraisons/{livraison}/livrer', [LivraisonController::class, 'livrer']);
            Route::post('livraisons/{livraison}/annuler', [LivraisonController::class, 'annuler']);
            Route::post('livraisons/{livraison}/retourner', [LivraisonController::class, 'retourner']);
        });
        Route::get('livraisons/{livraison}', [LivraisonController::class, 'show']);

        // Garantie de base (gratuite, incluse à l'achat) — consultation seule,
        // génération automatique à la livraison (cf. Garantie::genererPourCommande).
        Route::get('garanties', [GarantieController::class, 'index']);

        // GarantiX : abonnement annuel payant de maintenance étendue.
        Route::prefix('garantix')->group(function () {
            Route::get('formules', [FormuleController::class, 'index']);
            Route::get('exclusions', [ExclusionController::class, 'index']);
            Route::get('abonnements', [AbonnementController::class, 'index']);
            Route::post('abonnements', [AbonnementController::class, 'store'])->middleware('permission:'.PERMISSION_GARANTIX_SOUSCRIRE);

            Route::middleware('permission:'.PERMISSION_GARANTIX_GERER)->group(function () {
                Route::post('formules', [FormuleController::class, 'store']);
                Route::put('formules/{formule}', [FormuleController::class, 'update']);
                Route::delete('formules/{formule}', [FormuleController::class, 'destroy']);
                Route::post('formules/{formule}/prestations', [FormuleController::class, 'ajouterPrestation']);
                Route::delete('prestations/{prestation}', [FormuleController::class, 'supprimerPrestation']);
                Route::post('exclusions', [ExclusionController::class, 'store']);
                Route::delete('exclusions/{exclusion}', [ExclusionController::class, 'destroy']);
                Route::patch('abonnements/{abonnement}/confirmer-paiement', [AbonnementController::class, 'confirmerPaiement']);
                Route::patch('abonnements/{abonnement}/rejeter-paiement', [AbonnementController::class, 'rejeterPaiement']);
            });
        });

        // Privilège Space : catalogue de promotions/codes, visible par tous.
        Route::get('privileges', [PrivilegeController::class, 'index']);
        Route::middleware('permission:'.PERMISSION_PRIVILEGES_GERER)->group(function () {
            Route::post('privileges', [PrivilegeController::class, 'store']);
            Route::put('privileges/{privilege}', [PrivilegeController::class, 'update']);
            Route::delete('privileges/{privilege}', [PrivilegeController::class, 'destroy']);
        });

        // Tutoriels & astuces : lecture publique (contenu publié), gestion Admin.
        Route::get('tutoriels', [TutorielController::class, 'index']);
        Route::get('tutoriels/{tutoriel}', [TutorielController::class, 'show']);
        Route::post('tutoriels/{tutoriel}/vu', [TutorielController::class, 'marquerVu']);
        Route::middleware('permission:'.PERMISSION_TUTORIELS_GERER)->group(function () {
            Route::post('tutoriels', [TutorielController::class, 'store']);
            // Vidéo de formation envoyée par morceaux : limite propre (une vidéo
            // de 500 Mo = 100 appels), hors de la limite globale « api ».
            Route::post('tutoriels/videos', [TutorielController::class, 'televerserVideo'])
                ->withoutMiddleware(ThrottleRequests::class.':api')
                ->middleware('throttle:televersements');
            Route::put('tutoriels/{tutoriel}', [TutorielController::class, 'update']);
            Route::delete('tutoriels/{tutoriel}', [TutorielController::class, 'destroy']);
        });

        // "Réponse rapide" (app Commercial) : lecture par tout rôle connecté
        // (voir EcranReponseRapide.tsx), contenu entièrement géré par l'Admin.
        Route::get('reponses-rapides', [ReponseRapideController::class, 'index']);
        Route::post('reponses-rapides/{reponseRapide}/copie', [ReponseRapideController::class, 'marquerCopiee']);
        Route::middleware('permission:'.PERMISSION_REPONSES_RAPIDES_GERER)->group(function () {
            Route::get('reponses-rapides/{reponseRapide}', [ReponseRapideController::class, 'show']);
            Route::post('reponses-rapides', [ReponseRapideController::class, 'store']);
            Route::put('reponses-rapides/{reponseRapide}', [ReponseRapideController::class, 'update']);
            Route::delete('reponses-rapides/{reponseRapide}', [ReponseRapideController::class, 'destroy']);
        });

        Route::prefix('sav')->middleware('espace:maintenance')->group(function () {
            Route::get('demandes', [DemandeSavController::class, 'index']);
            Route::post('demandes', [DemandeSavController::class, 'store'])->middleware('permission:'.PERMISSION_SAV_CREER);
            Route::get('demandes/{demandeSav}', [DemandeSavController::class, 'show']);
            Route::middleware('permission:'.PERMISSION_SAV_TRAITER)->group(function () {
                // Liste avec téléphones : jamais exposée aux clients.
                Route::get('techniciens', [RendezVousController::class, 'techniciens']);
                Route::patch('demandes/{demandeSav}/statut', [DemandeSavController::class, 'changerStatut']);
                Route::post('demandes/{demandeSav}/decision', [DemandeSavController::class, 'decider']);
                Route::get('rendez-vous', [RendezVousController::class, 'index']);
                Route::get('rendez-vous/{rendezVous}', [RendezVousController::class, 'show']);
                Route::post('demandes/{demandeSav}/rendez-vous', [RendezVousController::class, 'store']);
                Route::patch('rendez-vous/{rendezVous}', [RendezVousController::class, 'update']);
                Route::post('rendez-vous/{rendezVous}/intervention', [InterventionController::class, 'store']);
            });
        });

        // Réclamations : litige général (commande, livraison, facturation…),
        // distinct des déclarations de panne SAV ci-dessus.
        Route::prefix('reclamations')->group(function () {
            Route::get('/', [ReclamationController::class, 'index']);
            Route::post('/', [ReclamationController::class, 'store']);
            Route::get('{reclamation}', [ReclamationController::class, 'show']);
            Route::patch('{reclamation}', [ReclamationController::class, 'modifier']);
            Route::patch('{reclamation}/annuler', [ReclamationController::class, 'annuler']);
            Route::patch('{reclamation}/repondre', [ReclamationController::class, 'repondre'])
                ->middleware('permission:'.PERMISSION_RECLAMATIONS_GERER);
            Route::post('{reclamation}/preuves', [ReclamationController::class, 'ajouterPreuve']);
            Route::delete('{reclamation}/preuves/{preuve}', [ReclamationController::class, 'supprimerPreuve']);
        });

        // Espace Coordinateur — préfixe étendu par les phases suivantes
        // (chat produit/commande, ledger fournisseur, rapport quotidien).
        // L'Administrateur (superviseur global) doit pouvoir accéder à ce
        // groupe comme un coordinateur — il a déjà toutes les permissions
        // (RolesAndPermissionsSeeder), seul le rôle Spatie manquait ici.
        Route::prefix('coordinateur')->middleware('role:'.ROLE_COORDINATEUR.'|'.ROLE_ADMINISTRATEUR)->group(function () {
            // Suivi des commandes partenaires : seul le coordinateur (et l'admin)
            // voit les conversations d'un partenaire — jamais le fournisseur. Un
            // admin restreint doit en plus avoir l'espace "partenaires".
            Route::middleware('espace:partenaires')->group(function () {
                Route::get('partenaires', [PartenaireConversationController::class, 'partenaires']);
                Route::get('partenaires/{partenaire}/produits-actifs', [PartenaireConversationController::class, 'produitsActifs']);
                Route::get('partenaires/{partenaire}/produits/{produit}/conversation', [PartenaireConversationController::class, 'conversationPourCoordinateur']);
                Route::post('partenaires/{partenaire}/produits/{produit}/messages', [PartenaireConversationController::class, 'envoyerMessagePourCoordinateur']);
                Route::get('partenaires/{partenaire}/commandes', [PartenaireCommandeController::class, 'index']);
                Route::get('commandes-partenaire/{commande}', [PartenaireCommandeController::class, 'show']);
                Route::get('commandes-partenaire/{commande}/suivi', [PartenaireCommandeController::class, 'suivi']);
                Route::get('commandes-partenaire/{commande}/messages', [PartenaireCommandeController::class, 'messages']);
                Route::post('commandes-partenaire/{commande}/messages', [PartenaireCommandeController::class, 'envoyerMessage']);
            });

            Route::get('espace/statistiques', [CoordinateurEspaceController::class, 'statistiques'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            Route::middleware(['permission:'.PERMISSION_FOURNISSEURS_CONSULTER, 'espace:finance'])->group(function () {
                Route::get('portefeuille', [CoordinateurPortefeuilleController::class, 'index']);
                Route::get('portefeuille/transactions/{transaction}', [CoordinateurPortefeuilleController::class, 'show']);
                Route::get('portefeuille/transactions/{transaction}/recu', [CoordinateurPortefeuilleController::class, 'recu']);
            });
            Route::middleware('espace:livreurs')->group(function () {
                Route::get('livreurs', [LivreurController::class, 'liste'])
                    ->middleware('permission:'.PERMISSION_LIVRAISONS_ASSIGNER);
                Route::get('livraisons-disponibles', [LivreurController::class, 'livraisonsDisponibles'])
                    ->middleware('permission:'.PERMISSION_LIVRAISONS_ASSIGNER);
                Route::get('livreurs/{livreur}/missions', [LivreurController::class, 'missions'])
                    ->middleware('permission:'.PERMISSION_LIVRAISONS_ASSIGNER);
                Route::get('livreurs/{livreur}', [LivreurController::class, 'show'])
                    ->middleware('permission:'.PERMISSION_LIVRAISONS_ASSIGNER);
                // Fiche "métier" (véhicule/zone) — réservée Admin, jamais Coordinateur
                // (voir LivreurController::modifierProfil()) : CRUD complet côté
                // admin, comme pour un client.
                Route::patch('livreurs/{livreur}/profil', [LivreurController::class, 'modifierProfil'])
                    ->middleware('role:'.ROLE_ADMINISTRATEUR);
            });
            Route::middleware('espace:commerciaux')->group(function () {
                Route::get('commerciaux', [CommercialController::class, 'liste'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_CONSULTER);
                Route::get('commerciaux/{commercial}', [CommercialController::class, 'show'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_CONSULTER);
                Route::get('commerciaux/{commercial}/commandes', [CommercialController::class, 'commandes'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_CONSULTER);
                Route::patch('commerciaux/{commercial}/statut', [CommercialController::class, 'changerStatut'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_GERER);
                // Produits assignés : aucun = tout le catalogue ; au moins un =
                // le commercial ne voit et ne vend plus que ceux-là.
                Route::get('commerciaux/{commercial}/produits', [CommercialController::class, 'produits'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_CONSULTER);
                Route::post('commerciaux/{commercial}/produits', [CommercialController::class, 'assignerProduits'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_GERER);
                Route::delete('commerciaux/{commercial}/produits/{produit}', [CommercialController::class, 'desassignerProduit'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_GERER);
                // CRUD de l'équipe commerciale par le coordinateur (écran Agent).
                Route::post('commerciaux', [CommercialController::class, 'creer'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_GERER);
                Route::patch('commerciaux/{commercial}', [CommercialController::class, 'modifier'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_GERER);
                Route::delete('commerciaux/{commercial}', [CommercialController::class, 'supprimer'])
                    ->middleware('permission:'.PERMISSION_COMMERCIAUX_GERER);
                // Fiche "métier" (entreprise/localisation) — réservée Admin,
                // jamais Coordinateur (voir CommercialController::modifierProfilAdmin()) :
                // CRUD complet côté admin, comme pour un livreur.
                Route::patch('commerciaux/{commercial}/profil', [CommercialController::class, 'modifierProfilAdmin'])
                    ->middleware('role:'.ROLE_ADMINISTRATEUR);
            });
        });

        // Espace Commercial (humain) — app dédiée. Création de client/commande,
        // consultation, messagerie : déjà couverts par les routes génériques
        // ci-dessus (permission:*, pas de role: dédié) grâce aux permissions
        // du Commercial (RolesAndPermissionsSeeder). Seul l'accueil (stats "mon
        // activité") manquait une route : PERMISSION_STATISTIQUES_PERIMETRE
        // était déjà accordée au rôle sans qu'aucune route ne l'utilise.
        Route::prefix('commercial')->middleware('role:'.ROLE_COMMERCIAL)->group(function () {
            Route::get('espace/statistiques', [CommercialEspaceController::class, 'statistiques'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            // "Statistiques" (Compte > Statistique) : tableau de bord détaillé.
            Route::get('espace/statistiques-detail', [CommercialEspaceController::class, 'statistiquesDetail'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            // "Commandes" (accueil) : produits vendus par CE commercial, groupés avec un compteur par statut.
            Route::get('espace/produits-actifs', [CommercialEspaceController::class, 'produitsActifs'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            // "Mes paiements" (onglet Paiement) : solde + historique des transactions.
            Route::get('espace/portefeuille', [CommercialEspaceController::class, 'portefeuille'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            // "Demander un retrait" — réutilise DemandeRetrait (déjà générique,
            // voir Admin\RetraitController), permission dédiée (le commercial
            // crée sa propre commande via PERMISSION_COMMANDES_CREER, mais
            // demander un retrait est une action différente côté argent).
            Route::post('espace/retraits', [CommercialEspaceController::class, 'demanderRetrait'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            Route::get('espace/retraits', [CommercialEspaceController::class, 'mesRetraits'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            Route::post('espace/retraits/{retrait}/annuler', [CommercialEspaceController::class, 'annulerRetrait'])
                ->middleware('permission:'.PERMISSION_STATISTIQUES_PERIMETRE);
            // Correction (nom, numéro, lieu, date de livraison) tant qu'aucun livreur
            // n'a la commande, suppression tant que son statut n'a jamais changé —
            // seulement ses propres commandes (voir Commercial\CommandeController).
            Route::patch('commandes/{commande}', [CommercialCommandeController::class, 'modifier'])
                ->middleware('permission:'.PERMISSION_COMMANDES_CREER);
            Route::delete('commandes/{commande}', [CommercialCommandeController::class, 'supprimer'])
                ->middleware('permission:'.PERMISSION_COMMANDES_CREER);
        });

        // Assistance : FAQ + audio (contenu publié par l'Administrateur).
        Route::prefix('assistance')->group(function () {
            Route::get('questions', [QuestionFrequenteController::class, 'index']);
            Route::get('questions/{questionFrequente}', [QuestionFrequenteController::class, 'show']);
            Route::middleware('permission:'.PERMISSION_ASSISTANCE_GERER)->group(function () {
                Route::post('questions', [QuestionFrequenteController::class, 'store']);
                Route::put('questions/{questionFrequente}', [QuestionFrequenteController::class, 'update']);
                Route::delete('questions/{questionFrequente}', [QuestionFrequenteController::class, 'destroy']);
            });
        });

        // Agent IA "Ellah" (page Aide rapide) — limité à 20 messages/minute
        // par client pour contenir le coût et éviter les abus.
        Route::prefix('assistant')->middleware('throttle:20,1')->group(function () {
            Route::get('messages', [AssistantIaController::class, 'index']);
            Route::post('messages', [AssistantIaController::class, 'store']);
        });

        Route::prefix('admin')->middleware('role:'.ROLE_ADMINISTRATEUR)->group(function () {
            // CRUD des comptes admin eux-mêmes — réservé au super-admin (vérifié
            // dans le contrôleur, pas par un espace : gérer les admins n'est
            // pas un "espace" qu'on accorde à un admin restreint).
            Route::get('administrateurs', [AdministrateurController::class, 'index']);
            Route::get('administrateurs/{utilisateur}', [AdministrateurController::class, 'show']);
            Route::post('administrateurs', [AdministrateurController::class, 'store']);
            Route::patch('administrateurs/{utilisateur}', [AdministrateurController::class, 'update']);

            // Toujours accessibles (pas d'espace dédié) : provisionnement des
            // AUTRES rôles (coordinateur/fournisseur/livreur/client) — déjà
            // réparti par espace ailleurs (ex. la fiche fournisseur elle-même
            // vit sous l'espace "fournisseurs", mais créer le compte est un
            // geste transverse) — et le dashboard général, toujours visible.
            Route::get('utilisateurs', [UtilisateurController::class, 'index']);
            Route::get('utilisateurs/{utilisateur}', [UtilisateurController::class, 'show']);
            Route::post('utilisateurs', [UtilisateurController::class, 'provisionner']);
            Route::patch('utilisateurs/{utilisateur}', [UtilisateurController::class, 'modifier']);
            Route::patch('utilisateurs/{utilisateur}/statut', [UtilisateurController::class, 'changerStatut']);
            Route::post('utilisateurs/{utilisateur}/deconnecter', [UtilisateurController::class, 'deconnecter']);
            Route::get('statistiques', [StatistiqueController::class, 'globales']);
            Route::get('statistiques/tableau-de-bord', [StatistiqueController::class, 'tableauDeBordGeneral']);
            Route::get('statistiques/panorama', [StatistiqueController::class, 'panorama']);
            // Recherche globale (barre du haut) — les groupes sont filtrés par espace dans le contrôleur.
            Route::get('recherche', [AdminRechercheController::class, 'globale'])->middleware('throttle:60,1');
            // Journal d'audit — super-admin uniquement (vérifié dans le contrôleur).
            Route::get('journal-audit', [AdminJournalAuditController::class, 'index']);
            Route::get('rapports', [AdminRapportController::class, 'index'])->middleware('espace:reports');

            // Module Stock (cahier des charges du 21/12/2026) — rôles du stock vérifiés dans les contrôleurs (StockDroits).
            Route::prefix('stock')->middleware('espace:stock')->group(function () {
                Route::get('moi', [Stock\StockReferentielController::class, 'moi']);
                // Gestionnaire de stock (fiche technique du 24/12/2026) : Accueil, Notre stock, fiche produit à 4 onglets.
                Route::get('gestion/accueil', [Stock\StockGestionController::class, 'accueil']);
                Route::get('gestion/produits', [Stock\StockGestionController::class, 'produits']);
                Route::get('gestion/produits/{produit}', [Stock\StockGestionController::class, 'fiche']);
                Route::post('gestion/produits/{produit}/numeros', [Stock\StockGestionController::class, 'ajouterNumeros']);
                Route::post('gestion/produits/{produit}/defectueux', [Stock\StockGestionController::class, 'defectueux']);
                Route::post('gestion/produits/{produit}/remettre', [Stock\StockGestionController::class, 'remettre']);
                Route::post('gestion/produits/{produit}/perte', [Stock\StockGestionController::class, 'perte']);
                Route::put('gestion/unites/{unite}/numero', [Stock\StockGestionController::class, 'modifierNumero']);
                Route::post('gestion/echange', [Stock\StockGestionController::class, 'echange']);
                Route::get('options', [Stock\StockReferentielController::class, 'options']);
                Route::get('catalogue-vente', [Stock\StockReferentielController::class, 'catalogueVente']);
                Route::get('fichier', [Stock\StockReferentielController::class, 'fichier']);
                Route::get('parametres', [Stock\StockReferentielController::class, 'parametres']);
                Route::post('parametres/lieux', [Stock\StockReferentielController::class, 'enregistrerLieu']);
                Route::put('parametres/lieux/{lieu}', [Stock\StockReferentielController::class, 'enregistrerLieu']);
                Route::put('parametres/reglages', [Stock\StockReferentielController::class, 'enregistrerReglages']);
                Route::put('parametres/acces/{user}', [Stock\StockReferentielController::class, 'enregistrerAcces']);
                Route::get('reprise', [Stock\StockReferentielController::class, 'reprise']);
                Route::post('reprise', [Stock\StockReferentielController::class, 'appliquerReprise']);
                Route::get('tableau-de-bord', [Stock\StockAnalyseController::class, 'tableauDeBord']);
                Route::get('statistiques', [Stock\StockAnalyseController::class, 'statistiques']);
                Route::get('journal', [Stock\StockAnalyseController::class, 'journal']);
                Route::get('colis', [Stock\StockAnalyseController::class, 'colis']);
                Route::get('colis/{colis}', [Stock\StockAnalyseController::class, 'ficheColis']);
                Route::get('produits', [Stock\StockProduitController::class, 'index']);
                Route::post('produits', [Stock\StockProduitController::class, 'store']);
                Route::get('produits/{produit}', [Stock\StockProduitController::class, 'show']);
                Route::put('produits/{produit}', [Stock\StockProduitController::class, 'update']);
                Route::post('produits/{produit}/distribuer', [Stock\StockProduitController::class, 'distribuer']);
                Route::get('unites/recherche', [Stock\StockProduitController::class, 'rechercherCode']);
                Route::get('unites/disponibles', [Stock\StockProduitController::class, 'unitesDisponibles']);
                Route::get('unites/{unite}', [Stock\StockProduitController::class, 'unite']);
                Route::get('entrees', [Stock\StockEntreeController::class, 'index']);
                Route::post('entrees', [Stock\StockEntreeController::class, 'store']);
                Route::get('entrees/{entree}', [Stock\StockEntreeController::class, 'show']);
                Route::put('entrees/{entree}', [Stock\StockEntreeController::class, 'update']);
                Route::post('entrees/{entree}/valider', [Stock\StockEntreeController::class, 'valider']);
                Route::post('entrees/{entree}/refuser', [Stock\StockEntreeController::class, 'refuser']);
                Route::get('transferts', [Stock\StockTransfertController::class, 'index']);
                Route::post('transferts', [Stock\StockTransfertController::class, 'store']);
                Route::get('transferts/{transfert}', [Stock\StockTransfertController::class, 'show']);
                Route::post('transferts/{transfert}/recevoir', [Stock\StockTransfertController::class, 'recevoir']);
                Route::get('sorties', [Stock\StockSortieController::class, 'index']);
                Route::post('sorties/retour-client', [Stock\StockSortieController::class, 'retourClient']);
                Route::get('sorties/{sortie}', [Stock\StockSortieController::class, 'show']);
                Route::post('sorties/{sortie}/changer-lieu', [Stock\StockSortieController::class, 'changerLieu']);
                Route::post('sorties/{sortie}/preparer', [Stock\StockSortieController::class, 'preparer']);
                Route::post('sorties/{sortie}/remettre', [Stock\StockSortieController::class, 'remettre']);
                Route::post('sorties/{sortie}/livree', [Stock\StockSortieController::class, 'livree']);
                Route::post('sorties/{sortie}/echec', [Stock\StockSortieController::class, 'echec']);
                Route::post('sorties/{sortie}/retour', [Stock\StockSortieController::class, 'confirmerRetour']);
                Route::get('sous-traitance', [Stock\StockSousTraitanceController::class, 'index']);
                Route::get('sous-traitance/{st}', [Stock\StockSousTraitanceController::class, 'show']);
                Route::post('sous-traitance/{st}/etape', [Stock\StockSousTraitanceController::class, 'etape']);
                Route::get('declarations', [Stock\StockDeclarationController::class, 'index']);
                Route::post('declarations', [Stock\StockDeclarationController::class, 'store']);
                Route::post('declarations/{declaration}/valider', [Stock\StockDeclarationController::class, 'valider']);
                Route::post('declarations/{declaration}/refuser', [Stock\StockDeclarationController::class, 'refuser']);
                Route::get('inventaires', [Stock\StockDeclarationController::class, 'inventaires']);
                Route::post('inventaires', [Stock\StockDeclarationController::class, 'commencerInventaire']);
                Route::get('inventaires/{inventaire}', [Stock\StockDeclarationController::class, 'inventaire']);
                Route::post('inventaires/{inventaire}/compter', [Stock\StockDeclarationController::class, 'compter']);
                Route::post('inventaires/{inventaire}/terminer', [Stock\StockDeclarationController::class, 'terminerInventaire']);
                Route::post('inventaires/{inventaire}/envoyer', [Stock\StockDeclarationController::class, 'envoyerInventaire']);
            });
            Route::put('parametres/support', [ParametreController::class, 'modifierSupport']);
            Route::put('parametres/contact-commercial', [ParametreController::class, 'modifierContactCommercial']);
            Route::put('parametres/contact-fournisseur', [ParametreController::class, 'modifierContactFournisseur']);
            // Connecteur Claude (serveur MCP /mcp) : jetons d'accès et modules confiés — super-admin uniquement.
            Route::get('mcp/jetons', [AdminJetonMcpController::class, 'index']);
            Route::post('mcp/jetons', [AdminJetonMcpController::class, 'store'])->middleware('throttle:10,1');
            Route::post('mcp/jetons/{jeton}/revoquer', [AdminJetonMcpController::class, 'revoquer']);
            Route::patch('mcp/jetons/{jeton}', [AdminJetonMcpController::class, 'modifier']);

            Route::middleware('espace:clients')->group(function () {
                Route::get('clients', [ClientController::class, 'index']);
                // Client + adresse + commande + livreur en une seule transaction (écran "Nouveau client").
                Route::post('clients/nouvelle-commande', [AdminNouvelleCommandeClientController::class, 'store']);
                // Import d'une liste de clients (CSV lu et mis au format côté Admin), par lots.
                Route::post('clients/import', [ImportClientController::class, 'store']);
                Route::get('clients/tableau-de-bord', [ClientController::class, 'tableauDeBord']);
                Route::get('clients/{utilisateur}', [ClientController::class, 'show']);
                Route::delete('clients/{utilisateur}', [ClientController::class, 'supprimer']);
                Route::post('clients/{utilisateur}/notifier', [ClientController::class, 'notifier']);
                Route::get('fidelite', [FideliteController::class, 'index']);
                Route::get('assistant-ia/clients', [AdminAssistantIaController::class, 'index']);
                Route::get('assistant-ia/clients/{utilisateur}/messages', [AdminAssistantIaController::class, 'messages']);
            });

            Route::middleware('espace:commandes')->group(function () {
                Route::get('commandes', [AdminCommandeController::class, 'index']);
                Route::get('confirmations', [AdminCommandeController::class, 'confirmations']);
                Route::get('commandes/{commande}', [AdminCommandeController::class, 'show']);
                Route::patch('commandes/{commande}/statut', [AdminCommandeController::class, 'changerStatut']);
                Route::patch('commandes/{commande}/commission', [AdminCommandeController::class, 'modifierCommission']);
                // Frais confirmés au passage « Livré et payé » ou à l'annulation (comptabilité).
                Route::get('commandes/{commande}/frais', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'frais']);
                Route::put('commandes/{commande}/frais', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerFrais']);
                Route::delete('commandes/{commande}', [AdminCommandeController::class, 'supprimer'])->whereNumber('commande');
            });

            Route::middleware('espace:livreurs')->group(function () {
                Route::get('livreurs/tableau-de-bord', [AdminLivreurController::class, 'tableauDeBord']);
                Route::get('boutique/commandes', [AdminBoutiqueController::class, 'commandes']);
            });

            Route::middleware('espace:commerciaux')->group(function () {
                Route::get('commerciaux/tableau-de-bord', [AdminCommercialController::class, 'tableauDeBord']);
                // Performance & classements (métriques, score, objectifs).
                Route::get('commerciaux/performance', [AdminCommercialController::class, 'performance']);
                Route::get('commerciaux/commissions', [AdminCommercialController::class, 'commissions']);
                Route::put('commerciaux/objectifs', [AdminCommercialController::class, 'modifierObjectifs']);
                Route::patch('commerciaux/{commercial}/objectif', [AdminCommercialController::class, 'modifierObjectifCommercial']);
                // Portefeuilles : détail, contrôle des écarts (retraits payés non déduits…) et correction.
                Route::get('commerciaux/portefeuilles/controle', [\App\Http\Controllers\Api\Admin\PortefeuilleCommercialController::class, 'controle']);
                Route::get('commerciaux/{commercial}/portefeuille', [\App\Http\Controllers\Api\Admin\PortefeuilleCommercialController::class, 'show'])->whereNumber('commercial');
                Route::post('commerciaux/{commercial}/portefeuille/corriger', [\App\Http\Controllers\Api\Admin\PortefeuilleCommercialController::class, 'corriger'])->whereNumber('commercial');
            });

            // Recruteurs & QR Commerces (espace qr-commerces de l'admin Daymond).
            Route::prefix('qr')->middleware('espace:recruteurs')->group(function () {
                Route::get('templates', [AdminQrCommercesController::class, 'templates']);
                Route::post('templates', [AdminQrCommercesController::class, 'creerTemplate']);
                Route::get('templates/{id}', [AdminQrCommercesController::class, 'template'])->whereNumber('id');
                Route::post('templates/{id}', [AdminQrCommercesController::class, 'modifierTemplate'])->whereNumber('id'); // POST : FormData avec fichier
                Route::delete('templates/{id}', [AdminQrCommercesController::class, 'supprimerTemplate'])->whereNumber('id');
                Route::get('batches', [AdminQrCommercesController::class, 'lots']);
                Route::post('batches', [AdminQrCommercesController::class, 'creerLot']);
                Route::get('batches/{id}', [AdminQrCommercesController::class, 'lot'])->whereNumber('id');
                Route::get('batches/{id}/status', [AdminQrCommercesController::class, 'statutLot'])->whereNumber('id');
                Route::get('codes', [AdminQrCommercesController::class, 'codes']);
                Route::get('codes/stats', [AdminQrCommercesController::class, 'statsCodes']);
                Route::get('codes/{id}', [AdminQrCommercesController::class, 'code'])->whereNumber('id');
                Route::post('codes/{id}/toggle', [AdminQrCommercesController::class, 'basculerCode'])->whereNumber('id');
                Route::get('agents', [AdminQrCommercesController::class, 'recruteurs']);
                Route::get('agents/stats', [AdminQrCommercesController::class, 'statsRecruteurs']);
                Route::get('agents/{id}', [AdminQrCommercesController::class, 'recruteur'])->whereNumber('id');
                Route::post('agents/{id}/toggle', [AdminQrCommercesController::class, 'basculerRecruteur'])->whereNumber('id');
                Route::get('commerces', [AdminQrCommercesController::class, 'commerces']);
                Route::get('commerces/stats', [AdminQrCommercesController::class, 'statsCommerces']);
                Route::get('commerces/{id}', [AdminQrCommercesController::class, 'commerce'])->whereNumber('id');
                Route::post('commerces/{id}/toggle', [AdminQrCommercesController::class, 'basculerCommerce'])->whereNumber('id');
                Route::get('agent-withdrawals', [AdminQrCommercesController::class, 'retraits']);
                Route::put('agent-withdrawals/{id}/valider', [AdminQrCommercesController::class, 'validerRetrait'])->whereNumber('id');
                Route::put('agent-withdrawals/{id}/refuser', [AdminQrCommercesController::class, 'refuserRetrait'])->whereNumber('id');
            });

            Route::middleware('espace:finance')->group(function () {
                Route::get('retraits', [AdminRetraitController::class, 'index']);
                Route::post('retraits/{retrait}/valider', [AdminRetraitController::class, 'valider']);
                Route::post('retraits/{retrait}/refuser', [AdminRetraitController::class, 'refuser']);

                // Gestionnaire de comptabilité (calculé depuis les données de la plateforme ; seule écriture : règlement des dettes fournisseurs du stock).
                Route::prefix('comptabilite')->group(function () {
                    Route::get('synthese', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'synthese']);
                    Route::get('ventes', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'ventes']);
                    Route::get('journal', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'journal']);
                    Route::get('tresorerie', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'tresorerie']);
                    Route::get('engagements', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'engagements']);
                    Route::get('commissions', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'commissions']);
                    Route::get('dettes-stock', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'dettesStock']);
                    Route::post('dettes-stock/regler', [\App\Http\Controllers\Api\Admin\ComptabiliteController::class, 'reglerDettesStock']);
                    Route::get('accueil', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'accueil']);
                    Route::get('reglages', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'reglages']);
                    Route::post('comptes', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerCompte']);
                    Route::put('comptes/{compte}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerCompte']);
                    Route::get('operations', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'operations']);
                    Route::post('operations', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'creerOperation']);
                    Route::post('operations/{operation}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'modifierOperation']);
                    Route::delete('operations/{operation}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'supprimerOperation']);
                    Route::get('charges', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'charges']);
                    Route::post('charges', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerCharge']);
                    Route::put('charges/{charge}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerCharge']);
                    Route::delete('charges/{charge}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'supprimerCharge']);
                    Route::post('charges/{charge}/payer', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'payerCharge']);
                    Route::post('dettes', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerDette']);
                    Route::put('dettes/{dette}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerDette']);
                    Route::delete('dettes/{dette}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'supprimerDette']);
                    Route::get('a-payer', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'aPayer']);
                    Route::post('a-payer/marquer', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'marquerPaye']);
                    Route::get('investissements', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'investissements']);
                    Route::post('investissements', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerInvestissement']);
                    Route::put('investissements/{investissement}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerInvestissement']);
                    Route::delete('investissements/{investissement}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'supprimerInvestissement']);
                    Route::post('investissements/{investissement}/mouvement', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'mouvementInvestissement']);
                    Route::get('objectifs', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'objectifs']);
                    Route::post('objectifs', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'creerObjectif']);
                    Route::delete('objectifs/{objectif}', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'supprimerObjectif']);
                    Route::get('verifications', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'verifications']);
                    Route::post('verifications', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'verifier']);
                    Route::get('traces', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'traces']);
                    Route::get('commandes/{commande}/frais', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'frais']);
                    Route::put('commandes/{commande}/frais', [\App\Http\Controllers\Api\Admin\ComptabiliteSaisiesController::class, 'enregistrerFrais']);
                });
            });

            Route::middleware('espace:coordinateurs')->group(function () {
                Route::get('coordinateurs', [AdminCoordinateurController::class, 'index']);
                Route::get('coordinateurs/{coordinateur}', [AdminCoordinateurController::class, 'show']);
                Route::patch('coordinateurs/{coordinateur}/profil', [AdminCoordinateurController::class, 'modifierProfil']);
                Route::get('coordinateurs/{coordinateur}/activites', [AdminCoordinateurController::class, 'activites']);
            });

            // Partenaires Ordi'Space — création du compte via POST utilisateurs
            // (type_utilisateur=partenaire), voir Admin\PartenaireController.
            Route::middleware(['espace:partenaires', 'permission:'.PERMISSION_PARTENAIRES_GERER])->group(function () {
                Route::get('partenaires', [AdminPartenaireController::class, 'index']);
                Route::get('partenaires/{partenaire}', [AdminPartenaireController::class, 'show']);
                Route::patch('partenaires/{partenaire}', [AdminPartenaireController::class, 'modifier']);
                Route::get('partenaires/{partenaire}/tarifs', [AdminPartenaireController::class, 'tarifs']);
                Route::put('partenaires/{partenaire}/tarifs/{produit}', [AdminPartenaireController::class, 'definirTarif']);
                Route::delete('partenaires/{partenaire}/tarifs/{produit}', [AdminPartenaireController::class, 'supprimerTarif']);
                Route::get('partenaires/{partenaire}/stock', [AdminPartenaireController::class, 'stock']);
                Route::get('partenaires/{partenaire}/stock/mouvements', [AdminPartenaireController::class, 'mouvements']);
                Route::post('partenaires/{partenaire}/stock/{produit}/ajustement', [AdminPartenaireController::class, 'ajusterStock']);
                Route::get('partenaires/{partenaire}/commandes', [AdminPartenaireController::class, 'commandes']);

                Route::get('approvisionnements-partenaires', [AdminApprovisionnementPartenaireController::class, 'index']);
                Route::get('approvisionnements-partenaires/{approvisionnement}', [AdminApprovisionnementPartenaireController::class, 'show']);
                Route::get('approvisionnements-partenaires/{approvisionnement}/preuve', [AdminApprovisionnementPartenaireController::class, 'preuve']);
                Route::post('approvisionnements-partenaires/{approvisionnement}/valider', [AdminApprovisionnementPartenaireController::class, 'validerPaiement']);
                Route::post('approvisionnements-partenaires/{approvisionnement}/refuser', [AdminApprovisionnementPartenaireController::class, 'refuserPaiement']);
                Route::post('approvisionnements-partenaires/{approvisionnement}/expedier', [AdminApprovisionnementPartenaireController::class, 'expedier']);
                Route::post('approvisionnements-partenaires/{approvisionnement}/annuler', [AdminApprovisionnementPartenaireController::class, 'annuler']);
            });
        });
    });
});
