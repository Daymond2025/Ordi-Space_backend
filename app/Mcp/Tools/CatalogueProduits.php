<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\LigneCommande;
use App\Models\Produit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('catalogue_produits')]
#[IsReadOnly]
#[IsIdempotent]
#[Description('Catalogue produits : recherche par nom ou marque, filtre (rupture, stock faible, en attente de validation, boostés), avec prix, stock, statut, fournisseur et quantités vendues. Utile pour les alertes de stock et les meilleures ventes.')]
class CatalogueProduits extends Tool
{
    private const FILTRES = ['tous', 'rupture', 'stock_faible', 'en_attente_validation', 'boostes', 'meilleures_ventes'];

    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'recherche' => ['nullable', 'string', 'max:100'],
            'filtre' => ['nullable', 'in:'.implode(',', self::FILTRES)],
            'limite' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $filtre = $data['filtre'] ?? 'tous';
        $terme = isset($data['recherche']) ? '%'.$data['recherche'].'%' : null;

        $vendus = LigneCommande::selectRaw('COALESCE(SUM(lignes_commande.quantite), 0)')
            ->join('commandes', 'commandes.id', '=', 'lignes_commande.commande_id')
            ->whereColumn('lignes_commande.produit_id', 'produits.id')
            ->whereIn('commandes.statut_commande', STATUTS_COMMISSION_COMMERCIAL_ACQUISE);

        $produits = Produit::with(['fournisseur:user_id,nom_entreprise', 'categorie'])
            ->select('produits.*')->addSelect(['quantite_vendue' => $vendus])
            ->when($terme, fn ($q) => $q->where(fn ($q2) => $q2->where('nom_produit', 'like', $terme)->orWhere('marque', 'like', $terme)))
            ->when($filtre === 'rupture', fn ($q) => $q->where('statut_produit', STATUT_PRODUIT_VALIDE)->where('quantite_stock', '<=', 0))
            ->when($filtre === 'stock_faible', fn ($q) => $q->where('statut_produit', STATUT_PRODUIT_VALIDE)->whereBetween('quantite_stock', [1, 2]))
            ->when($filtre === 'en_attente_validation', fn ($q) => $q->where('statut_produit', STATUT_PRODUIT_EN_ATTENTE))
            ->when($filtre === 'boostes', fn ($q) => $q->where('est_booste', true))
            ->when($filtre === 'meilleures_ventes', fn ($q) => $q->orderByDesc('quantite_vendue'), fn ($q) => $q->latest('id'))
            ->limit($data['limite'] ?? 25)
            ->get();

        return Response::json([
            'filtre' => $filtre,
            'nombre' => $produits->count(),
            'produits' => $produits->map(fn (Produit $p) => [
                'id' => $p->id,
                'nom' => $p->nom_produit,
                'marque' => $p->marque,
                'categorie' => $p->categorie?->nom_categorie,
                'fournisseur' => $p->fournisseur?->nom_entreprise,
                'prix' => OutilsMcp::montant($p->prix_vente ?? $p->prix),
                'stock' => (int) $p->quantite_stock,
                'statut' => $p->statut_produit,
                'booste' => (bool) $p->est_booste,
                'quantite_vendue' => (int) $p->quantite_vendue,
            ])->values(),
            'devise' => 'FCFA',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'recherche' => $schema->string()->description('Nom ou marque du produit (partiel).'),
            'filtre' => $schema->string()->enum(self::FILTRES)->default('tous'),
            'limite' => $schema->integer()->min(1)->max(50)->default(25),
        ];
    }
}
