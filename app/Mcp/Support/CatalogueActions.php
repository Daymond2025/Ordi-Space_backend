<?php

namespace App\Mcp\Support;

/**
 * Actions que Claude peut effectuer par le serveur MCP, module par module.
 * Chaque action appelle la route de l'API admin correspondante (AppelInterne) :
 * mêmes validations, mêmes règles et mêmes traces que l'écran de l'admin.
 * Un jeton n'ouvre que les modules que le super-admin lui a confiés
 * (JetonMcp::modules_actions). `confirmation` : l'action déplace de l'argent ou
 * efface quelque chose — Claude doit d'abord la décrire et obtenir l'accord.
 *
 * Paramètres : nom => [type, obligatoire, description]. Les paramètres cités
 * dans le chemin ({…}) servent à le construire et ne sont pas envoyés.
 */
final class CatalogueActions
{
    public const MODULES = [
        'stock' => 'Gestion de stock',
        'comptabilite' => 'Comptabilité',
        'fournisseurs' => 'Paiement des fournisseurs',
        'commandes' => 'Commandes',
        'retraits' => 'Retraits (commerciaux, apporteurs)',
    ];

    /** @return array<string, array{module: string, methode: string, chemin: string, description: string, confirmation: bool, parametres: array<string, array{0: string, 1: bool, 2: string}>}> */
    public static function toutes(): array
    {
        $unites = ['unites' => ['array<int>', false, 'Identifiants des appareils (unités) concernés, pour les produits suivis par numéro.'], 'quantite' => ['integer', false, 'Quantité, pour les produits sans numéro (défaut 1).']];

        return [
            // ------------------------------------------------------------ stock
            'stock_valider_entree' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/entrees/{entree_id}/valider', 'confirmation' => true,
                'description' => "Valider une entrée de stock en attente : les appareils sont publiés et, pour un achat, la dette fournisseur est créée.",
                'parametres' => ['entree_id' => ['integer', true, "Numéro de l'entrée (voir consulter_stock, écran entrees)."]],
            ],
            'stock_refuser_entree' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/entrees/{entree_id}/refuser', 'confirmation' => false,
                'description' => "Refuser une entrée de stock en attente, avec la raison.",
                'parametres' => ['entree_id' => ['integer', true, "Numéro de l'entrée."], 'motif' => ['string', true, 'Raison du refus (5 caractères minimum).']],
            ],
            'stock_creer_transfert' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/transferts', 'confirmation' => false,
                'description' => "Transférer des appareils d'un lieu de stock à un autre.",
                'parametres' => [
                    'lieu_depart_id' => ['integer', true, 'Lieu de départ (voir consulter_stock, écran options).'],
                    'lieu_arrivee_id' => ['integer', true, "Lieu d'arrivée, différent du départ."],
                    'motif' => ['string', true, 'reapprovisionnement, commande_client, equilibrage ou retour_entrepot.'],
                    'transporte_par' => ['string', true, 'Qui transporte.'],
                    'cout_transport' => ['number', false, 'Coût du transport en FCFA.'],
                    'unites' => ['array<int>', false, 'Appareils (unités) à transférer.'],
                    'quantites' => ['object', false, 'Produits sans numéro : { stock_produit_id: quantité }.'],
                ],
            ],
            'stock_declarer_defectueux' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/gestion/produits/{produit_id}/defectueux', 'confirmation' => false,
                'description' => 'Déclarer des appareils défectueux (ils sortent du stock vendable).',
                'parametres' => ['produit_id' => ['integer', true, 'Fiche produit du stock.'], ...$unites, 'motif' => ['string', true, 'Le défaut constaté.']],
            ],
            'stock_remettre_en_stock' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/gestion/produits/{produit_id}/remettre', 'confirmation' => false,
                'description' => 'Remettre en stock vendable des appareils déclarés défectueux (réparés).',
                'parametres' => ['produit_id' => ['integer', true, 'Fiche produit du stock.'], ...$unites],
            ],
            'stock_declarer_perte' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/gestion/produits/{produit_id}/perte', 'confirmation' => true,
                'description' => 'Déclarer des appareils perdus ou volés (sortie définitive, perte en comptabilité).',
                'parametres' => [
                    'produit_id' => ['integer', true, 'Fiche produit du stock.'], ...$unites,
                    'motif' => ['string', true, 'Circonstances de la perte.'],
                    'source' => ['string', false, 'depot (défaut) ou defectueux.'],
                ],
            ],
            'stock_ajouter_numeros' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/gestion/produits/{produit_id}/numeros', 'confirmation' => false,
                'description' => 'Ajouter des numéros de série à une fiche produit du stock.',
                'parametres' => ['produit_id' => ['integer', true, 'Fiche produit du stock.'], 'numeros' => ['array<string>', true, 'Numéros de série (500 maximum).'], 'prix_fournisseur' => ['number', false, 'Prix fournisseur unitaire en FCFA.']],
            ],
            'stock_valider_declaration' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/declarations/{declaration_id}/valider', 'confirmation' => false,
                'description' => "Valider une déclaration d'un gestionnaire (défaut, perte, écart d'inventaire).",
                'parametres' => ['declaration_id' => ['integer', true, 'Numéro de la déclaration.']],
            ],
            'stock_refuser_declaration' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/declarations/{declaration_id}/refuser', 'confirmation' => false,
                'description' => "Refuser une déclaration d'un gestionnaire, avec la raison.",
                'parametres' => ['declaration_id' => ['integer', true, 'Numéro de la déclaration.'], 'motif' => ['string', true, 'Raison du refus (5 caractères minimum).']],
            ],
            'stock_remettre_au_livreur' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/sorties/{sortie_id}/remettre', 'confirmation' => false,
                'description' => 'Remettre une sortie de stock préparée au livreur.',
                'parametres' => [
                    'sortie_id' => ['integer', true, 'Numéro de la sortie (voir consulter_stock, écran sorties).'],
                    'livreur_id' => ['integer', true, 'Identifiant du livreur.'],
                    'cout_livreur' => ['number', true, 'Coût réel demandé par le livreur, en FCFA.'],
                    'frais_client' => ['number', false, 'Frais de livraison payés par le client, en FCFA.'],
                ],
            ],
            'stock_sortie_livree' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/sorties/{sortie_id}/livree', 'confirmation' => true,
                'description' => 'Marquer livrée une sortie de stock qui est chez le livreur (la commande passe « livrée et payée »).',
                'parametres' => ['sortie_id' => ['integer', true, 'Numéro de la sortie.']],
            ],
            'stock_sortie_echec' => [
                'module' => 'stock', 'methode' => 'POST', 'chemin' => 'admin/stock/sorties/{sortie_id}/echec', 'confirmation' => false,
                'description' => "Déclarer l'échec d'une livraison d'une sortie de stock.",
                'parametres' => [
                    'sortie_id' => ['integer', true, 'Numéro de la sortie.'],
                    'motif' => ['string', true, 'client_absent, client_refuse, adresse_introuvable ou autre.'],
                    'cout_course' => ['number', true, 'Coût de la course non payée en FCFA (0 si aucun).'],
                ],
            ],

            // ----------------------------------------------------- comptabilité
            'compta_enregistrer_operation' => [
                'module' => 'comptabilite', 'methode' => 'POST', 'chemin' => 'admin/comptabilite/operations', 'confirmation' => true,
                'description' => "Enregistrer une opération d'argent : dépense, apport (argent ajouté), montant sécurisé/libéré ou ajustement de caisse.",
                'parametres' => [
                    'nature' => ['string', true, 'depense, apport, securise ou ajustement.'],
                    'montant' => ['number', true, 'Montant en FCFA (> 0).'],
                    'date_operation' => ['string', true, 'Date AAAA-MM-JJ.'],
                    'libelle' => ['string', false, 'Libellé (ex. « Achat de cartons »).'],
                    'type' => ['string', false, 'Catégorie de dépense (voir consulter_comptabilite, écran reglages).'],
                    'sens' => ['integer', false, 'securise/ajustement : -1 retire de la caisse (défaut), 1 y remet.'],
                    'compte_id' => ['integer', false, "Compte d'argent utilisé (caisse, Wave…)."],
                    'auteur' => ['string', false, "Qui a fait l'opération."],
                    'note' => ['string', false, 'Note libre.'],
                ],
            ],
            'compta_supprimer_operation' => [
                'module' => 'comptabilite', 'methode' => 'DELETE', 'chemin' => 'admin/comptabilite/operations/{operation_id}', 'confirmation' => true,
                'description' => "Supprimer une opération d'argent saisie par erreur.",
                'parametres' => ['operation_id' => ['integer', true, "Numéro de l'opération (voir consulter_comptabilite, écran operations)."]],
            ],
            'compta_ajouter_charge_fixe' => [
                'module' => 'comptabilite', 'methode' => 'POST', 'chemin' => 'admin/comptabilite/charges', 'confirmation' => false,
                'description' => 'Ajouter une charge fixe mensuelle (loyer, salaire, abonnement…).',
                'parametres' => [
                    'libelle' => ['string', true, 'Nom de la charge.'],
                    'montant' => ['number', true, 'Montant mensuel en FCFA.'],
                    'debut' => ['string', true, 'Date de début AAAA-MM-JJ.'],
                    'fin' => ['string', false, 'Date de fin AAAA-MM-JJ.'],
                    'type' => ['string', false, 'Catégorie.'],
                    'beneficiaire' => ['string', false, 'Qui est payé.'],
                    'jour_paiement' => ['integer', false, 'Jour du mois (1 à 31).'],
                    'salaire' => ['boolean', false, "Vrai s'il s'agit d'un salaire."],
                ],
            ],
            'compta_payer_charge' => [
                'module' => 'comptabilite', 'methode' => 'POST', 'chemin' => 'admin/comptabilite/charges/{charge_id}/payer', 'confirmation' => true,
                'description' => "Payer une charge fixe pour un mois (ou verser une avance sur salaire).",
                'parametres' => [
                    'charge_id' => ['integer', true, 'Numéro de la charge (voir consulter_comptabilite, écran charges ou a_payer).'],
                    'periode' => ['string', true, 'Mois payé, AAAA-MM.'],
                    'avance' => ['boolean', false, 'Vrai pour une avance (montant alors obligatoire).'],
                    'montant' => ['number', false, 'Montant si différent du reste à payer.'],
                    'compte_id' => ['integer', false, "Compte d'argent utilisé."],
                    'date_operation' => ['string', false, 'Date AAAA-MM-JJ.'],
                    'note' => ['string', false, 'Note libre.'],
                ],
            ],
            'compta_ajouter_somme_a_payer' => [
                'module' => 'comptabilite', 'methode' => 'POST', 'chemin' => 'admin/comptabilite/dettes', 'confirmation' => false,
                'description' => "Ajouter une somme qu'Ordi'Space doit encore payer (facture, prêt…).",
                'parametres' => [
                    'libelle' => ['string', true, 'Objet de la somme.'],
                    'montant' => ['number', true, 'Montant en FCFA.'],
                    'date_dette' => ['string', true, 'Date AAAA-MM-JJ.'],
                    'echeance' => ['string', false, 'Date limite AAAA-MM-JJ.'],
                    'beneficiaire' => ['string', false, 'À qui.'],
                    'type' => ['string', false, 'Catégorie.'],
                    'note' => ['string', false, 'Note libre.'],
                ],
            ],
            'compta_marquer_paye' => [
                'module' => 'comptabilite', 'methode' => 'POST', 'chemin' => 'admin/comptabilite/a-payer/marquer', 'confirmation' => true,
                'description' => "Marquer payées des parts dues (commissions des points relais, courses des livreurs) ou une somme à payer (dette_id + montant). Voir consulter_comptabilite, écran a_payer.",
                'parametres' => [
                    'parts' => ['array<object>', false, 'Parts : [{ commande_id, objet (commission_relais ou livraison), montant, beneficiaire }].'],
                    'dette_id' => ['integer', false, 'Somme à payer réglée.'],
                    'montant' => ['number', false, 'Montant versé (obligatoire avec dette_id).'],
                    'compte_id' => ['integer', false, "Compte d'argent utilisé."],
                    'deja_garde' => ['boolean', false, 'Vrai si le bénéficiaire a déjà gardé sa part sur l’argent encaissé.'],
                    'date_operation' => ['string', false, 'Date AAAA-MM-JJ.'],
                ],
            ],
            'compta_regler_dettes_stock' => [
                'module' => 'comptabilite', 'methode' => 'POST', 'chemin' => 'admin/comptabilite/dettes-stock/regler', 'confirmation' => true,
                'description' => 'Régler des dettes fournisseurs du stock (achats, dépôt-vente, sous-traitance). Voir consulter_comptabilite, écran dettes_stock.',
                'parametres' => [
                    'dette_ids' => ['array<int>', true, 'Dettes réglées.'],
                    'mode_paiement' => ['string', true, 'Espèces, Wave, Orange Money, MTN Money, Moov Money, Virement ou Chèque.'],
                    'reference_paiement' => ['string', false, 'Référence du paiement.'],
                    'date_paiement' => ['string', false, 'Date AAAA-MM-JJ (aujourd’hui par défaut).'],
                ],
            ],

            // ----------------------------------------------------- fournisseurs
            'fournisseur_montant_du' => [
                'module' => 'fournisseurs', 'methode' => 'GET', 'chemin' => 'fournisseurs/{fournisseur_id}/a-payer', 'confirmation' => false,
                'description' => "Ce qu'Ordi'Space doit à un fournisseur : portefeuille (ventes à reverser) et dettes du stock.",
                'parametres' => ['fournisseur_id' => ['integer', true, 'Identifiant du fournisseur (voir lister_fournisseurs).']],
            ],
            'fournisseur_payer' => [
                'module' => 'fournisseurs', 'methode' => 'POST', 'chemin' => 'fournisseurs/{fournisseur_id}/payer', 'confirmation' => true,
                'description' => "Payer tout ce qui est dû à un fournisseur (portefeuille + dettes du stock) en une fois ; le paiement entre dans la trésorerie.",
                'parametres' => [
                    'fournisseur_id' => ['integer', true, 'Identifiant du fournisseur.'],
                    'mode_paiement' => ['string', true, 'Espèces, Wave, Orange Money, MTN Money, Moov Money, Virement ou Chèque.'],
                    'reference_paiement' => ['string', false, 'Référence du paiement (obligatoire en pratique sauf espèces).'],
                    'date_paiement' => ['string', false, 'Date AAAA-MM-JJ.'],
                ],
            ],

            // -------------------------------------------------------- commandes
            'commande_changer_statut' => [
                'module' => 'commandes', 'methode' => 'PATCH', 'chemin' => 'admin/commandes/{commande_id}/statut', 'confirmation' => true,
                'description' => "Changer le statut d'une commande (confirmer, préparer, envoyer en livraison, livrée et payée, annuler, reporter…). Mêmes effets que depuis la fiche de la commande (stock, commissions, notifications).",
                'parametres' => [
                    'commande_id' => ['integer', true, 'Numéro de la commande.'],
                    'statut_commande' => ['string', true, 'en_attente, validee (confirmée), en_preparation, en_livraison, livree, annulee, reportee, client_injoignable ou numero_incorrect.'],
                    'livreur_id' => ['integer', false, 'Obligatoire pour en_livraison.'],
                    'motif' => ['string', false, 'Raison (annulation, report…).'],
                    'date_report' => ['string', false, 'Pour reportee : nouvelle date AAAA-MM-JJ HH:MM.'],
                ],
            ],

            // --------------------------------------------------------- retraits
            'retrait_valider' => [
                'module' => 'retraits', 'methode' => 'POST', 'chemin' => 'admin/retraits/{retrait_id}/valider', 'confirmation' => true,
                'description' => "Valider une demande de retrait après avoir envoyé l'argent (Mobile Money).",
                'parametres' => ['retrait_id' => ['integer', true, 'Numéro de la demande (voir lister_retraits).'], 'reference' => ['string', true, 'Référence du transfert.']],
            ],
            'retrait_refuser' => [
                'module' => 'retraits', 'methode' => 'POST', 'chemin' => 'admin/retraits/{retrait_id}/refuser', 'confirmation' => false,
                'description' => 'Refuser une demande de retrait, avec la raison.',
                'parametres' => ['retrait_id' => ['integer', true, 'Numéro de la demande.'], 'remarque' => ['string', true, 'Raison du refus.']],
            ],
        ];
    }

    /** Actions des modules confiés au jeton. */
    public static function pour(array $modules): array
    {
        return array_filter(self::toutes(), fn ($a) => in_array($a['module'], $modules, true));
    }
}
