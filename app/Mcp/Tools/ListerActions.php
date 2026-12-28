<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\CatalogueActions;
use App\Models\JetonMcp;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('lister_actions')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Liste des actions que tu peux effectuer avec executer_action (selon les modules confiés à ce connecteur), avec leurs paramètres et celles qui demandent l'accord du PDG avant exécution.")]
class ListerActions extends Tool
{
    public function handle(Request $request): Response
    {
        $modules = JetonMcp::courant()?->modulesActions() ?? [];

        return Response::json([
            'modules_confies' => collect($modules)->mapWithKeys(fn ($m) => [$m => CatalogueActions::MODULES[$m] ?? $m]),
            'actions' => collect(CatalogueActions::pour($modules))->map(fn ($a, $cle) => [
                'action' => $cle,
                'module' => $a['module'],
                'description' => $a['description'],
                'demande_accord' => $a['confirmation'],
                'parametres' => collect($a['parametres'])->map(fn ($p) => ['type' => $p[0], 'obligatoire' => $p[1], 'description' => $p[2]]),
            ])->values(),
        ]);
    }

    public function shouldRegister(): bool
    {
        return (bool) JetonMcp::courant()?->modulesActions();
    }
}
