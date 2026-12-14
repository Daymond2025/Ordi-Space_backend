<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\Commande;
use App\Models\Livraison;
use App\Models\Paiement;
use App\Models\Produit;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('resume_activite')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Vue d'ensemble de l'activité Ordi'Space sur une période : chiffre d'affaires, commandes par statut, panier moyen, encaissements, livraisons, nouveaux clients, stock en alerte. À utiliser en premier pour un point général.")]
class ResumeActivite extends Tool
{
    public function handle(Request $request): Response
    {
        [$debut, $fin, $cle] = OutilsMcp::bornes($request->get('periode'));
        $periode = fn ($q, string $colonne = 'date_commande') => $q->when($debut, fn ($x) => $x->whereBetween($colonne, [$debut, $fin]));

        $parStatut = $periode(Commande::query())->selectRaw('statut_commande, COUNT(*) as nombre, SUM(montant_total) as montant')
            ->groupBy('statut_commande')->get()->keyBy('statut_commande');
        $ventes = $parStatut->whereIn('statut_commande', STATUTS_COMMISSION_COMMERCIAL_ACQUISE);
        $nbVentes = (int) $ventes->sum('nombre');
        $ca = OutilsMcp::montant($ventes->sum('montant'));

        $encaissements = $periode(Paiement::where('statut_paiement', STATUT_PAIEMENT_CONFIRME), 'date_paiement')
            ->selectRaw('mode_paiement, COUNT(*) as nombre, SUM(montant) as montant')->groupBy('mode_paiement')->get();

        return Response::json([
            'periode' => OutilsMcp::descriptionPeriode($debut, $fin, $cle),
            'definitions' => 'Une vente = commande validée, en préparation, en livraison ou livrée. Montants en FCFA.',
            'chiffre_affaires' => $ca,
            'ventes' => $nbVentes,
            'panier_moyen' => $nbVentes ? round($ca / $nbVentes) : 0,
            'commandes_total' => (int) $parStatut->sum('nombre'),
            'commandes_par_statut' => $parStatut->map(fn ($l) => ['nombre' => (int) $l->nombre, 'montant' => OutilsMcp::montant($l->montant)]),
            'encaissements_confirmes' => [
                'total' => OutilsMcp::montant($encaissements->sum('montant')),
                'par_mode' => $encaissements->mapWithKeys(fn ($l) => [$l->mode_paiement => ['nombre' => (int) $l->nombre, 'montant' => OutilsMcp::montant($l->montant)]]),
            ],
            'livraisons' => [
                'livrees_sur_la_periode' => Livraison::where('statut_livraison', STATUT_LIVRAISON_LIVREE)
                    ->when($debut, fn ($q) => $q->whereBetween('date_livraison_effective', [$debut, $fin]))->count(),
                'en_cours_maintenant' => Livraison::whereIn('statut_livraison', [STATUT_LIVRAISON_ASSIGNEE, STATUT_LIVRAISON_EN_COURS])->count(),
                'echouees_sur_la_periode' => $periode(Livraison::where('statut_livraison', STATUT_LIVRAISON_ECHOUEE), 'updated_at')->count(),
            ],
            'nouveaux_clients' => User::where('type_utilisateur', ROLE_CLIENT)->when($debut, fn ($q) => $q->whereBetween('created_at', [$debut, $fin]))->count(),
            'catalogue' => [
                'produits_valides' => Produit::where('statut_produit', STATUT_PRODUIT_VALIDE)->count(),
                'en_rupture' => Produit::where('statut_produit', STATUT_PRODUIT_VALIDE)->where('quantite_stock', '<=', 0)->count(),
                'stock_faible_moins_de_3' => Produit::where('statut_produit', STATUT_PRODUIT_VALIDE)->whereBetween('quantite_stock', [1, 2])->count(),
                'en_attente_de_validation' => Produit::where('statut_produit', STATUT_PRODUIT_EN_ATTENTE)->count(),
            ],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['periode' => OutilsMcp::schemaPeriode($schema)];
    }
}
