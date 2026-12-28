<?php

namespace App\Mcp\Support;

use App\Models\User;
use Laravel\Mcp\Response;

/**
 * Écrans de l'admin lisibles par Claude (stock et comptabilité) : chaque écran
 * renvoie exactement les données de la page correspondante de l'admin.
 * « {id} » dans le chemin : l'écran a besoin du paramètre id.
 */
final class EcransConsultation
{
    public const STOCK = [
        'tableau_de_bord' => ['admin/stock/tableau-de-bord', 'Accueil du stock : valeur, unités, alertes, derniers mouvements.'],
        'statistiques' => ['admin/stock/statistiques', 'Ventes, marges par circuit, dettes fournisseurs, ruptures, produits dormants, pertes.'],
        'produits' => ['admin/stock/produits', 'Fiches produits du stock (filtres : q, lieu_id, statut…).'],
        'produit' => ['admin/stock/produits/{id}', "Une fiche produit du stock et ses appareils (id = fiche)."],
        'gestion_accueil' => ['admin/stock/gestion/accueil', 'Notre stock : compteurs, défauts, pertes, échanges.'],
        'gestion_produits' => ['admin/stock/gestion/produits', 'Notre stock par produit (numéros, défectueux, perdus).'],
        'gestion_produit' => ['admin/stock/gestion/produits/{id}', "Fiche « notre stock » d'un produit (id = fiche)."],
        'unite' => ['admin/stock/unites/{id}', "Un appareil (unité) et tout son historique."],
        'recherche_numero' => ['admin/stock/unites/recherche', 'Trouver un appareil par son numéro (filtre : code).'],
        'entrees' => ['admin/stock/entrees', 'Entrées de stock (filtre : statut = brouillon, a_valider, validee, refusee).'],
        'entree' => ['admin/stock/entrees/{id}', "Détail d'une entrée de stock."],
        'transferts' => ['admin/stock/transferts', 'Transferts entre lieux.'],
        'transfert' => ['admin/stock/transferts/{id}', "Détail d'un transfert."],
        'sorties' => ['admin/stock/sorties', 'Sorties de stock pour les commandes (préparation, livreur, livrée, échec).'],
        'sortie' => ['admin/stock/sorties/{id}', "Détail d'une sortie."],
        'sous_traitance' => ['admin/stock/sous-traitance', 'Commandes en sous-traitance chez les fournisseurs.'],
        'colis' => ['admin/stock/colis', 'Colis livrés et leur marge réelle.'],
        'declarations' => ['admin/stock/declarations', 'Déclarations des gestionnaires à valider (défauts, pertes, écarts).'],
        'inventaires' => ['admin/stock/inventaires', 'Inventaires.'],
        'journal' => ['admin/stock/journal', 'Journal de tous les mouvements du stock.'],
        'options' => ['admin/stock/options', 'Référentiels : lieux, catégories, fournisseurs, livreurs (identifiants pour les actions).'],
    ];

    public const COMPTABILITE = [
        'synthese' => ['admin/comptabilite/synthese', "Synthèse : chiffre d'affaires, marge, bénéfice, trésorerie, évolution sur 12 mois, dettes et créances."],
        'ventes' => ['admin/comptabilite/ventes', 'Bénéfice vente par vente (filtres : q, filtre = non_encaissees/sans_cout/perte, tri).'],
        'journal' => ['admin/comptabilite/journal', 'Journal de toutes les écritures (entrées et sorties d’argent).'],
        'tresorerie' => ['admin/comptabilite/tresorerie', 'Trésorerie : encaissements, décaissements, soldes.'],
        'engagements' => ['admin/comptabilite/engagements', "Dettes et créances d'aujourd'hui, détaillées par tiers."],
        'commissions' => ['admin/comptabilite/commissions', 'Commissions (commerciaux, points relais, livreurs) de la période.'],
        'dettes_stock' => ['admin/comptabilite/dettes-stock', 'Dettes fournisseurs du stock (filtre : statut = due ou payee).'],
        'a_payer' => ['admin/comptabilite/a-payer', 'Tout ce qui reste à payer : parts (relais, livreurs), charges, sommes à payer, portefeuilles.'],
        'accueil' => ['admin/comptabilite/accueil', 'Accueil de la comptabilité : argent disponible, sécurisé, à payer.'],
        'operations' => ['admin/comptabilite/operations', "Opérations d'argent saisies (dépenses, apports…)."],
        'charges' => ['admin/comptabilite/charges', 'Charges fixes et leurs paiements.'],
        'investissements' => ['admin/comptabilite/investissements', 'Investissements.'],
        'reglages' => ['admin/comptabilite/reglages', "Réglages : comptes d'argent, catégories de dépenses."],
    ];

    /** Lit un écran : `date_debut` / `date_fin` (AAAA-MM-JJ) et les filtres sont passés tels quels. */
    public static function lire(User $user, array $ecrans, string $ecran, ?int $id, array $filtres): Response
    {
        [$chemin] = $ecrans[$ecran];
        if (str_contains($chemin, '{id}')) {
            if (! $id) {
                return Response::error("L'écran « {$ecran} » demande le paramètre id.");
            }
            $chemin = str_replace('{id}', (string) $id, $chemin);
        }

        $r = AppelInterne::executer($user, 'GET', $chemin, array_filter($filtres, fn ($v) => $v !== null && $v !== ''));

        return $r['statut'] < 300
            ? Response::json(['ecran' => $ecran, 'devise' => 'FCFA', 'donnees' => $r['corps']['data'] ?? $r['corps'], 'meta' => $r['corps']['meta'] ?? null])
            : Response::error($r['corps']['error']['message'] ?? $r['corps']['message'] ?? "Écran indisponible ({$r['statut']}).");
    }
}
