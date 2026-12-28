<?php

namespace App\Mcp\Servers;

use App\Mcp\Tools\CatalogueProduits;
use App\Mcp\Tools\Comptabilite;
use App\Mcp\Tools\ConsulterComptabilite;
use App\Mcp\Tools\ConsulterStock;
use App\Mcp\Tools\ExecuterAction;
use App\Mcp\Tools\ListerActions;
use App\Mcp\Tools\DetailCommande;
use App\Mcp\Tools\ListerCommandes;
use App\Mcp\Tools\ListerFournisseurs;
use App\Mcp\Tools\ListerRetraits;
use App\Mcp\Tools\PerformanceCommerciauxOutil;
use App\Mcp\Tools\RechercherClients;
use App\Mcp\Tools\ResumeActivite;
use App\Mcp\Tools\ResumeRecruteurs;
use Laravel\Mcp\Server;
use Laravel\Mcp\Server\Attributes\Instructions;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Version;

/**
 * Serveur MCP de l'administration Ordi'Space (connecteur Claude du PDG).
 * Lecture de tout ; actions (executer_action) seulement dans les modules que
 * le super-admin a confiés au jeton. Toute autre écriture est annulée par
 * AuthentifierJetonMcp, et chaque action est inscrite au journal de l'admin.
 */
#[Name("Ordi'Space Admin")]
#[Version('1.0.0')]
#[Instructions(<<<'TXT'
Données de la plateforme Ordi'Space (vente d'ordinateurs, téléphones et accessoires en Côte d'Ivoire).
Montants en FCFA. Une « vente » est une commande validée, en préparation, en livraison ou livrée.
Commence par resume_activite pour un point général, comptabilite pour l'argent (encaissements, fournisseurs, commissions, retraits),
lister_commandes puis detail_commande pour les commandes, performance_commerciaux pour le classement des commerciaux.
consulter_stock et consulter_comptabilite lisent n'importe quel écran de la gestion de stock et de la comptabilité (mêmes chiffres que l'admin).
Si lister_actions et executer_action sont disponibles, tu peux aussi agir dans les modules confiés à ce connecteur :
appelle lister_actions, vérifie les identifiants avec les outils de lecture, et pour toute action marquée demande_accord
décris-la précisément (montants, personnes, effets) et attends l'accord explicite du PDG avant de rappeler avec confirmer=true.
Ne lance jamais une action que le PDG n'a pas demandée. Après une action, résume ce qui a été fait.
Les périodes acceptées sont aujourd_hui, semaine, mois, mois_dernier, 30j, trimestre, annee et tout.
Réponds en français.
TXT)]
class OrdiSpaceAdminServer extends Server
{
    protected array $tools = [
        ResumeActivite::class,
        Comptabilite::class,
        ListerCommandes::class,
        DetailCommande::class,
        PerformanceCommerciauxOutil::class,
        ListerRetraits::class,
        RechercherClients::class,
        CatalogueProduits::class,
        ListerFournisseurs::class,
        ResumeRecruteurs::class,
        ConsulterStock::class,
        ConsulterComptabilite::class,
        // Présents seulement si le jeton a des modules confiés.
        ListerActions::class,
        ExecuterAction::class,
    ];

    protected array $resources = [];

    protected array $prompts = [];
}
