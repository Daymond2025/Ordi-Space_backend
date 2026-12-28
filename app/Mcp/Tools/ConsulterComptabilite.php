<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\EcransConsultation;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('consulter_comptabilite')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Lire n'importe quel écran de la comptabilité de l'admin (mêmes données que la page) : synthèse, bénéfice par vente, journal, trésorerie, dettes et créances, commissions, dettes du stock, à payer, opérations, charges, investissements, réglages.")]
class ConsulterComptabilite extends Tool
{
    public function handle(Request $request): Response
    {
        $data = $request->validate([
            'ecran' => ['required', 'string', 'in:'.implode(',', array_keys(EcransConsultation::COMPTABILITE))],
            'id' => ['nullable', 'integer'],
            'date_debut' => ['nullable', 'date'],
            'date_fin' => ['nullable', 'date'],
            'filtres' => ['nullable', 'array'],
        ]);

        return EcransConsultation::lire(
            $request->user(), EcransConsultation::COMPTABILITE, $data['ecran'], $data['id'] ?? null,
            [...($data['filtres'] ?? []), 'date_debut' => $data['date_debut'] ?? null, 'date_fin' => $data['date_fin'] ?? null],
        );
    }

    public function schema(JsonSchema $schema): array
    {
        $liste = collect(EcransConsultation::COMPTABILITE)->map(fn ($e, $k) => "$k : {$e[1]}")->implode(' · ');

        return [
            'ecran' => $schema->string()->enum(array_keys(EcransConsultation::COMPTABILITE))->required()->description("Écran à lire. $liste"),
            'id' => $schema->integer()->description("Identifiant, pour les écrans de détail."),
            'date_debut' => $schema->string()->description('Début de période AAAA-MM-JJ (écrans par période ; défaut : début du mois).'),
            'date_fin' => $schema->string()->description("Fin de période AAAA-MM-JJ (défaut : aujourd'hui)."),
            'filtres' => $schema->object()->description("Filtres de l'écran (ex. { \"statut\": \"due\" }, { \"q\": \"HP\" }, { \"page\": 2 })."),
        ];
    }
}
