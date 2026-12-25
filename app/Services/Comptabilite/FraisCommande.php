<?php

namespace App\Services\Comptabilite;

use App\Models\Commande;
use App\Models\Comptabilite\CommandeFrais;
use App\Models\Comptabilite\ComptaTrace;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockSortie;

/**
 * Frais d'une commande confirmés par l'Admin avant « Livré et payé » (ou à
 * l'annulation) : bonus offerts, livraison payée par le client, part du
 * livreur, commission du point relais, frais mobile money, carton, montant
 * en plus. Pré-remplis par le système, toujours modifiables.
 */
class FraisCommande
{
    public const REGLES = [
        'frais' => ['nullable', 'array'],
        'frais.bonus' => ['nullable', 'array', 'max:20'],
        'frais.bonus.*.nom' => ['required', 'string', 'max:120'],
        'frais.bonus.*.cout' => ['required', 'numeric', 'min:0'],
        'frais.bonus.*.livraison_offerte' => ['nullable', 'boolean'],
        'frais.livraison_client' => ['nullable', 'numeric', 'min:0'],
        'frais.cout_livreur' => ['nullable', 'numeric', 'min:0'],
        'frais.commission_relais' => ['nullable', 'numeric', 'min:0'],
        'frais.frais_mobile_money' => ['nullable', 'numeric', 'min:0'],
        'frais.carton' => ['nullable', 'numeric', 'min:0'],
        'frais.montant_plus' => ['nullable', 'numeric', 'min:0'],
        'frais.perte_annulation' => ['nullable', 'numeric', 'min:0'],
        'frais.raison_annulation' => ['nullable', 'string', 'max:255'],
    ];

    /** Valeurs proposées par le système pour une commande. */
    public static function suggestions(Commande $commande): array
    {
        $frais = (float) $commande->frais_livraison;
        $coutLivreur = StockSortie::where('commande_id', $commande->id)->where('statut', 'livree')->whereNotNull('cout_livreur')->sum('cout_livreur');
        $bonus = collect(preg_split('/[,;\n+]+/u', (string) $commande->bonus_offerts))
            ->map(fn ($b) => trim($b))->filter()->values()
            ->map(fn ($b) => ['nom' => mb_substr($b, 0, 120), 'cout' => 0, 'livraison_offerte' => (bool) preg_match('/livraison/iu', $b)])->all();

        return [
            'bonus' => $bonus,
            'livraison_client' => $frais,
            'cout_livreur' => $coutLivreur > 0 ? (float) $coutLivreur : $frais,
            'commission_relais' => (float) StockColis::where('commande_id', $commande->id)->sum('commission_point_relais'),
            'frais_mobile_money' => 0.0,
            'carton' => 0.0,
            'montant_plus' => 0.0,
            'perte_annulation' => null,
            'raison_annulation' => null,
        ];
    }

    public static function lire(Commande $commande): array
    {
        $f = $commande->frais()->first();

        return [
            'commande_id' => $commande->id,
            'statut_commande' => $commande->statut_commande,
            'montant_total' => (float) $commande->montant_total,
            'montant_remise' => (float) $commande->montant_remise,
            'frais_livraison' => (float) $commande->frais_livraison,
            'bonus_offerts' => $commande->bonus_offerts,
            'mode_paiement' => $commande->paiement?->mode_paiement,
            'confirme' => $f !== null,
            'frais' => $f ? array_merge(self::suggestions($commande), array_intersect_key($f->toArray(), self::suggestions($commande))) : self::suggestions($commande),
            'suggestions' => self::suggestions($commande),
        ];
    }

    /** Enregistre (ou met à jour) les frais d'une commande, avec trace. */
    public static function enregistrer(Commande $commande, array $data): CommandeFrais
    {
        $f = CommandeFrais::firstOrNew(['commande_id' => $commande->id]);
        $avant = $f->exists ? self::total($f) : null;
        $champs = ['livraison_client', 'cout_livreur', 'commission_relais', 'frais_mobile_money', 'carton', 'montant_plus', 'perte_annulation', 'raison_annulation'];
        foreach ($champs as $c) {
            if (array_key_exists($c, $data)) {
                $f->{$c} = in_array($c, ['frais_mobile_money', 'carton', 'montant_plus'], true) ? (float) ($data[$c] ?? 0) : $data[$c];
            }
        }
        if (array_key_exists('bonus', $data)) {
            $f->bonus = collect($data['bonus'] ?? [])->map(fn ($b) => ['nom' => $b['nom'], 'cout' => (float) $b['cout'], 'livraison_offerte' => (bool) ($b['livraison_offerte'] ?? false)])->values()->all();
        }
        $f->confirme_par = auth()->id();
        $f->save();
        ComptaTrace::noter($avant === null ? 'creation' : 'modification', 'frais_commande', $commande->id, "Frais de la commande #{$commande->id}", $avant, self::total($f), $f->only(array_merge($champs, ['bonus'])));

        return $f;
    }

    private static function total(CommandeFrais $f): float
    {
        return round($f->coutBonus() + (float) $f->frais_mobile_money + (float) $f->carton + (float) ($f->perte_annulation ?? 0), 2);
    }
}
