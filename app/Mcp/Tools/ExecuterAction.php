<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\AppelInterne;
use App\Mcp\Support\CatalogueActions;
use App\Models\JetonMcp;
use App\Models\JournalAudit;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;

/**
 * Exécute une action du catalogue (CatalogueActions) au nom du super-admin du
 * jeton, par la route de l'API admin correspondante. Seule cette voie peut
 * enregistrer quelque chose : AuthentifierJetonMcp annule tout le reste.
 */
#[Name('executer_action')]
#[IsDestructive]
#[Description("Effectuer une action sur Ordi'Space (stock, comptabilité, paiement des fournisseurs, commandes, retraits — selon les modules confiés). Appelle d'abord lister_actions pour connaître les actions et leurs paramètres. Pour une action marquée demande_accord, décris précisément ce qui va se passer, obtiens l'accord explicite du PDG dans la conversation, puis rappelle avec confirmer=true. Chaque action est inscrite au journal de l'admin.")]
class ExecuterAction extends Tool
{
    public function handle(Request $request): Response
    {
        $jeton = JetonMcp::courant();
        $actions = CatalogueActions::pour($jeton?->modulesActions() ?? []);
        $data = $request->validate([
            'action' => ['required', 'string'],
            'parametres' => ['nullable', 'array'],
            'confirmer' => ['nullable', 'boolean'],
        ]);

        $cle = $data['action'];
        if (! isset($actions[$cle])) {
            return Response::error(isset(CatalogueActions::toutes()[$cle])
                ? "Le module de l'action « {$cle} » n'est pas confié à ce connecteur. Le super-admin peut l'ouvrir dans Paramètres › Connecteur Claude."
                : "Action « {$cle} » inconnue. Appelle lister_actions.");
        }

        $action = $actions[$cle];
        $parametres = $data['parametres'] ?? [];

        if ($action['confirmation'] && ! ($data['confirmer'] ?? false)) {
            return Response::json([
                'statut' => 'accord_requis',
                'action' => $cle,
                'description' => $action['description'],
                'parametres' => $parametres,
                'consigne' => "Rien n'a été fait. Explique cette action au PDG (montants, personnes, effets) et rappelle executer_action avec confirmer=true seulement après son accord explicite.",
            ]);
        }

        // Paramètres du chemin ({commande_id}…) : retirés du corps envoyé.
        $manquants = [];
        $chemin = preg_replace_callback('/\{(\w+)\}/', function ($m) use (&$parametres, &$manquants) {
            $valeur = $parametres[$m[1]] ?? null;
            unset($parametres[$m[1]]);
            if (! is_numeric($valeur)) {
                $manquants[] = $m[1];

                return '0';
            }

            return (string) (int) $valeur;
        }, $action['chemin']);
        if ($manquants) {
            return Response::error('Paramètre(s) obligatoire(s) manquant(s) : '.implode(', ', $manquants).'.');
        }

        $user = $request->user();
        $r = AppelInterne::executer($user, $action['methode'], $chemin, $parametres);
        $corps = is_array($r['corps']) ? $r['corps'] : [];

        if ($r['statut'] >= 300) {
            return Response::error(trim(($corps['error']['message'] ?? $corps['message'] ?? "Échec ({$r['statut']}).").' '
                .collect($corps['error']['fields'] ?? [])->map(fn ($m, $champ) => "{$champ} : ".implode(' ', (array) $m))->implode(' · ')));
        }

        if ($action['methode'] !== 'GET') {
            JournalAudit::enregistrer(
                $user->id, ACTION_MCP_ACTION, 'mcp',
                "Claude (connecteur « {$jeton->nom} ») : {$action['description']}",
                isset($data['parametres']['commande_id']) ? (int) $data['parametres']['commande_id'] : null,
                $user->id,
                ['action' => $cle, 'parametres' => $data['parametres'] ?? [], 'jeton_id' => $jeton->id],
            );
            // Seule voie qui fait enregistrer la transaction (voir AuthentifierJetonMcp).
            app()->instance(JetonMcp::ECRITURE_VALIDEE, true);
        }

        return Response::json(['statut' => 'fait', 'action' => $cle, 'resultat' => $corps['data'] ?? $corps]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'action' => $schema->string()->enum(array_keys(CatalogueActions::pour(JetonMcp::courant()?->modulesActions() ?? [])))->required()
                ->description('Action à effectuer (voir lister_actions).'),
            'parametres' => $schema->object()->description("Paramètres de l'action, ex. { \"fournisseur_id\": 12, \"mode_paiement\": \"Wave\", \"reference_paiement\": \"TX-42\" }."),
            'confirmer' => $schema->boolean()->description("Vrai seulement après l'accord explicite du PDG, pour une action marquée demande_accord."),
        ];
    }

    public function shouldRegister(): bool
    {
        return (bool) JetonMcp::courant()?->modulesActions();
    }
}
