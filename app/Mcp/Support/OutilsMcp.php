<?php

namespace App\Mcp\Support;

use App\Models\Commande;
use App\Services\PerformanceCommerciaux;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;

/**
 * Utilitaires partagés par les outils du serveur MCP (lecture seule) :
 * périodes, montants, et forme compacte d'une commande.
 */
final class OutilsMcp
{
    public const PERIODES = ['aujourd_hui', 'semaine', 'mois', 'mois_dernier', '30j', 'trimestre', 'annee', 'tout'];

    public const STATUTS_COMMANDE = [
        STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_EN_LIVRAISON,
        STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE, STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_CLIENT_INJOIGNABLE,
        STATUT_COMMANDE_NUMERO_INCORRECT,
    ];

    public static function schemaPeriode(JsonSchema $schema, string $defaut = 'mois'): Type
    {
        return $schema->string()->enum(self::PERIODES)->default($defaut)
            ->description("Période : aujourd_hui, semaine (en cours), mois (en cours), mois_dernier, 30j (glissants), trimestre (3 derniers mois), annee (en cours) ou tout. Défaut : {$defaut}.");
    }

    /** @return array{0: ?CarbonImmutable, 1: CarbonImmutable, 2: string} début, fin, libellé */
    public static function bornes(?string $periode, string $defaut = 'mois'): array
    {
        $periode = in_array($periode, self::PERIODES, true) ? $periode : $defaut;

        if ($periode === 'aujourd_hui') {
            return [CarbonImmutable::now()->startOfDay(), CarbonImmutable::now()->endOfDay(), $periode];
        }

        ['debut' => $debut, 'fin' => $fin] = PerformanceCommerciaux::bornes($periode);

        return [$debut, $fin, $periode];
    }

    public static function descriptionPeriode(?CarbonImmutable $debut, CarbonImmutable $fin, string $cle): array
    {
        return ['cle' => $cle, 'du' => $debut?->toDateString(), 'au' => $fin->toDateString(), 'devise' => 'FCFA'];
    }

    public static function montant(mixed $valeur): float
    {
        return round((float) $valeur, 2);
    }

    public static function nom(?object $user): ?string
    {
        if (! $user) {
            return null;
        }

        return trim(($user->prenom ? $user->prenom.' ' : '').$user->nom);
    }

    /** Forme compacte d'une commande pour les listes (relations client.user, commercial.user, lignes.produit chargées). */
    public static function commandeResume(Commande $commande): array
    {
        return [
            'id' => $commande->id,
            'date' => $commande->date_commande?->toDateTimeString(),
            'statut' => $commande->statut_commande,
            'montant_total' => self::montant($commande->montant_total),
            'client' => self::nom($commande->client?->user),
            'commercial' => self::nom($commande->commercial?->user),
            'produits' => $commande->lignes->map(fn ($l) => trim(($l->quantite > 1 ? $l->quantite.' × ' : '').($l->produit?->nom_produit ?? 'Produit supprimé')))->values(),
        ];
    }
}
