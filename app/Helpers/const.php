<?php

/**
 * Constantes techniques globales d'OrdiSpace.
 *
 * Valeurs identiques à celles déjà utilisées dans les migrations (colonnes
 * enum) et les seeders — on nomme ici ce qui existait déjà en chaîne de
 * caractères libre, sans changer aucune valeur stockée en base.
 *
 * Chargé automatiquement via composer.json > autoload > files.
 */

// --- Pagination ---------------------------------------------------------
defined('PAGINATION_PAR_DEFAUT') || define('PAGINATION_PAR_DEFAUT', 20);
defined('PAGINATION_MAX') || define('PAGINATION_MAX', 100);

// --- Authentification / 2FA ---------------------------------------------
defined('OTP_LONGUEUR') || define('OTP_LONGUEUR', 6);
defined('OTP_EXPIRATION_MINUTES') || define('OTP_EXPIRATION_MINUTES', 5);
// Au-delà de ce nombre d'échecs, le code est invalidé (il faut en redemander
// un) — limite le brute-force même si l'attaquant répartit ses tentatives
// sur plusieurs IP pour contourner le throttle réseau.
defined('OTP_TENTATIVES_MAX') || define('OTP_TENTATIVES_MAX', 5);

// --- Mot de passe oublié (personnel : Fournisseur, Commercial, Livreur,
// Coordinateur, Technicien, Administrateur — jamais Client, qui se connecte
// par téléphone/OTP sans mot de passe) --------------------------------------
// Plus généreux que OTP_EXPIRATION_MINUTES (2FA) : le code part par e-mail,
// canal plus lent à consulter qu'un WhatsApp de connexion.
defined('PASSWORD_RESET_EXPIRATION_MINUTES') || define('PASSWORD_RESET_EXPIRATION_MINUTES', 30);
defined('PASSWORD_RESET_TENTATIVES_MAX') || define('PASSWORD_RESET_TENTATIVES_MAX', 5);

// --- Téléphone (connexion Client par WhatsApp + OTP) ---------------------
// Indicatif appliqué aux numéros locaux (ex. "07 79 36 38 09") saisis sans
// indicatif — l'activité d'OrdiSpace est basée en Côte d'Ivoire.
defined('TELEPHONE_INDICATIF_PAYS_DEFAUT') || define('TELEPHONE_INDICATIF_PAYS_DEFAUT', '+225');

// --- Agent commercial IA système ------------------------------------------
// Compte "commercial" de service utilisé pour enregistrer les commandes
// passées en self-service par un client depuis l'appli (aucun commercial
// humain n'intervient) — voir CommandeController::store().
defined('AGENT_IA_EMAIL') || define('AGENT_IA_EMAIL', 'agent-ia@ordispace.local');
defined('AGENT_IA_NOM_MODELE') || define('AGENT_IA_NOM_MODELE', 'OrdiSpace Assistant');
defined('CANAL_VENTE_BOUTIQUE_APPLICATION') || define('CANAL_VENTE_BOUTIQUE_APPLICATION', 'Boutique application');

// --- Upload d'images produit (stockage local, disque "public") ----------
defined('IMAGE_PRODUIT_MAX_PAR_ENVOI') || define('IMAGE_PRODUIT_MAX_PAR_ENVOI', 8);
defined('IMAGE_PRODUIT_MAX_TOTAL') || define('IMAGE_PRODUIT_MAX_TOTAL', 8);
defined('IMAGE_MIMES_AUTORISES') || define('IMAGE_MIMES_AUTORISES', 'jpg,jpeg,png,webp');
defined('IMAGE_MAX_POIDS_KO') || define('IMAGE_MAX_POIDS_KO', 5120); // 5 Mo, en Ko (unité attendue par la règle "max" de Laravel)
defined('IMAGE_PRODUIT_DISQUE') || define('IMAGE_PRODUIT_DISQUE', 'public');
defined('IMAGE_PRODUIT_DOSSIER') || define('IMAGE_PRODUIT_DOSSIER', 'produits');

// --- Statuts PRODUIT (cf. migration create_produits_table) ---------------
defined('STATUT_PRODUIT_EN_ATTENTE') || define('STATUT_PRODUIT_EN_ATTENTE', 'en_attente');
defined('STATUT_PRODUIT_VALIDE') || define('STATUT_PRODUIT_VALIDE', 'valide');
defined('STATUT_PRODUIT_REJETE') || define('STATUT_PRODUIT_REJETE', 'rejete');
defined('STATUT_PRODUIT_CORRIGE') || define('STATUT_PRODUIT_CORRIGE', 'corrige');

// --- Décision de validation (cf. migration validations_produits) ---------
defined('DECISION_VALIDATION_VALIDE') || define('DECISION_VALIDATION_VALIDE', 'valide');
defined('DECISION_VALIDATION_REJETE') || define('DECISION_VALIDATION_REJETE', 'rejete');

// --- Statuts COMMANDE (cf. migration create_commandes_table) -------------
defined('STATUT_COMMANDE_EN_ATTENTE') || define('STATUT_COMMANDE_EN_ATTENTE', 'en_attente');
defined('STATUT_COMMANDE_VALIDEE') || define('STATUT_COMMANDE_VALIDEE', 'validee');
defined('STATUT_COMMANDE_EN_PREPARATION') || define('STATUT_COMMANDE_EN_PREPARATION', 'en_preparation');
defined('STATUT_COMMANDE_EN_LIVRAISON') || define('STATUT_COMMANDE_EN_LIVRAISON', 'en_livraison');
defined('STATUT_COMMANDE_LIVREE') || define('STATUT_COMMANDE_LIVREE', 'livree');
defined('STATUT_COMMANDE_ANNULEE') || define('STATUT_COMMANDE_ANNULEE', 'annulee');
// Statuts "problème" — posés par un coordinateur avant validation, cf.
// CommandeController::traiterProbleme() (Espace Coordinateur).
defined('STATUT_COMMANDE_REPORTEE') || define('STATUT_COMMANDE_REPORTEE', 'reportee');
defined('STATUT_COMMANDE_CLIENT_INJOIGNABLE') || define('STATUT_COMMANDE_CLIENT_INJOIGNABLE', 'client_injoignable');
defined('STATUT_COMMANDE_NUMERO_INCORRECT') || define('STATUT_COMMANDE_NUMERO_INCORRECT', 'numero_incorrect');
// Statuts de suivi du client (joindre le client, prendre sa disponibilité) :
// ils portent un motif, et le report une nouvelle date de livraison.
defined('STATUTS_COMMANDE_SUIVI_CLIENT') || define('STATUTS_COMMANDE_SUIVI_CLIENT', [STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_CLIENT_INJOIGNABLE, STATUT_COMMANDE_NUMERO_INCORRECT]);
// Statuts où la commande est confirmée (une « vente » dans les statistiques et
// objectifs des commerciaux). La commission, elle, n'est créditée qu'à la
// livraison — voir STATUT_COMMISSION_COMMERCIAL_CREDITEE.
defined('STATUTS_COMMISSION_COMMERCIAL_ACQUISE') || define('STATUTS_COMMISSION_COMMERCIAL_ACQUISE', [
    STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_EN_LIVRAISON, STATUT_COMMANDE_LIVREE,
]);
// Statut qui crédite la commission du commercial sur son portefeuille (une seule
// fois, quel que soit le chemin) : la commande livrée. Avant, la validation
// suffisait et le commercial pouvait retirer une commission sur une commande
// finalement jamais livrée — voir CommandeObserver et
// Commande::crediterCommissionCommercialSiEligible().
defined('STATUT_COMMISSION_COMMERCIAL_CREDITEE') || define('STATUT_COMMISSION_COMMERCIAL_CREDITEE', STATUT_COMMANDE_LIVREE);

// ----- Statuts LIVRAISON (cf. migration create_livraisons_table) -----------
defined('STATUT_LIVRAISON_EN_PREPARATION') || define('STATUT_LIVRAISON_EN_PREPARATION', 'en_preparation');
defined('STATUT_LIVRAISON_EN_ATTENTE_LIVREUR') || define('STATUT_LIVRAISON_EN_ATTENTE_LIVREUR', 'en_attente_livreur');
// Assignée par le coordinateur, en attente d'acceptation par le livreur —
// distinct de EN_COURS, qui ne s'applique qu'une fois la mission acceptée.
defined('STATUT_LIVRAISON_ASSIGNEE') || define('STATUT_LIVRAISON_ASSIGNEE', 'assignee');
defined('STATUT_LIVRAISON_EN_COURS') || define('STATUT_LIVRAISON_EN_COURS', 'en_cours');
defined('STATUT_LIVRAISON_LIVREE') || define('STATUT_LIVRAISON_LIVREE', 'livree');
defined('STATUT_LIVRAISON_ECHOUEE') || define('STATUT_LIVRAISON_ECHOUEE', 'echouee');

// Pas de saisie libre côté fournisseur (écran "Recherche d'un livreur") — un
// pas fixe, en FCFA, à chaque clic sur "Augmenter".
defined('FRAIS_LIVRAISON_INCREMENT') || define('FRAIS_LIVRAISON_INCREMENT', 500);

// Retour physique au dépôt (commande annulée pendant qu'un livreur a déjà le
// colis) — noms distincts de STATUT_RETOUR_* ci-dessous (domaine retour-produit
// fournisseur, table `retours`, sans rapport).
defined('STATUT_RETOUR_LIVRAISON_EN_COURS') || define('STATUT_RETOUR_LIVRAISON_EN_COURS', 'en_cours');
defined('STATUT_RETOUR_LIVRAISON_EFFECTUE') || define('STATUT_RETOUR_LIVRAISON_EFFECTUE', 'effectue');

// --- Paiement (cf. migration create_paiements_table) ---------------------
defined('MODE_PAIEMENT_MOBILE_MONEY') || define('MODE_PAIEMENT_MOBILE_MONEY', 'mobile_money');
defined('MODE_PAIEMENT_ESPECES') || define('MODE_PAIEMENT_ESPECES', 'especes');

defined('STATUT_PAIEMENT_EN_ATTENTE') || define('STATUT_PAIEMENT_EN_ATTENTE', 'en_attente');
defined('STATUT_PAIEMENT_CONFIRME') || define('STATUT_PAIEMENT_CONFIRME', 'confirme');
defined('STATUT_PAIEMENT_ECHOUE') || define('STATUT_PAIEMENT_ECHOUE', 'echoue');

// ------ Statuts DEMANDE_SAV (cf. migration create_demandes_sav_table) -------
defined('STATUT_DEMANDE_SAV_EN_ATTENTE') || define('STATUT_DEMANDE_SAV_EN_ATTENTE', 'en_attente');
defined('STATUT_DEMANDE_SAV_PLANIFIEE') || define('STATUT_DEMANDE_SAV_PLANIFIEE', 'planifiee');
defined('STATUT_DEMANDE_SAV_EN_COURS') || define('STATUT_DEMANDE_SAV_EN_COURS', 'en_cours');
defined('STATUT_DEMANDE_SAV_RESOLUE') || define('STATUT_DEMANDE_SAV_RESOLUE', 'resolue');
defined('STATUT_DEMANDE_SAV_CLOTUREE') || define('STATUT_DEMANDE_SAV_CLOTUREE', 'cloturee');

// ----- Statuts INTERVENTION (cf. migration create_interventions_table) -----
defined('STATUT_INTERVENTION_PLANIFIEE') || define('STATUT_INTERVENTION_PLANIFIEE', 'planifiee');
defined('STATUT_INTERVENTION_EN_COURS') || define('STATUT_INTERVENTION_EN_COURS', 'en_cours');
defined('STATUT_INTERVENTION_TERMINEE') || define('STATUT_INTERVENTION_TERMINEE', 'terminee');
defined('STATUT_INTERVENTION_ANNULEE') || define('STATUT_INTERVENTION_ANNULEE', 'annulee');

// ----- Statuts RENDEZ_VOUS (cf. migration add_statut_rdv_to_rendez_vous_table) -----
defined('STATUT_RDV_DEMANDE') || define('STATUT_RDV_DEMANDE', 'demande');
defined('STATUT_RDV_CONFIRME') || define('STATUT_RDV_CONFIRME', 'confirme');
defined('STATUT_RDV_REPORTE') || define('STATUT_RDV_REPORTE', 'reporte');
defined('STATUT_RDV_REFUSE') || define('STATUT_RDV_REFUSE', 'refuse');
defined('STATUT_RDV_TERMINE') || define('STATUT_RDV_TERMINE', 'termine');

// --- Statuts RETOUR (cf. migration create_retours_table) -----------------
defined('STATUT_RETOUR_EN_ATTENTE') || define('STATUT_RETOUR_EN_ATTENTE', 'en_attente');
defined('STATUT_RETOUR_ACCEPTE') || define('STATUT_RETOUR_ACCEPTE', 'accepte');
defined('STATUT_RETOUR_REFUSE') || define('STATUT_RETOUR_REFUSE', 'refuse');
defined('STATUT_RETOUR_REMBOURSE') || define('STATUT_RETOUR_REMBOURSE', 'rembourse');

// --- Statuts COMPTE UTILISATEUR (cf. migration create_users_table) -------
defined('STATUT_COMPTE_ACTIF') || define('STATUT_COMPTE_ACTIF', 'actif');
defined('STATUT_COMPTE_SUSPENDU') || define('STATUT_COMPTE_SUSPENDU', 'suspendu');
defined('STATUT_COMPTE_DESACTIVE') || define('STATUT_COMPTE_DESACTIVE', 'desactive');
defined('STATUT_COMPTE_SUPPRIME') || define('STATUT_COMPTE_SUPPRIME', 'supprime');

// --- Garantie de base, gratuite, incluse à l'achat (cf. migration garanties) --
defined('TYPE_GARANTIE_CONSTRUCTEUR') || define('TYPE_GARANTIE_CONSTRUCTEUR', 'constructeur');
defined('TYPE_GARANTIE_ORDISPACE') || define('TYPE_GARANTIE_ORDISPACE', 'ordispace');

// --- Type de livraison PRODUIT (physique vs licence numérique) -----------
defined('TYPE_LIVRAISON_PHYSIQUE') || define('TYPE_LIVRAISON_PHYSIQUE', 'physique');
defined('TYPE_LIVRAISON_NUMERIQUE') || define('TYPE_LIVRAISON_NUMERIQUE', 'numerique');
// Mode de vente d'un produit fournisseur (valeurs du module Stock, voir StockConst).
defined('MODE_VENTE_DEPOT') || define('MODE_VENTE_DEPOT', 'depot_vente');
defined('MODE_VENTE_SOUS_TRAITANCE') || define('MODE_VENTE_SOUS_TRAITANCE', 'sous_traitance');

// --- GarantiX (abonnement de maintenance étendue, distinct de GARANTIE) --
defined('STATUT_ABONNEMENT_GARANTIX_ACTIF') || define('STATUT_ABONNEMENT_GARANTIX_ACTIF', 'actif');
defined('STATUT_ABONNEMENT_GARANTIX_EXPIRE') || define('STATUT_ABONNEMENT_GARANTIX_EXPIRE', 'expire');
defined('STATUT_ABONNEMENT_GARANTIX_RESILIE') || define('STATUT_ABONNEMENT_GARANTIX_RESILIE', 'resilie');

// --- Privilège Space (promotions/codes publiés par l'Administrateur) ----
defined('TYPE_PRIVILEGE_REMISE_POURCENTAGE') || define('TYPE_PRIVILEGE_REMISE_POURCENTAGE', 'remise_pourcentage');
defined('TYPE_PRIVILEGE_REMISE_MONTANT') || define('TYPE_PRIVILEGE_REMISE_MONTANT', 'remise_montant');
defined('TYPE_PRIVILEGE_LIVRAISON_GRATUITE') || define('TYPE_PRIVILEGE_LIVRAISON_GRATUITE', 'livraison_gratuite');
defined('TYPE_PRIVILEGE_PARRAINAGE') || define('TYPE_PRIVILEGE_PARRAINAGE', 'parrainage');

// --- Parrainage & portefeuille client ------------------------------------
defined('PARRAINAGE_CODE_PREFIXE') || define('PARRAINAGE_CODE_PREFIXE', 'ACHAT');
defined('PARRAINAGE_CODE_SUFFIXE') || define('PARRAINAGE_CODE_SUFFIXE', '2026');
defined('TYPE_TRANSACTION_PORTEFEUILLE_CREDIT') || define('TYPE_TRANSACTION_PORTEFEUILLE_CREDIT', 'credit');
defined('TYPE_TRANSACTION_PORTEFEUILLE_DEBIT') || define('TYPE_TRANSACTION_PORTEFEUILLE_DEBIT', 'debit');
// Débit du portefeuille commercial pour un vrai retrait Mobile Money (Admin\RetraitController) :
// la comptabilité le distingue ainsi des reprises et ajustements de commission.
defined('LIBELLE_RETRAIT_COMMERCIAL') || define('LIBELLE_RETRAIT_COMMERCIAL', 'Retrait effectué');

defined('STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE') || define('STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE', 'en_attente');
defined('STATUT_TRANSACTION_PORTEFEUILLE_PAYE') || define('STATUT_TRANSACTION_PORTEFEUILLE_PAYE', 'paye');

// --- Achats externes (Centre de paiement des commissions, app Fournisseur) --
// Vente d'un produit faite par le fournisseur HORS du flux commande in-app
// (il encaisse lui-même le client) — contrairement aux commandes normales,
// où la marge Ordi'Space est déjà retenue via l'écart prix_vente/prix et où
// le fournisseur ne doit donc jamais rien reverser (voir
// Commande::crediterFournisseursSiEligible()), ici Ordi'Space n'a aucun autre
// moyen de connaître la vente : le fournisseur la déclare et doit sa
// commission (Fournisseur::taux_commission appliqué au montant déclaré).
defined('STATUT_ACHAT_EXTERNE_EN_ATTENTE') || define('STATUT_ACHAT_EXTERNE_EN_ATTENTE', 'en_attente');
defined('STATUT_ACHAT_EXTERNE_PAYE') || define('STATUT_ACHAT_EXTERNE_PAYE', 'paye');

// "Modifier le montant" — demande du fournisseur de réduire la commission
// due sur un achat externe, soumise à validation Coordinateur (pas encore
// construite). Tant que `statut_modification` n'est pas "approuvee", le
// montant ORIGINAL (`commission_due`) reste le seul dû — voir
// ProduitController::demanderModificationAchatExterne().
defined('STATUT_MODIFICATION_EN_ATTENTE') || define('STATUT_MODIFICATION_EN_ATTENTE', 'en_attente');
defined('STATUT_MODIFICATION_APPROUVEE') || define('STATUT_MODIFICATION_APPROUVEE', 'approuvee');
defined('STATUT_MODIFICATION_REJETEE') || define('STATUT_MODIFICATION_REJETEE', 'rejetee');

// --- Livraison gratuite automatique (cf. Privilege type livraison_gratuite) --
// Déclenchée à la Nième commande du client (2 = sa deuxième commande).
defined('SEUIL_COMMANDE_LIVRAISON_GRATUITE') || define('SEUIL_COMMANDE_LIVRAISON_GRATUITE', 2);

// --- Tutoriels & astuces (contenu publié par l'Administrateur) ----------
defined('STATUT_TUTORIEL_BROUILLON') || define('STATUT_TUTORIEL_BROUILLON', 'brouillon');
defined('STATUT_TUTORIEL_PUBLIE') || define('STATUT_TUTORIEL_PUBLIE', 'publie');

// Academy Space (app client) : deux onglets distincts sur le même contenu.
defined('TYPE_TUTORIEL_RAPIDE') || define('TYPE_TUTORIEL_RAPIDE', 'tutoriel_rapide');
defined('TYPE_TUTORIEL_FORMATION') || define('TYPE_TUTORIEL_FORMATION', 'formation');
// Formation spécifique de vente : créée par l'Admin, visible des seuls commerciaux.
defined('TYPE_TUTORIEL_FORMATION_VENTE') || define('TYPE_TUTORIEL_FORMATION_VENTE', 'formation_vente');
defined('TUTORIEL_DOSSIER') || define('TUTORIEL_DOSSIER', 'tutoriels');
// Vidéos de formation téléversées par l'Admin : envoi découpé en morceaux
// (contourne upload_max_filesize de l'hébergement), assemblées côté serveur.
defined('TUTORIEL_VIDEO_DOSSIER') || define('TUTORIEL_VIDEO_DOSSIER', 'tutoriels/videos');
defined('TUTORIEL_VIDEO_MIMES_AUTORISES') || define('TUTORIEL_VIDEO_MIMES_AUTORISES', 'mp4,mov,webm,m4v');
defined('TUTORIEL_VIDEO_MAX_POIDS_KO') || define('TUTORIEL_VIDEO_MAX_POIDS_KO', 512000); // 500 Mo
defined('TELEVERSEMENT_MORCEAU_MAX_KO') || define('TELEVERSEMENT_MORCEAU_MAX_KO', 5120); // 5 Mo par morceau
defined('TELEVERSEMENT_DOSSIER') || define('TELEVERSEMENT_DOSSIER', 'televersements');

// --- Journal d'audit (fil "Activités" de la fiche client admin) ---------
defined('ACTION_COMMANDE_CREEE') || define('ACTION_COMMANDE_CREEE', 'commande_creee');
defined('ACTION_GARANTIX_SOUSCRIPTION') || define('ACTION_GARANTIX_SOUSCRIPTION', 'garantix_souscription');
defined('ACTION_PANNE_DECLAREE') || define('ACTION_PANNE_DECLAREE', 'panne_declaree');
defined('ACTION_PRIVILEGE_UTILISE') || define('ACTION_PRIVILEGE_UTILISE', 'privilege_utilise');
defined('ACTION_PANIER_AJOUT') || define('ACTION_PANIER_AJOUT', 'panier_ajout');
defined('ACTION_TUTORIEL_VU') || define('ACTION_TUTORIEL_VU', 'tutoriel_vu');
defined('ACTION_ACOMPTE_CONFIRMATION_PAYE') || define('ACTION_ACOMPTE_CONFIRMATION_PAYE', 'acompte_confirmation_paye');
defined('ACTION_COMMANDE_STATUT_MODIFIE') || define('ACTION_COMMANDE_STATUT_MODIFIE', 'commande_statut_modifie');
// App Commercial : correction (nom, numéro, lieu, date de livraison) ou
// suppression d'une commande pas encore traitée par son commercial.
defined('ACTION_COMMANDE_MODIFIEE') || define('ACTION_COMMANDE_MODIFIEE', 'commande_modifiee');
defined('ACTION_COMMANDE_SUPPRIMEE') || define('ACTION_COMMANDE_SUPPRIMEE', 'commande_supprimee');
// Détail commande Admin : commission du commercial fixée à la main.
defined('ACTION_COMMANDE_COMMISSION_MODIFIEE') || define('ACTION_COMMANDE_COMMISSION_MODIFIEE', 'commande_commission_modifiee');
// Gestion de l'équipe commerciale par le coordinateur (écran Agent).
defined('ACTION_COMMERCIAL_CREE') || define('ACTION_COMMERCIAL_CREE', 'commercial_cree');
// Import d'une liste de clients (fichier CSV) par l'Admin de l'espace Clients.
defined('ACTION_CLIENTS_IMPORTES') || define('ACTION_CLIENTS_IMPORTES', 'clients_importes');
defined('ACTION_COMMERCIAL_MODIFIE') || define('ACTION_COMMERCIAL_MODIFIE', 'commercial_modifie');
defined('ACTION_COMMERCIAL_STATUT') || define('ACTION_COMMERCIAL_STATUT', 'commercial_statut');
defined('ACTION_COMMERCIAL_SUPPRIME') || define('ACTION_COMMERCIAL_SUPPRIME', 'commercial_supprime');
defined('ACTION_FOURNISSEUR_SUPPRIME') || define('ACTION_FOURNISSEUR_SUPPRIME', 'fournisseur_supprime');
defined('ACTION_MCP_ACTION') || define('ACTION_MCP_ACTION', 'mcp_action');
defined('ACTION_PORTEFEUILLE_COMMERCIAL_CORRIGE') || define('ACTION_PORTEFEUILLE_COMMERCIAL_CORRIGE', 'portefeuille_commercial_corrige');
// Produits assignés / désassignés à un commercial (Coordinateur ou Admin).
defined('ACTION_COMMERCIAL_PRODUIT_ASSIGNE') || define('ACTION_COMMERCIAL_PRODUIT_ASSIGNE', 'commercial_produit_assigne');
defined('ACTION_COMMERCIAL_PRODUIT_DESASSIGNE') || define('ACTION_COMMERCIAL_PRODUIT_DESASSIGNE', 'commercial_produit_desassigne');
defined('ACTION_RECLAMATION_CREEE') || define('ACTION_RECLAMATION_CREEE', 'reclamation_creee');
defined('ACTION_RECLAMATION_MODIFIEE') || define('ACTION_RECLAMATION_MODIFIEE', 'reclamation_modifiee');
defined('ACTION_RECLAMATION_ANNULEE') || define('ACTION_RECLAMATION_ANNULEE', 'reclamation_annulee');

// --- Suivi individuel des tutoriels/formations par client ----------------
defined('STATUT_PROGRESSION_VU') || define('STATUT_PROGRESSION_VU', 'vu');
defined('STATUT_PROGRESSION_TERMINE') || define('STATUT_PROGRESSION_TERMINE', 'termine');

// --- Réclamations clients (distinct des déclarations de panne SAV) ------
defined('STATUT_RECLAMATION_NOUVELLE') || define('STATUT_RECLAMATION_NOUVELLE', 'nouvelle');
defined('STATUT_RECLAMATION_EN_COURS') || define('STATUT_RECLAMATION_EN_COURS', 'en_cours');
defined('STATUT_RECLAMATION_RESOLUE') || define('STATUT_RECLAMATION_RESOLUE', 'resolue');
defined('STATUT_RECLAMATION_REJETEE') || define('STATUT_RECLAMATION_REJETEE', 'rejetee');
// Distinct de "rejetee" : ici c'est l'auteur lui-même qui annule sa
// réclamation (bouton "Annuler" de l'écran détail), pas le staff qui la
// rejette après instruction.
defined('STATUT_RECLAMATION_ANNULEE') || define('STATUT_RECLAMATION_ANNULEE', 'annulee');

// --- Segmentation client sur le nombre de commandes (hors annulées) -----
// Règle donnée par le PDG : Nouveau Client / Gros Acheteur / VIP, bornée sur
// le nombre de commandes valides passées. Plages ajustées pour ne plus se
// chevaucher (Nouveau 1-2, Gros Acheteur 3-5, VIP 6 et au-delà, sans plafond).
defined('SEUIL_NOUVEAU_CLIENT_MIN') || define('SEUIL_NOUVEAU_CLIENT_MIN', 1);
defined('SEUIL_NOUVEAU_CLIENT_MAX') || define('SEUIL_NOUVEAU_CLIENT_MAX', 2);
defined('SEUIL_GROS_ACHETEUR_MIN') || define('SEUIL_GROS_ACHETEUR_MIN', 3);
defined('SEUIL_GROS_ACHETEUR_MAX') || define('SEUIL_GROS_ACHETEUR_MAX', 5);
defined('SEUIL_VIP_MIN') || define('SEUIL_VIP_MIN', 6);

defined('SEGMENT_CLIENT_NOUVEAU') || define('SEGMENT_CLIENT_NOUVEAU', 'nouveau');
defined('SEGMENT_CLIENT_GROS_ACHETEUR') || define('SEGMENT_CLIENT_GROS_ACHETEUR', 'gros_acheteur');
defined('SEGMENT_CLIENT_VIP') || define('SEGMENT_CLIENT_VIP', 'vip');

// --- Assistance : questions fréquentes (contenu publié par l'Administrateur) --
defined('STATUT_QUESTION_BROUILLON') || define('STATUT_QUESTION_BROUILLON', 'brouillon');
defined('STATUT_QUESTION_PUBLIE') || define('STATUT_QUESTION_PUBLIE', 'publie');
// webm : format par défaut de MediaRecorder dans les navigateurs Chromium.
defined('AUDIO_MIMES_AUTORISES') || define('AUDIO_MIMES_AUTORISES', 'mp3,wav,m4a,ogg,webm');
defined('AUDIO_MAX_POIDS_KO') || define('AUDIO_MAX_POIDS_KO', 15360); // 15 Mo
defined('ASSISTANCE_AUDIO_DOSSIER') || define('ASSISTANCE_AUDIO_DOSSIER', 'assistance');

// --- Agent IA "Ellah" (page Aide rapide) ---------------------------------
defined('ROLE_MESSAGE_IA_CLIENT') || define('ROLE_MESSAGE_IA_CLIENT', 'client');
defined('ROLE_MESSAGE_IA_ASSISTANT') || define('ROLE_MESSAGE_IA_ASSISTANT', 'assistant');

// --- Discussion produit/commande (Espace Coordinateur, Phase 2) ---------
defined('TYPE_MESSAGE_TEXTE') || define('TYPE_MESSAGE_TEXTE', 'texte');
defined('TYPE_MESSAGE_IMAGE') || define('TYPE_MESSAGE_IMAGE', 'image');
defined('TYPE_MESSAGE_VIDEO') || define('TYPE_MESSAGE_VIDEO', 'video');
defined('TYPE_MESSAGE_AUDIO') || define('TYPE_MESSAGE_AUDIO', 'audio');
defined('TYPE_MESSAGE_NOTE_VOCALE') || define('TYPE_MESSAGE_NOTE_VOCALE', 'note_vocale');
defined('TYPE_MESSAGE_DOCUMENT') || define('TYPE_MESSAGE_DOCUMENT', 'document');
// Rapport quotidien automatique — voir MessageController::genererRapportQuotidienSiNecessaire().
defined('TYPE_MESSAGE_RAPPORT') || define('TYPE_MESSAGE_RAPPORT', 'rapport');
// Instantané de commande publié une seule fois à sa création — voir CommandeController::store().
defined('TYPE_MESSAGE_COMMANDE_CREEE') || define('TYPE_MESSAGE_COMMANDE_CREEE', 'commande_creee');
// Instantané {prix_liste, prix_propose} publié au démarrage d'une négociation
// de prix — voir MessageController::demarrerNegociationPrix().
defined('TYPE_MESSAGE_PROPOSITION_PRIX') || define('TYPE_MESSAGE_PROPOSITION_PRIX', 'proposition_prix');
defined('MESSAGE_CONTENU_MAX_LONGUEUR') || define('MESSAGE_CONTENU_MAX_LONGUEUR', 5000);
// Image et audio de message réutilisent les mimes/plafonds existants, mais
// un dossier dédié (pas mélangé aux pièces jointes métier produits/FAQ).
defined('MESSAGE_IMAGE_DOSSIER') || define('MESSAGE_IMAGE_DOSSIER', 'messages/images');
// Preuves jointes à une réclamation (écran "Détails" du coordinateur) — même
// disque/mimes/plafond que les images produit, dossier dédié.
defined('RECLAMATION_PREUVE_DOSSIER') || define('RECLAMATION_PREUVE_DOSSIER', 'reclamations/preuves');
// Preuve de livraison (photo prise par le livreur à la remise du colis).
defined('LIVRAISON_PREUVE_DOSSIER') || define('LIVRAISON_PREUVE_DOSSIER', 'livraisons/preuves');
// Photo de profil (tout utilisateur) — mêmes mimes/plafond que les images produit.
defined('PHOTO_PROFIL_DOSSIER') || define('PHOTO_PROFIL_DOSSIER', 'utilisateurs/photos');
// Types de véhicule déclarables par un Livreur (écran "Mon Profil").
defined('TYPES_VEHICULE_LIVREUR') || define('TYPES_VEHICULE_LIVREUR', ['moto', 'voiture', 'tricycle', 'velo']);
// Permis, CNI, carte grise — exigés dès l'auto-inscription du Livreur
// (décision PDG : il manipule l'argent du client, ces pièces permettent de
// l'identifier formellement en cas de vol/litige).
defined('LIVREUR_DOCUMENT_DOSSIER') || define('LIVREUR_DOCUMENT_DOSSIER', 'livreurs/documents');
// État déclaratif du produit (écran "Boutique") — liste ouverte à
// l'extension (simple tableau PHP, pas un ENUM SQL) : ajouter une valeur ne
// demande pas de migration.
defined('ETATS_PRODUIT') || define('ETATS_PRODUIT', ['neuf', 'quasi_neuf', 'occasion', 'reconditionne']);
// Marques proposées par le filtre "Marque" de la Boutique — stockées en majuscules
// (voir Produit::booted()). Toute autre marque tombe sous le choix "Autre".
defined('MARQUES_ORDINATEUR') || define('MARQUES_ORDINATEUR', ['HP', 'DELL', 'LENOVO', 'MACBOOK', 'ASUS', 'TOSHIBA', 'CHROMEBOOK']);
// Onglets de l'écran "Catégorie" de la Boutique : une catégorie appartient à une famille.
defined('FAMILLES_CATEGORIE') || define('FAMILLES_CATEGORIE', ['ordinateur', 'accessoires', 'logiciels']);
// Canal d'arrivée d'une vente "Boutique" du livreur (écran "Centre des ventes") :
// commande saisie à la main, lien partagé (WhatsApp), scan du QR de l'affiche.
defined('SOURCES_VENTE_BOUTIQUE') || define('SOURCES_VENTE_BOUTIQUE', ['manuelle', 'whatsapp', 'qr']);
// Retraits de commissions (portefeuille Boutique) : le livreur demande, l'Admin
// paie hors de l'app puis valide (avec la référence du transfert) ou refuse.
defined('STATUT_RETRAIT_EN_ATTENTE') || define('STATUT_RETRAIT_EN_ATTENTE', 'en_attente');
defined('STATUT_RETRAIT_VALIDE') || define('STATUT_RETRAIT_VALIDE', 'valide');
defined('STATUT_RETRAIT_REFUSE') || define('STATUT_RETRAIT_REFUSE', 'refuse');
defined('STATUT_RETRAIT_ANNULE') || define('STATUT_RETRAIT_ANNULE', 'annule');
defined('OPERATEURS_RETRAIT') || define('OPERATEURS_RETRAIT', ['Orange', 'Wave', 'Mtn', 'Moov']);
defined('RETRAIT_MONTANT_MINIMUM') || define('RETRAIT_MONTANT_MINIMUM', 1000);
// Commission du Commercial, PAR PRODUIT VENDU (quantité comprise), selon
// son type — voir App\Services\CommissionCommercial :
// - interne (salarié de l'entreprise) : montant fixe ;
// - indépendant (recruté) : Produit::commission_commercial_independant,
//   modifiable par l'Admin, ou le montant par défaut s'il est vide.
// Produit::commission_agent (formulaire Coordinateur) n'intervient jamais.
defined('CATEGORIE_COMMERCIAL_INTERNE') || define('CATEGORIE_COMMERCIAL_INTERNE', 'interne');
defined('CATEGORIE_COMMERCIAL_INDEPENDANT') || define('CATEGORIE_COMMERCIAL_INDEPENDANT', 'independant');
defined('CATEGORIES_COMMERCIAL') || define('CATEGORIES_COMMERCIAL', [CATEGORIE_COMMERCIAL_INTERNE, CATEGORIE_COMMERCIAL_INDEPENDANT]);
defined('COMMISSION_COMMERCIAL_INTERNE') || define('COMMISSION_COMMERCIAL_INTERNE', 1000);
defined('COMMISSION_COMMERCIAL_INDEPENDANT_DEFAUT') || define('COMMISSION_COMMERCIAL_INDEPENDANT_DEFAUT', 2500);
// Clé du réglage global (table parametres) : numéro du support Ordi'Space affiché aux livreurs.
defined('PARAMETRE_SUPPORT_TELEPHONE') || define('PARAMETRE_SUPPORT_TELEPHONE', 'support_telephone');
// Contact du service pour les commerciaux (écran "Contactez le service" de l'app Commercial) — fixés par l'Admin.
defined('PARAMETRE_CONTACT_COMMERCIAL_APPEL') || define('PARAMETRE_CONTACT_COMMERCIAL_APPEL', 'contact_commercial_appel');
defined('PARAMETRE_CONTACT_COMMERCIAL_WHATSAPP') || define('PARAMETRE_CONTACT_COMMERCIAL_WHATSAPP', 'contact_commercial_whatsapp');
// Contact du service pour les fournisseurs (écran "Contactez le service" de l'app Fournisseur) — fixés par l'Admin.
defined('PARAMETRE_CONTACT_FOURNISSEUR_APPEL') || define('PARAMETRE_CONTACT_FOURNISSEUR_APPEL', 'contact_fournisseur_appel');
defined('PARAMETRE_CONTACT_FOURNISSEUR_WHATSAPP') || define('PARAMETRE_CONTACT_FOURNISSEUR_WHATSAPP', 'contact_fournisseur_whatsapp');
defined('MESSAGE_AUDIO_DOSSIER') || define('MESSAGE_AUDIO_DOSSIER', 'messages/audio');
// Vidéo et document : aucun précédent dans le code, constantes nouvelles.
defined('VIDEO_MIMES_AUTORISES') || define('VIDEO_MIMES_AUTORISES', 'mp4,mov,webm');
defined('VIDEO_MAX_POIDS_KO') || define('VIDEO_MAX_POIDS_KO', 51200); // 50 Mo
defined('MESSAGE_VIDEO_DOSSIER') || define('MESSAGE_VIDEO_DOSSIER', 'messages/videos');
defined('DOCUMENT_MIMES_AUTORISES') || define('DOCUMENT_MIMES_AUTORISES', 'pdf,doc,docx,xls,xlsx');
defined('DOCUMENT_MAX_POIDS_KO') || define('DOCUMENT_MAX_POIDS_KO', 10240); // 10 Mo
defined('MESSAGE_DOCUMENT_DOSSIER') || define('MESSAGE_DOCUMENT_DOSSIER', 'messages/documents');

// --- Localités (frais de livraison, Espace Coordinateur) -----------------
// Liste fixe : communes d'Abidjan d'un côté, villes de Côte d'Ivoire de
// l'autre — utilisée à la fois pour l'adresse client et le barème produit.
defined('TYPE_LOCALITE_COMMUNE_ABIDJAN') || define('TYPE_LOCALITE_COMMUNE_ABIDJAN', 'commune_abidjan');
defined('TYPE_LOCALITE_VILLE') || define('TYPE_LOCALITE_VILLE', 'ville');

// --- Espaces de l'Admin Web (accès restreignable par admin non super-admin) ----
// Cf. VerifieEspaceAdmin + Administrateur::peutAccederEspace(). Le Dashboard
// général et l'onglet "Mon compte" des Settings restent toujours visibles ;
// seuls ces 11 espaces peuvent être individuellement accordés/retirés.
defined('ESPACES_ADMIN') || define('ESPACES_ADMIN', [
    'operations', 'commandes', 'clients', 'commerciaux', 'fournisseurs',
    'livreurs', 'maintenance', 'coordinateurs', 'finance', 'reports', 'partenaires', 'recruteurs', 'revendeurs', 'stock',
]);

// --- Partenaires Ordi'Space ----------------------------------------------
// Approvisionnement : le partenaire paie d'avance son prix de cession, l'Admin
// valide le paiement puis expédie ; le stock n'entre qu'à la réception.
defined('STATUT_APPRO_EN_ATTENTE_PAIEMENT') || define('STATUT_APPRO_EN_ATTENTE_PAIEMENT', 'en_attente_paiement');
defined('STATUT_APPRO_PAIEMENT_DECLARE') || define('STATUT_APPRO_PAIEMENT_DECLARE', 'paiement_declare');
defined('STATUT_APPRO_PAIEMENT_VALIDE') || define('STATUT_APPRO_PAIEMENT_VALIDE', 'paiement_valide');
defined('STATUT_APPRO_EXPEDIE') || define('STATUT_APPRO_EXPEDIE', 'expedie');
defined('STATUT_APPRO_RECU') || define('STATUT_APPRO_RECU', 'recu');
defined('STATUT_APPRO_ANNULE') || define('STATUT_APPRO_ANNULE', 'annule');

// Commande d'un client chez un partenaire : mêmes statuts que le circuit
// Ordi'Space (STATUT_COMMANDE_*). Stock du partenaire sorti à la validation
// (validee/en_preparation/en_livraison/livree), remis si annulée.
defined('STATUTS_CMD_PARTENAIRE_STOCK_SORTI') || define('STATUTS_CMD_PARTENAIRE_STOCK_SORTI', ['validee', 'en_preparation', 'en_livraison', 'livree']);

defined('MODE_REMISE_LIVRAISON') || define('MODE_REMISE_LIVRAISON', 'livraison');
defined('MODE_REMISE_RETRAIT_BOUTIQUE') || define('MODE_REMISE_RETRAIT_BOUTIQUE', 'retrait_boutique');

// Mouvements de stock partenaire (quantité signée, voir StockPartenaireService).
defined('MOUVEMENT_STOCK_APPROVISIONNEMENT') || define('MOUVEMENT_STOCK_APPROVISIONNEMENT', 'approvisionnement');
defined('MOUVEMENT_STOCK_VENTE') || define('MOUVEMENT_STOCK_VENTE', 'vente');
defined('MOUVEMENT_STOCK_RETOUR_ANNULATION') || define('MOUVEMENT_STOCK_RETOUR_ANNULATION', 'retour_annulation');
defined('MOUVEMENT_STOCK_AJUSTEMENT') || define('MOUVEMENT_STOCK_AJUSTEMENT', 'ajustement');

defined('PARTENAIRE_PREUVE_DOSSIER') || define('PARTENAIRE_PREUVE_DOSSIER', 'partenaires/preuves');
// Disque privé (storage/app/private) : preuves de paiement jamais publiques.
defined('PARTENAIRE_PREUVE_DISQUE') || define('PARTENAIRE_PREUVE_DISQUE', 'local');

// Appels internes (audio dans l'app, WebRTC) depuis les discussions produit — voir AppelController.
defined('STATUT_APPEL_SONNE') || define('STATUT_APPEL_SONNE', 'sonne');
defined('STATUT_APPEL_EN_COURS') || define('STATUT_APPEL_EN_COURS', 'en_cours');
defined('STATUT_APPEL_TERMINE') || define('STATUT_APPEL_TERMINE', 'termine');
defined('STATUT_APPEL_REFUSE') || define('STATUT_APPEL_REFUSE', 'refuse');
defined('STATUT_APPEL_MANQUE') || define('STATUT_APPEL_MANQUE', 'manque');
defined('STATUT_APPEL_ANNULE') || define('STATUT_APPEL_ANNULE', 'annule');
// Au-delà, un appel qui sonne sans réponse devient « manqué ».
defined('APPEL_SONNERIE_SECONDES') || define('APPEL_SONNERIE_SECONDES', 45);
// Sans signe de vie (interrogation) d'un participant pendant ce délai, l'appel en cours est clos.
// Pendant la sonnerie, la notification push est renvoyée à cet intervalle (téléphone fermé : nouvelle vibration).
defined('APPEL_RAPPEL_PUSH_SECONDES') || define('APPEL_RAPPEL_PUSH_SECONDES', 8);
defined('APPEL_INACTIVITE_SECONDES') || define('APPEL_INACTIVITE_SECONDES', 30);
defined('TYPES_SIGNAL_APPEL') || define('TYPES_SIGNAL_APPEL', ['offre', 'reponse', 'ice']);

// --- Système QR Commerces (Recruteur) — repris de Daymond -------------------
defined('QR_STATUS_NON_CONFIGURE') || define('QR_STATUS_NON_CONFIGURE', 'non_configure');
defined('QR_STATUS_CONFIGURE') || define('QR_STATUS_CONFIGURE', 'configure');
defined('QR_STATUS_ACTIF') || define('QR_STATUS_ACTIF', 'actif');
defined('QR_STATUS_DESACTIVE') || define('QR_STATUS_DESACTIVE', 'desactive');
defined('QR_PREFIX_DEFAULT') || define('QR_PREFIX_DEFAULT', 'ABJ');
defined('QR_STOCKAGE_DISQUE') || define('QR_STOCKAGE_DISQUE', 'public');
defined('COMMERCE_ACTIVITES') || define('COMMERCE_ACTIVITES', [
    'boutique', 'magasin', 'restaurant', 'mobile_money', 'cybercafe', 'pharmacie', 'salon', 'librairie', 'autres',
]);

// Rémunération du Recruteur (mêmes règles que l'agent terrain Daymond).
defined('RECRUTEUR_INSTANT_COMMISSION') || define('RECRUTEUR_INSTANT_COMMISSION', 100);   // par commerce validé, immédiat
defined('RECRUTEUR_DAILY_QUOTA') || define('RECRUTEUR_DAILY_QUOTA', 15);                // commerces par « jour payé »
defined('RECRUTEUR_DAILY_RATE') || define('RECRUTEUR_DAILY_RATE', 2000);                // FCFA par tranche de 15 (payé le samedi)
defined('RECRUTEUR_WEEKLY_QUOTA') || define('RECRUTEUR_WEEKLY_QUOTA', 90);              // objectif hebdomadaire
defined('RECRUTEUR_WEEKLY_MAX_DAYS') || define('RECRUTEUR_WEEKLY_MAX_DAYS', 6);         // jours rémunérables / semaine
defined('RECRUTEUR_PENALTY_PER_MISSING') || define('RECRUTEUR_PENALTY_PER_MISSING', 500);
defined('RECRUTEUR_RETRAIT_MINIMUM') || define('RECRUTEUR_RETRAIT_MINIMUM', 500);

// Présence : « en ligne » si l'app a appelé l'API dans ce délai (elle interroge l'API toutes les 10 à 30 s).
defined('PRESENCE_EN_LIGNE_SECONDES') || define('PRESENCE_EN_LIGNE_SECONDES', 120);
