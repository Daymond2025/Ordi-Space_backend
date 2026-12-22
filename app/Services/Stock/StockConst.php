<?php

namespace App\Services\Stock;

use App\Models\Parametre;

/** Constantes et réglages du module Stock. */
final class StockConst
{
    // Lieux
    public const LIEU_ENTREPOT = 'entrepot';
    public const LIEU_POINT_RELAIS = 'point_relais';

    // Types de transaction
    public const ACHAT_VENTE = 'achat_vente';
    public const DEPOT_VENTE = 'depot_vente';
    public const SOUS_TRAITANCE = 'sous_traitance';
    public const TYPES_TRANSACTION = [self::ACHAT_VENTE, self::DEPOT_VENTE, self::SOUS_TRAITANCE];

    // Statuts d'une unité
    public const U_EN_STOCK = 'en_stock';
    public const U_RESERVE = 'reserve';
    public const U_EN_TRANSIT = 'en_transit';
    public const U_CHEZ_LIVREUR = 'chez_livreur';
    public const U_RETOUR_ATTENDU = 'retour_attendu'; // livraison échouée, pas encore re-scannée au lieu
    public const U_VENDU = 'vendu';
    public const U_SAV = 'sav';
    public const U_PERDU = 'perdu';
    public const U_RESTITUE = 'restitue';
    /** Statuts comptés « physiquement » dans un lieu. */
    public const U_PHYSIQUES = [self::U_EN_STOCK, self::U_RESERVE];
    /** Statuts encore propriété/garde d'Ordi'Space (valeur du stock). */
    public const U_EN_GARDE = [self::U_EN_STOCK, self::U_RESERVE, self::U_EN_TRANSIT, self::U_CHEZ_LIVREUR, self::U_RETOUR_ATTENDU, self::U_SAV];

    // Rôles du stock (le DG = super-admin)
    public const ROLE_DG = 'dg';
    public const ROLE_GESTIONNAIRE = 'gestionnaire';
    public const ROLE_COORDINATEUR = 'coordinateur';
    public const ROLE_RESPONSABLE_RELAIS = 'responsable_relais';
    public const ROLES_ATTRIBUABLES = [self::ROLE_GESTIONNAIRE, self::ROLE_COORDINATEUR, self::ROLE_RESPONSABLE_RELAIS];

    // Mouvements (liste fermée)
    public const M_ENTREE = 'entree';
    public const M_PUBLICATION = 'publication';
    public const M_TRANSFERT_DEPART = 'transfert_depart';
    public const M_TRANSFERT_RECEPTION = 'transfert_reception';
    public const M_RESERVATION = 'reservation';
    public const M_LIBERATION = 'liberation';
    public const M_CHANGEMENT_LIEU = 'changement_lieu';
    public const M_SORTIE_VENTE = 'sortie_vente';
    public const M_LIVRAISON = 'livraison';
    public const M_ECHEC_LIVRAISON = 'echec_livraison';
    public const M_RETOUR = 'retour';
    public const M_RETOUR_CLIENT = 'retour_client';
    public const M_RESTITUTION = 'restitution';
    public const M_CASSE = 'casse';
    public const M_PERTE = 'perte';
    public const M_VOL = 'vol';
    public const M_CORRECTION_PLUS = 'correction_plus';
    public const M_CORRECTION_MOINS = 'correction_moins';
    public const M_SAV = 'sav';

    public const TYPES_DECLARATION = ['casse', 'perte', 'vol', 'correction_plus', 'correction_moins', 'restitution'];
    public const MOTIFS_TRANSFERT = ['reapprovisionnement', 'commande_client', 'equilibrage', 'retour_entrepot'];
    public const CONTROLES_SORTIE = ['teste', 'chargeur', 'logiciels', 'emballage'];
    public const MOTIFS_ECHEC = ['client_absent', 'client_refuse', 'adresse_introuvable', 'autre'];

    // Circuits (du plus au moins rentable)
    public const CIRCUITS = ['direct_entrepot', 'direct_relais', 'commercial_entrepot', 'commercial_relais', 'sous_traitance'];

    /** Réglages modifiables (Paramètres → Seuils et délais / Commissions), avec leur valeur par défaut. */
    public const REGLAGES = [
        'stock_marge_faible_pct' => 5,
        'stock_delai_preparation_min' => 30,
        'stock_delai_reception_h' => 24,
        'stock_duree_dormant_j' => 60,
        'stock_duree_reservation_h' => 24,
        'stock_commission_independant' => 2500,
        'stock_commission_interne' => 1000,
    ];

    public static function reglage(string $cle): float
    {
        // Une seule requête par requête HTTP, même appelé pour chaque ligne de commande.
        $tous = once(fn () => Parametre::whereIn('cle', array_keys(self::REGLAGES))->pluck('valeur', 'cle')->all());
        $valeur = $tous[$cle] ?? null;

        return $valeur !== null && is_numeric($valeur) ? (float) $valeur : (float) (self::REGLAGES[$cle] ?? 0);
    }

    public static function reglages(): array
    {
        return collect(self::REGLAGES)->mapWithKeys(fn ($defaut, $cle) => [$cle => self::reglage($cle)])->all();
    }

    /** Code scanné ou saisi : majuscules, sans espaces ni tirets parasites autour. */
    public static function normaliserCode(?string $code): string
    {
        return strtoupper(preg_replace('/\s+/', '', trim((string) $code)));
    }

    /** Catégories dont les produits sont obligatoirement suivis par n° de série. */
    public static function categorieImposeSerie(?string $nomCategorie): bool
    {
        return (bool) preg_match('/ordinateur|portable|laptop|desktop|tablette|pc\b|macbook|imprimante/i', (string) $nomCategorie);
    }
}
