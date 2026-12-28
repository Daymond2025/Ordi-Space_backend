<?php

namespace Tests\Feature;

use App\Models\JetonMcp;
use App\Models\RecruteurWallet;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Serveur MCP de l'Admin (connecteur Claude, lecture seule) : jeton dédié
 * (super-admin, révocable), protocole MCP (initialize, tools/list,
 * tools/call), aucune écriture possible, gestion des jetons dans l'Admin.
 */
class ServeurMcpAdminTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private const VERSION = '2025-06-18';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function mcp(string $methode, array $params = [], ?string $jeton = null): TestResponse
    {
        $entetes = ['Accept' => 'application/json, text/event-stream'];
        if ($methode !== 'initialize') {
            $entetes['MCP-Protocol-Version'] = self::VERSION;
        }
        if ($jeton) {
            $entetes['Authorization'] = "Bearer {$jeton}";
        }

        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $methode, 'params' => (object) $params], $entetes);
    }

    private function jeton(?User $admin = null): string
    {
        return JetonMcp::generer($admin ?? $this->creerAdmin(), 'Claude PDG')[1];
    }

    public function test_sans_jeton_ou_avec_un_jeton_invalide_tout_est_refuse(): void
    {
        $this->mcp('tools/list')->assertStatus(401);
        $this->mcp('tools/list', jeton: 'osmcp_inexistant')->assertStatus(401);

        // Un jeton Sanctum de l'application n'ouvre pas le serveur MCP.
        $sanctum = $this->creerAdmin()->createToken('app')->plainTextToken;
        $this->mcp('tools/list', jeton: $sanctum)->assertStatus(401);

        // … et un jeton MCP n'ouvre pas l'API de l'application.
        $this->getJson('/api/v1/admin/utilisateurs', ['Authorization' => 'Bearer '.$this->jeton()])->assertStatus(401);
    }

    public function test_le_jeton_est_accepte_sous_les_trois_formes_d_en_tete(): void
    {
        $jeton = $this->jeton();
        $corps = ['jsonrpc' => '2.0', 'id' => 1, 'method' => 'tools/list', 'params' => (object) []];
        $base = ['Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => self::VERSION];

        $this->postJson('/mcp', $corps, $base + ['Authorization' => "Bearer {$jeton}"])->assertOk();
        $this->postJson('/mcp', $corps, $base + ['Authorization' => $jeton])->assertOk();
        $this->postJson('/mcp', $corps, $base + ['x-api-key' => $jeton])->assertOk();
    }

    public function test_jeton_revoque_ou_admin_non_super_admin_ou_suspendu_refuse(): void
    {
        $admin = $this->creerAdmin();
        [$modele, $clair] = JetonMcp::generer($admin, 'test');
        $this->mcp('tools/list', jeton: $clair)->assertOk();

        $modele->update(['revoque_le' => now()]);
        $this->mcp('tools/list', jeton: $clair)->assertStatus(401);

        $restreint = $this->creerAdminRestreint(['commandes']);
        $this->mcp('tools/list', jeton: $this->jeton($restreint))->assertStatus(401);

        $suspendu = $this->creerAdmin();
        $jetonSuspendu = $this->jeton($suspendu);
        $suspendu->update(['statut_compte' => STATUT_COMPTE_SUSPENDU]);
        $this->mcp('tools/list', jeton: $jetonSuspendu)->assertStatus(401);
    }

    public function test_protocole_mcp_initialize_outils_en_lecture_seule_et_appel(): void
    {
        $jeton = $this->jeton();

        $this->mcp('initialize', ['protocolVersion' => self::VERSION, 'capabilities' => (object) [], 'clientInfo' => ['name' => 'test', 'version' => '1']], $jeton)
            ->assertOk()->assertJsonPath('result.serverInfo.name', "Ordi'Space Admin");

        $outils = collect($this->mcp('tools/list', jeton: $jeton)->assertOk()->json('result.tools'));
        $this->assertEqualsCanonicalizing([
            'resume_activite', 'comptabilite', 'lister_commandes', 'detail_commande', 'performance_commerciaux',
            'lister_retraits', 'rechercher_clients', 'catalogue_produits', 'lister_fournisseurs', 'resume_recruteurs',
            'consulter_stock', 'consulter_comptabilite',
        ], $outils->pluck('name')->all());
        $this->assertTrue($outils->every(fn ($o) => ($o['annotations']['readOnlyHint'] ?? false) === true));

        foreach ($outils->pluck('name') as $nom) {
            $arguments = match ($nom) {
                'detail_commande' => ['commande_id' => 999999],
                'consulter_stock' => ['ecran' => 'tableau_de_bord'],
                'consulter_comptabilite' => ['ecran' => 'synthese'],
                default => (object) [],
            };
            $reponse = $this->mcp('tools/call', ['name' => $nom, 'arguments' => $arguments], $jeton)->assertOk();
            $this->assertNull($reponse->json('error'), "outil {$nom}");
            $this->assertNotEmpty($reponse->json('result.content.0.text'), "outil {$nom}");
        }
    }

    public function test_aucune_ecriture_possible_et_derniere_utilisation_enregistree(): void
    {
        $admin = $this->creerAdmin();
        [$modele, $clair] = JetonMcp::generer($admin, 'test');
        $recruteur = User::factory()->create(['type_utilisateur' => ROLE_RECRUTEUR]);

        $this->mcp('tools/call', ['name' => 'resume_recruteurs', 'arguments' => ['periode' => 'tout']], $clair)->assertOk();

        $this->assertSame(0, RecruteurWallet::where('recruteur_id', $recruteur->id)->count());
        $this->assertNotNull($modele->fresh()->derniere_utilisation);
    }

    public function test_gestion_des_jetons_dans_l_admin(): void
    {
        $admin = $this->creerAdmin();

        $cree = $this->actingAs($admin)->postJson('/api/v1/admin/mcp/jetons', ['nom' => 'Claude du PDG'])->assertCreated();
        $clair = $cree->json('data.jeton');
        $this->assertStringStartsWith(JetonMcp::PREFIXE, $clair);
        $this->assertStringEndsWith('/mcp', $cree->json('data.url_serveur'));
        $this->assertDatabaseMissing('jetons_mcp', ['empreinte' => $clair]); // jamais stocké en clair

        $liste = $this->actingAs($admin)->getJson('/api/v1/admin/mcp/jetons')->assertOk();
        $this->assertSame(substr($clair, -4), $liste->json('data.jetons.0.fin_du_jeton'));
        $this->assertStringNotContainsString($clair, $liste->getContent());

        $this->actingAs($admin)->postJson('/api/v1/admin/mcp/jetons/'.$cree->json('data.id').'/revoquer')->assertOk();
        $this->mcp('tools/list', jeton: $clair)->assertStatus(401);

        // Réservé au super-admin.
        $this->actingAs($this->creerAdminRestreint(['commandes']))->getJson('/api/v1/admin/mcp/jetons')->assertForbidden();
        $this->actingAs($this->creerClient())->getJson('/api/v1/admin/mcp/jetons')->assertForbidden();
    }
}
