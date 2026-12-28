<?php

namespace Tests\Feature;

use App\Mcp\Support\CatalogueActions;
use App\Mcp\Support\EcransConsultation;
use App\Models\Comptabilite\ComptaDette;
use App\Models\Fournisseur;
use App\Models\JetonMcp;
use App\Models\JournalAudit;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Connecteur Claude : lecture du stock et de la comptabilité, et actions dans
 * les seuls modules confiés au jeton (accord du PDG pour les actions sensibles,
 * journal de l'admin, tout le reste annulé).
 */
class ActionsMcpTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function mcp(string $jeton, string $methode, array $params = []): TestResponse
    {
        return $this->postJson('/mcp', ['jsonrpc' => '2.0', 'id' => 1, 'method' => $methode, 'params' => (object) $params], [
            'Accept' => 'application/json, text/event-stream', 'MCP-Protocol-Version' => '2025-06-18', 'Authorization' => "Bearer {$jeton}",
        ]);
    }

    private function appel(string $jeton, string $outil, array $arguments): array
    {
        $r = $this->mcp($jeton, 'tools/call', ['name' => $outil, 'arguments' => $arguments])->assertOk();

        return ['erreur' => (bool) $r->json('result.isError'), 'texte' => $r->json('result.content.0.text'), 'json' => json_decode((string) $r->json('result.content.0.text'), true)];
    }

    private function fournisseurDu(): Fournisseur
    {
        $f = Fournisseur::findOrFail($this->creerProduitPhysique()->fournisseur_id);
        TransactionPortefeuilleFournisseur::create([
            'fournisseur_id' => $f->user_id, 'type' => TYPE_TRANSACTION_PORTEFEUILLE_CREDIT, 'montant' => 300000,
            'motif' => 'Vente', 'statut' => STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE, 'solde_apres' => 300000, 'date_transaction' => now(),
        ]);
        $f->update(['solde_portefeuille' => 300000]);

        return $f;
    }

    public function test_jeton_en_lecture_seule_sans_outils_d_action(): void
    {
        $jeton = JetonMcp::generer($this->creerAdmin(), 'lecture')[1];
        $noms = collect($this->mcp($jeton, 'tools/list')->assertOk()->json('result.tools'))->pluck('name');

        $this->assertContains('consulter_stock', $noms);
        $this->assertNotContains('executer_action', $noms);
        $this->assertNotContains('lister_actions', $noms);
        // L'outil n'existe pas pour ce jeton : l'appel est refusé par le protocole.
        $this->mcp($jeton, 'tools/call', ['name' => 'executer_action', 'arguments' => ['action' => 'compta_ajouter_somme_a_payer']])->assertStatus(400);
    }

    public function test_tous_les_ecrans_de_stock_et_de_comptabilite_se_lisent(): void
    {
        $jeton = JetonMcp::generer($this->creerAdmin(), 'lecture')[1];
        foreach (['consulter_stock' => EcransConsultation::STOCK, 'consulter_comptabilite' => EcransConsultation::COMPTABILITE] as $outil => $ecrans) {
            foreach ($ecrans as $ecran => [$chemin]) {
                if (str_contains($chemin, '{id}') || $ecran === 'recherche_numero') {
                    continue;
                }
                $r = $this->appel($jeton, $outil, ['ecran' => $ecran]);
                $this->assertFalse($r['erreur'], "{$outil} {$ecran} : {$r['texte']}");
            }
        }
    }

    public function test_action_dans_un_module_confie_enregistree_et_journalisee(): void
    {
        $admin = $this->creerAdmin();
        [$modele, $jeton] = JetonMcp::generer($admin, 'Claude PDG', ['comptabilite']);

        $noms = collect($this->mcp($jeton, 'tools/list')->json('result.tools'))->pluck('name');
        $this->assertContains('executer_action', $noms);
        $actions = $this->appel($jeton, 'lister_actions', [])['json']['actions'];
        $this->assertSame(['comptabilite'], array_values(array_unique(array_column($actions, 'module'))));

        $r = $this->appel($jeton, 'executer_action', ['action' => 'compta_ajouter_somme_a_payer', 'parametres' => [
            'libelle' => 'Facture électricité', 'montant' => 45000, 'date_dette' => now()->toDateString(), 'beneficiaire' => 'CIE',
        ]]);
        $this->assertFalse($r['erreur'], $r['texte']);
        $this->assertSame('fait', $r['json']['statut']);

        $this->assertTrue(ComptaDette::where('libelle', 'Facture électricité')->where('montant', 45000)->exists());
        $trace = JournalAudit::where('action', ACTION_MCP_ACTION)->latest('id')->first();
        $this->assertStringContainsString('Claude PDG', $trace->details);
        $this->assertSame($modele->id, $trace->donnees['jeton_id']);
    }

    public function test_action_sensible_demande_l_accord_puis_paie_le_fournisseur(): void
    {
        $f = $this->fournisseurDu();
        $jeton = JetonMcp::generer($this->creerAdmin(), 'Claude PDG', ['fournisseurs'])[1];
        $args = ['action' => 'fournisseur_payer', 'parametres' => ['fournisseur_id' => $f->user_id, 'mode_paiement' => 'Wave', 'reference_paiement' => 'TX-9']];

        $r = $this->appel($jeton, 'executer_action', $args);
        $this->assertSame('accord_requis', $r['json']['statut']);
        $this->assertEquals(300000, (float) $f->fresh()->solde_portefeuille);

        $r = $this->appel($jeton, 'executer_action', [...$args, 'confirmer' => true]);
        $this->assertFalse($r['erreur'], $r['texte']);
        $this->assertEquals(0, (float) $f->fresh()->solde_portefeuille);
    }

    public function test_module_non_confie_refuse_et_erreur_de_validation_renvoyee(): void
    {
        $f = $this->fournisseurDu();
        $jeton = JetonMcp::generer($this->creerAdmin(), 'Claude PDG', ['comptabilite'])[1];

        $r = $this->appel($jeton, 'executer_action', ['action' => 'fournisseur_payer', 'confirmer' => true, 'parametres' => ['fournisseur_id' => $f->user_id, 'mode_paiement' => 'Wave']]);
        $this->assertTrue($r['erreur']);
        $this->assertStringContainsString("n'est pas confié", $r['texte']);
        $this->assertEquals(300000, (float) $f->fresh()->solde_portefeuille);

        $r = $this->appel($jeton, 'executer_action', ['action' => 'compta_ajouter_somme_a_payer', 'parametres' => ['libelle' => 'x']]);
        $this->assertTrue($r['erreur']);
        $this->assertStringContainsString('montant', $r['texte']);
        $this->assertSame(0, ComptaDette::count());
    }

    public function test_le_super_admin_confie_et_retire_des_modules(): void
    {
        $admin = $this->creerAdmin();
        $cree = $this->actingAs($admin)->postJson('/api/v1/admin/mcp/jetons', ['nom' => 'Claude', 'modules_actions' => ['stock', 'comptabilite']])->assertCreated();
        $this->assertSame(['stock', 'comptabilite'], $cree->json('data.modules_actions'));
        $id = $cree->json('data.id');

        $this->actingAs($admin)->getJson('/api/v1/admin/mcp/jetons')->assertOk()
            ->assertJsonPath('data.jetons.0.modules_actions', ['stock', 'comptabilite'])
            ->assertJsonCount(count(CatalogueActions::MODULES), 'data.modules');

        $this->actingAs($admin)->patchJson("/api/v1/admin/mcp/jetons/{$id}", ['modules_actions' => []])->assertOk()->assertJsonPath('data.modules_actions', []);
        $this->actingAs($admin)->patchJson("/api/v1/admin/mcp/jetons/{$id}", ['modules_actions' => ['inconnu']])->assertStatus(422);
        $this->actingAs($this->creerAdminRestreint(['finance']))->patchJson("/api/v1/admin/mcp/jetons/{$id}", ['modules_actions' => ['stock']])->assertForbidden();
        $this->assertSame([], JetonMcp::find($id)->modulesActions());
    }
}
