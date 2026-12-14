<?php

namespace App\Mcp\Tools;

use App\Services\CommissionsCommerciauxRapport;
use App\Services\PerformanceCommerciaux;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('performance_commerciaux')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Classement et performance des commerciaux sur une période : score /100, rang, ventes, chiffre d'affaires, conversion, annulations, nouveaux clients, objectif et progression, statut (objectif atteint, en bonne voie, à surveiller, sous la performance, inactif), présence en ligne, et commissions (interne 1 000 F / indépendant 2 500 F par produit : générées, créditées, retirées, solde). Même calcul que la page Performance & classements de l'Admin.")]
class PerformanceCommerciauxOutil extends Tool
{
    public function handle(Request $request, PerformanceCommerciaux $performance, CommissionsCommerciauxRapport $commissions): Response
    {
        $data = $request->validate([
            'periode' => ['nullable', 'in:'.implode(',', PerformanceCommerciaux::PERIODES)],
            'categorie' => ['nullable', 'in:'.implode(',', CATEGORIES_COMMERCIAL)],
        ]);
        $periode = $data['periode'] ?? 'mois';

        $resultat = $performance->calculer($periode, $data['categorie'] ?? null);
        $parCommercial = collect($commissions->calculer($periode)['par_commercial'])->keyBy('user_id');

        return Response::json([
            'periode' => $resultat['periode'],
            'equipe' => $resultat['equipe'],
            'objectifs_mensuels_par_defaut' => $resultat['objectifs_defaut'],
            'definitions' => 'Score = CA 40 % + ventes 25 % (rapportés au meilleur) + conversion 20 % + fiabilité 15 %. Vente = commande validée → livrée. Montants en FCFA.',
            'classement' => collect($resultat['classement'])->map(fn (array $l) => [
                'rang' => $l['rang'],
                'commercial_id' => $l['user_id'],
                'nom' => trim(($l['prenom'] ? $l['prenom'].' ' : '').$l['nom']),
                'categorie' => $l['categorie_commercial'],
                'en_ligne' => $l['en_ligne'] ?? false,
                'statut_performance' => $l['statut_performance'],
                'score' => $l['score'],
                'commandes_envoyees' => $l['commandes_envoyees'],
                'ventes' => $l['ventes'],
                'annulees' => $l['annulees'],
                'chiffre_affaires' => $l['chiffre_affaires'],
                'panier_moyen' => $l['panier_moyen'],
                'taux_conversion' => $l['taux_conversion'],
                'taux_annulation' => $l['taux_annulation'],
                'nouveaux_clients' => $l['nouveaux_clients'],
                'evolution_ca_vs_periode_precedente' => $l['evolution_ca'],
                'objectif' => ['ventes' => $l['objectif']['ventes'], 'ca' => $l['objectif']['ca'], 'progression' => $l['objectif']['progression']],
                'derniere_activite' => $l['derniere_activite'],
                'commission' => [
                    'taux_par_produit' => $parCommercial[$l['user_id']]['taux_reference'] ?? null,
                    'generee' => $parCommercial[$l['user_id']]['commission_generee'] ?? 0,
                    'creditee' => $parCommercial[$l['user_id']]['commission_creditee'] ?? 0,
                    'retiree' => $parCommercial[$l['user_id']]['commission_retiree'] ?? 0,
                    'solde' => $parCommercial[$l['user_id']]['solde'] ?? 0,
                ],
            ])->values(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'periode' => $schema->string()->enum(PerformanceCommerciaux::PERIODES)->default('mois')
                ->description("semaine, mois, mois_dernier, 30j, trimestre, annee ou tout (pas d'objectif sur « tout »)."),
            'categorie' => $schema->string()->enum(CATEGORIES_COMMERCIAL)->description('interne ou independant.'),
        ];
    }
}
