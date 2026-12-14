<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\Fournisseur;
use App\Models\Produit;
use App\Models\TransactionPortefeuilleFournisseur;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('lister_fournisseurs')]
#[IsReadOnly]
#[IsIdempotent]
#[Description('Fournisseurs avec ce que la plateforme leur doit : solde du portefeuille, montants crédités sur la période (à payer / payés), taux de commission, nombre de produits et produits en rupture. Trié par solde dû décroissant.')]
class ListerFournisseurs extends Tool
{
    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'periode' => ['nullable', 'in:'.implode(',', OutilsMcp::PERIODES)],
            'recherche' => ['nullable', 'string', 'max:100'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        [$debut, $fin, $cle] = OutilsMcp::bornes($data['periode'] ?? null);
        $terme = isset($data['recherche']) ? '%'.$data['recherche'].'%' : null;

        $credits = fn (?string $statut = null) => TransactionPortefeuilleFournisseur::selectRaw('COALESCE(SUM(montant), 0)')
            ->whereColumn('fournisseur_id', 'fournisseurs.user_id')
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
            ->when($statut, fn ($q) => $q->where('statut', $statut))
            ->when($debut, fn ($q) => $q->whereBetween('date_transaction', [$debut, $fin]));

        $fournisseurs = Fournisseur::query()
            ->when($terme, fn ($q) => $q->where('nom_entreprise', 'like', $terme))
            ->select('fournisseurs.*')
            ->addSelect([
                'credits_periode' => $credits(),
                'a_payer_periode' => $credits(STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE),
                'payes_periode' => $credits(STATUT_TRANSACTION_PORTEFEUILLE_PAYE),
                'nb_produits' => Produit::selectRaw('COUNT(*)')->whereColumn('fournisseur_id', 'fournisseurs.user_id'),
                'nb_ruptures' => Produit::selectRaw('COUNT(*)')->whereColumn('fournisseur_id', 'fournisseurs.user_id')
                    ->where('statut_produit', STATUT_PRODUIT_VALIDE)->where('quantite_stock', '<=', 0),
            ])
            ->orderByDesc('solde_portefeuille')
            ->limit($data['limite'] ?? 20)
            ->get();

        return Response::json([
            'periode' => OutilsMcp::descriptionPeriode($debut, $fin, $cle),
            'solde_total_du' => OutilsMcp::montant(Fournisseur::sum('solde_portefeuille')),
            'fournisseurs' => $fournisseurs->map(fn (Fournisseur $f) => [
                'fournisseur_id' => $f->user_id,
                'entreprise' => $f->nom_entreprise,
                'gerant' => $f->nom_gerant,
                'taux_commission' => $f->taux_commission,
                'solde_du' => OutilsMcp::montant($f->solde_portefeuille),
                'credits_sur_la_periode' => OutilsMcp::montant($f->credits_periode),
                'dont_a_payer' => OutilsMcp::montant($f->a_payer_periode),
                'dont_payes' => OutilsMcp::montant($f->payes_periode),
                'produits' => (int) $f->nb_produits,
                'produits_en_rupture' => (int) $f->nb_ruptures,
            ])->values(),
            'devise' => 'FCFA',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'periode' => OutilsMcp::schemaPeriode($schema),
            'recherche' => $schema->string()->description("Nom de l'entreprise (partiel)."),
            'limite' => $schema->integer()->min(1)->max(50)->default(20),
        ];
    }
}
