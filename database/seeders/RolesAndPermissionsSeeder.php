<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;

class RolesAndPermissionsSeeder extends Seeder
{
    /**
     * Traduit en code la matrice de permissions validée avec le PDG
     * (cf. étude d'architecture technique — section Autorisation).
     * Constantes définies dans app/Helpers/role.php.
     */
    private const PERMISSIONS = [
        PERMISSION_PRODUITS_CREER,
        PERMISSION_PRODUITS_MODIFIER,
        PERMISSION_PRODUITS_VALIDER,
        PERMISSION_PRODUITS_CONSULTER,
        PERMISSION_PRODUITS_SUPPRIMER,
        PERMISSION_COMMANDES_CREER,
        PERMISSION_COMMANDES_VALIDER,
        PERMISSION_COMMANDES_CONSULTER,
        PERMISSION_LIVRAISONS_GERER,
        PERMISSION_SAV_TRAITER,
        PERMISSION_SAV_CREER,
        PERMISSION_RETOURS_TRAITER,
        PERMISSION_UTILISATEURS_GERER,
        PERMISSION_ROLES_GERER,
        PERMISSION_STATISTIQUES_GLOBALES,
        PERMISSION_STATISTIQUES_PERIMETRE,
        PERMISSION_GARANTIX_GERER,
        PERMISSION_GARANTIX_SOUSCRIRE,
        PERMISSION_TUTORIELS_GERER,
        PERMISSION_PRIVILEGES_GERER,
        PERMISSION_ASSISTANCE_GERER,
        PERMISSION_RECLAMATIONS_GERER,
        PERMISSION_CLIENTS_CREATION_RAPIDE,
        PERMISSION_COMMANDES_TRAITER,
        PERMISSION_FOURNISSEURS_CONSULTER,
        PERMISSION_PRODUITS_BOOSTER,
        PERMISSION_MESSAGES_PRODUIT_GERER,
        PERMISSION_MESSAGES_COMMANDE_GERER,
        PERMISSION_LIVRAISONS_ASSIGNER,
        PERMISSION_FOURNISSEURS_PORTEFEUILLE_GERER,
        PERMISSION_FOURNISSEURS_COMMISSION_GERER,
        PERMISSION_PRODUITS_GERER_STOCK,
        PERMISSION_COMMANDES_CHANGER_STATUT,
        PERMISSION_COMMERCIAUX_CONSULTER,
        PERMISSION_COMMERCIAUX_GERER,
        PERMISSION_REPONSES_RAPIDES_GERER,
        PERMISSION_PARTENAIRES_GERER,
    ];

    private const ROLES = [
        ROLE_FOURNISSEUR => [
            PERMISSION_PRODUITS_CREER, PERMISSION_PRODUITS_MODIFIER, PERMISSION_PRODUITS_CONSULTER,
            PERMISSION_RETOURS_TRAITER, PERMISSION_STATISTIQUES_PERIMETRE,
            PERMISSION_MESSAGES_PRODUIT_GERER, PERMISSION_MESSAGES_COMMANDE_GERER,
            PERMISSION_PRODUITS_GERER_STOCK,
            // Menu ☰ "Supprimer" (app Fournisseur) — voir ProduitPolicy::delete(),
            // scopé à ses propres produits (jamais ceux d'un autre fournisseur).
            PERMISSION_PRODUITS_SUPPRIMER,
        ],
        ROLE_COMMERCIAL => [
            PERMISSION_PRODUITS_CONSULTER, PERMISSION_COMMANDES_CREER, PERMISSION_COMMANDES_CONSULTER,
            PERMISSION_STATISTIQUES_PERIMETRE, PERMISSION_CLIENTS_CREATION_RAPIDE,
            PERMISSION_MESSAGES_PRODUIT_GERER, PERMISSION_MESSAGES_COMMANDE_GERER,
            // Périmètre réduit à 3 statuts (en_attente/reportee/annulee) et à
            // ses propres commandes — appliqué dans CommandeController::
            // changerStatut(), cette permission seule ne suffit pas à le
            // distinguer du Coordinateur (retour de test réel, app Commercial).
            PERMISSION_COMMANDES_CHANGER_STATUT,
        ],
        ROLE_COORDINATEUR => [
            PERMISSION_PRODUITS_VALIDER, PERMISSION_PRODUITS_CONSULTER, PERMISSION_COMMANDES_VALIDER,
            PERMISSION_COMMANDES_CONSULTER, PERMISSION_STATISTIQUES_PERIMETRE,
            PERMISSION_CLIENTS_CREATION_RAPIDE, PERMISSION_COMMANDES_CREER, PERMISSION_COMMANDES_TRAITER,
            PERMISSION_FOURNISSEURS_CONSULTER, PERMISSION_PRODUITS_BOOSTER,
            PERMISSION_MESSAGES_PRODUIT_GERER, PERMISSION_MESSAGES_COMMANDE_GERER, PERMISSION_LIVRAISONS_ASSIGNER,
            PERMISSION_FOURNISSEURS_PORTEFEUILLE_GERER, PERMISSION_PRODUITS_GERER_STOCK,
            PERMISSION_COMMANDES_CHANGER_STATUT, PERMISSION_PRODUITS_SUPPRIMER, PERMISSION_PRODUITS_CREER,
            PERMISSION_COMMERCIAUX_CONSULTER, PERMISSION_COMMERCIAUX_GERER, PERMISSION_RECLAMATIONS_GERER,
            // "SAV / Dépannages" (Compte, app Coordinateur) — planifier un
            // rendez-vous et enregistrer une intervention, comme le
            // technicien de maintenance (voir routes/api.php, groupe "sav").
            PERMISSION_SAV_TRAITER,
        ],
        ROLE_CLIENT => [
            PERMISSION_PRODUITS_CONSULTER, PERMISSION_COMMANDES_CREER, PERMISSION_COMMANDES_CONSULTER, PERMISSION_SAV_CREER,
            PERMISSION_GARANTIX_SOUSCRIRE,
        ],
        ROLE_LIVREUR => [
            PERMISSION_COMMANDES_CONSULTER, PERMISSION_LIVRAISONS_GERER, PERMISSION_STATISTIQUES_PERIMETRE,
        ],
        ROLE_TECHNICIEN_MAINTENANCE => [
            PERMISSION_SAV_TRAITER,
        ],
        // Espace Partenaire : cloisonné par rôle + propriété (routes "partenaire/…"),
        // aucune permission transverse — il ne voit jamais le circuit Ordi'Space.
        ROLE_PARTENAIRE => [],
        // Apporteur d'affaire (app Revendeur) : Boutique cloisonnée par rôle (roles_apporteurs_affaire()).
        ROLE_REVENDEUR => [],
        // Recruteur (système QR Commerces) : routes "recruteur/…" cloisonnées par rôle.
        ROLE_RECRUTEUR => [],
        ROLE_ADMINISTRATEUR => null, // reçoit toutes les permissions, voir plus bas.
    ];

    public function run(): void
    {
        foreach (self::PERMISSIONS as $permission) {
            Permission::findOrCreate($permission, 'web');
        }

        foreach (self::ROLES as $roleName => $permissions) {
            $role = Role::findOrCreate($roleName, 'web');
            $role->syncPermissions($permissions ?? self::PERMISSIONS);
        }
    }
}
