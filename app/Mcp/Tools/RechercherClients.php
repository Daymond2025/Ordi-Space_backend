<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\Client;
use App\Models\Commande;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('rechercher_clients')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Recherche des clients par nom ou téléphone, ou liste les meilleurs clients : nombre de commandes, montant total dépensé (ventes), dernière commande, date d'inscription. 30 clients au plus.")]
class RechercherClients extends Tool
{
    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'recherche' => ['nullable', 'string', 'max:100'],
            'tri' => ['nullable', 'in:meilleurs,recents'],
            'limite' => ['nullable', 'integer', 'min:1', 'max:30'],
        ]);
        $terme = isset($data['recherche']) ? '%'.$data['recherche'].'%' : null;
        $limite = $data['limite'] ?? 15;

        $ventes = fn () => Commande::whereColumn('commandes.client_id', 'clients.user_id')->whereIn('statut_commande', STATUTS_COMMISSION_COMMERCIAL_ACQUISE);

        $clients = Client::query()
            ->join('users', 'users.id', '=', 'clients.user_id')
            ->where('users.statut_compte', '!=', STATUT_COMPTE_SUPPRIME)
            ->when($terme, fn ($q) => $q->where(fn ($q2) => $q2->where('users.nom', 'like', $terme)->orWhere('users.prenom', 'like', $terme)->orWhere('users.telephone', 'like', $terme)))
            ->select(['clients.user_id', 'users.nom', 'users.prenom', 'users.telephone', 'users.created_at', 'users.statut_compte'])
            ->addSelect([
                'nb_commandes' => Commande::selectRaw('COUNT(*)')->whereColumn('commandes.client_id', 'clients.user_id'),
                'nb_ventes' => $ventes()->selectRaw('COUNT(*)'),
                'total_depense' => $ventes()->selectRaw('COALESCE(SUM(montant_total), 0)'),
                'derniere_commande' => Commande::selectRaw('MAX(date_commande)')->whereColumn('commandes.client_id', 'clients.user_id'),
            ])
            ->when(($data['tri'] ?? 'meilleurs') === 'meilleurs', fn ($q) => $q->orderByDesc('total_depense'), fn ($q) => $q->orderByDesc('users.created_at'))
            ->limit($limite)
            ->get();

        return Response::json([
            'nombre' => $clients->count(),
            'clients' => $clients->map(fn ($c) => [
                'client_id' => $c->user_id,
                'nom' => OutilsMcp::nom($c),
                'telephone' => $c->telephone,
                'statut_compte' => $c->statut_compte,
                'inscrit_le' => (string) $c->created_at,
                'commandes' => (int) $c->nb_commandes,
                'ventes' => (int) $c->nb_ventes,
                'total_depense' => OutilsMcp::montant($c->total_depense),
                'derniere_commande' => $c->derniere_commande,
            ])->values(),
            'devise' => 'FCFA',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'recherche' => $schema->string()->description('Nom, prénom ou téléphone (partiel).'),
            'tri' => $schema->string()->enum(['meilleurs', 'recents'])->default('meilleurs')->description('meilleurs = plus gros montant dépensé ; recents = derniers inscrits.'),
            'limite' => $schema->integer()->min(1)->max(30)->default(15),
        ];
    }
}
