<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\Commande;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('lister_commandes')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Liste les commandes, des plus récentes aux plus anciennes, avec filtres (statut, période, commercial, recherche sur le client ou le produit). Renvoie au plus 50 commandes par page ; utiliser detail_commande pour le détail d'une commande.")]
class ListerCommandes extends Tool
{
    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'periode' => ['nullable', 'in:'.implode(',', OutilsMcp::PERIODES)],
            'statut' => ['nullable', 'in:'.implode(',', OutilsMcp::STATUTS_COMMANDE)],
            'commercial_id' => ['nullable', 'integer'],
            'recherche' => ['nullable', 'string', 'max:100'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:50'],
            'page' => ['nullable', 'integer', 'min:1'],
        ]);

        [$debut, $fin, $cle] = OutilsMcp::bornes($data['periode'] ?? null, 'tout');
        $terme = isset($data['recherche']) ? '%'.$data['recherche'].'%' : null;

        $page = Commande::with(['client.user:id,nom,prenom', 'commercial.user:id,nom,prenom', 'lignes.produit:id,nom_produit'])
            ->when($debut, fn ($q) => $q->whereBetween('date_commande', [$debut, $fin]))
            ->when($data['statut'] ?? null, fn ($q, $s) => $q->where('statut_commande', $s))
            ->when($data['commercial_id'] ?? null, fn ($q, $id) => $q->where('commercial_id', $id))
            ->when($terme, fn ($q) => $q->where(fn ($q2) => $q2
                ->whereHas('client.user', fn ($u) => $u->where('nom', 'like', $terme)->orWhere('prenom', 'like', $terme)->orWhere('telephone', 'like', $terme))
                ->orWhereHas('lignes.produit', fn ($p) => $p->where('nom_produit', 'like', $terme))))
            ->latest('date_commande')->latest('id')
            ->paginate($data['limite'] ?? 20, ['*'], 'page', $data['page'] ?? 1);

        return Response::json([
            'periode' => OutilsMcp::descriptionPeriode($debut, $fin, $cle),
            'total' => $page->total(),
            'page' => $page->currentPage(),
            'pages' => $page->lastPage(),
            'commandes' => $page->getCollection()->map(fn (Commande $c) => OutilsMcp::commandeResume($c))->values(),
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'periode' => OutilsMcp::schemaPeriode($schema, 'tout'),
            'statut' => $schema->string()->enum(OutilsMcp::STATUTS_COMMANDE)->description('Filtrer sur un statut de commande.'),
            'commercial_id' => $schema->integer()->description('Identifiant du commercial (voir performance_commerciaux).'),
            'recherche' => $schema->string()->description('Texte cherché dans le nom ou le téléphone du client, ou le nom du produit.'),
            'limite' => $schema->integer()->min(1)->max(50)->default(20)->description('Nombre de commandes par page (50 au plus).'),
            'page' => $schema->integer()->min(1)->default(1),
        ];
    }
}
