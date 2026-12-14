<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\Client;
use App\Models\Commande;
use App\Models\DemandeRetrait;
use App\Models\Fournisseur;
use App\Models\Paiement;
use App\Models\RecruteurWallet;
use App\Models\RecruteurWithdrawalRequest;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Services\CommissionsCommerciauxRapport;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('comptabilite')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Situation comptable sur une période : chiffre d'affaires, encaissements confirmés et en attente, dus aux fournisseurs, commissions des commerciaux (générées, créditées, retirées, soldes), retraits en attente par rôle (commerciaux, livreurs, revendeurs, recruteurs) et soldes des portefeuilles. Les soldes sont toujours à la date du jour.")]
class Comptabilite extends Tool
{
    public function handle(Request $request, CommissionsCommerciauxRapport $commissions): Response
    {
        [$debut, $fin, $cle] = OutilsMcp::bornes($request->get('periode'));
        $dans = fn ($q, string $colonne) => $q->when($debut, fn ($x) => $x->whereBetween($colonne, [$debut, $fin]));

        $ventes = $dans(Commande::whereIn('statut_commande', STATUTS_COMMISSION_COMMERCIAL_ACQUISE), 'date_commande');
        $paiements = fn (string $statut) => $dans(Paiement::where('statut_paiement', $statut), 'created_at');
        $creditsFournisseurs = fn () => $dans(TransactionPortefeuilleFournisseur::where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT), 'date_transaction');

        $retraitsEnAttente = DemandeRetrait::where('statut', STATUT_RETRAIT_EN_ATTENTE)
            ->join('users', 'users.id', '=', 'demandes_retrait.user_id')
            ->selectRaw('users.type_utilisateur as role, COUNT(*) as nombre, SUM(demandes_retrait.montant) as montant')
            ->groupBy('users.type_utilisateur')->get()
            ->mapWithKeys(fn ($l) => [$l->role => ['nombre' => (int) $l->nombre, 'montant' => OutilsMcp::montant($l->montant)]]);
        $recruteursEnAttente = RecruteurWithdrawalRequest::where('status', 'enattente');
        $retraitsEnAttente['recruteur'] = ['nombre' => (clone $recruteursEnAttente)->count(), 'montant' => OutilsMcp::montant($recruteursEnAttente->sum('amount'))];

        $rapport = $commissions->calculer(in_array($cle, ['aujourd_hui'], true) ? 'semaine' : $cle);

        return Response::json([
            'periode' => OutilsMcp::descriptionPeriode($debut, $fin, $cle),
            'chiffre_affaires' => [
                'ventes' => (clone $ventes)->count(),
                'montant' => OutilsMcp::montant((clone $ventes)->sum('montant_total')),
                'remises_accordees' => OutilsMcp::montant((clone $ventes)->sum('montant_remise')),
                'frais_livraison_factures' => OutilsMcp::montant((clone $ventes)->sum('frais_livraison')),
            ],
            'encaissements' => [
                'confirmes' => OutilsMcp::montant($paiements(STATUT_PAIEMENT_CONFIRME)->sum('montant')),
                'en_attente' => OutilsMcp::montant($paiements(STATUT_PAIEMENT_EN_ATTENTE)->sum('montant')),
                'echoues' => OutilsMcp::montant($paiements(STATUT_PAIEMENT_ECHOUE)->sum('montant')),
            ],
            'fournisseurs' => [
                'credits_de_la_periode' => OutilsMcp::montant($creditsFournisseurs()->sum('montant')),
                'dont_a_payer' => OutilsMcp::montant($creditsFournisseurs()->where('statut', STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE)->sum('montant')),
                'dont_payes' => OutilsMcp::montant($creditsFournisseurs()->where('statut', STATUT_TRANSACTION_PORTEFEUILLE_PAYE)->sum('montant')),
                'solde_total_du_aujourdhui' => OutilsMcp::montant(Fournisseur::sum('solde_portefeuille')),
            ],
            'commissions_commerciaux' => [
                'periode_du_calcul' => $rapport['periode'],
                'generees' => $rapport['totaux']['commission_generee'],
                'creditees_depuis_le_debut' => $rapport['totaux']['commission_creditee'],
                'retirees_depuis_le_debut' => $rapport['totaux']['commission_retiree'],
                'reprises_suite_annulation' => $rapport['totaux']['commission_reprise'],
                'reste_a_payer_aujourdhui' => $rapport['totaux']['solde'],
                'par_categorie' => collect($rapport['par_categorie'])->map(fn ($c) => [
                    'taux_par_produit' => $c['taux_reference'], 'produits_vendus' => $c['produits_vendus'], 'commission_generee' => $c['commission_generee'],
                ]),
            ],
            'retraits_en_attente_par_role' => $retraitsEnAttente,
            'portefeuilles_aujourdhui' => [
                'recruteurs_solde_retirable' => (int) RecruteurWallet::sum('instant_balance'),
                'clients_parrainage' => OutilsMcp::montant(Client::sum('solde_portefeuille')),
            ],
            'devise' => 'FCFA',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['periode' => OutilsMcp::schemaPeriode($schema)];
    }
}
