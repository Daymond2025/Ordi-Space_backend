<?php

namespace Tests\Feature;

use App\Models\JournalAudit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Produits assignés à un commercial (fiche commercial, Coordinateur et Admin) :
 * aucun produit assigné = tout le catalogue ; au moins un = le commercial ne
 * voit et ne vend plus que ceux-là.
 */
class CommercialProduitsAssignesTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /** Change d'utilisateur : le garde sanctum (route publique /produits) garde sinon le précédent en cache. */
    private function en(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    public function test_le_coordinateur_assigne_puis_desassigne_un_produit(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $commercial = $this->creerCommercial();
        $p1 = $this->creerProduitPhysique(['nom_produit' => 'HP EliteBook']);
        $p2 = $this->creerProduitPhysique(['nom_produit' => 'Dell Latitude']);
        $url = "/api/v1/coordinateur/commerciaux/{$commercial->id}/produits";

        $this->en($coordinateur)->getJson($url)
            ->assertOk()->assertJsonPath('data.restreint', false)->assertJsonCount(0, 'data.produits');

        $reponse = $this->postJson($url, ['produit_ids' => [$p1->id, $p2->id]])->assertOk();
        $this->assertTrue($reponse->json('data.restreint'));
        $this->assertEqualsCanonicalizing([$p1->id, $p2->id], array_column($reponse->json('data.produits'), 'produit_id'));
        $this->assertNotNull($reponse->json('data.produits.0.assigne_par'));

        // Ré-assigner un produit déjà assigné ne crée pas de doublon.
        $this->postJson($url, ['produit_ids' => [$p1->id]])->assertOk()->assertJsonCount(2, 'data.produits');

        $this->deleteJson("{$url}/{$p1->id}")->assertOk()
            ->assertJsonCount(1, 'data.produits')
            ->assertJsonPath('data.produits.0.produit_id', $p2->id);

        $this->assertDatabaseHas('journal_audit', ['user_id' => $commercial->id, 'action' => ACTION_COMMERCIAL_PRODUIT_ASSIGNE]);
        $this->assertDatabaseHas('journal_audit', ['user_id' => $commercial->id, 'action' => ACTION_COMMERCIAL_PRODUIT_DESASSIGNE]);
        $this->assertSame(1, JournalAudit::where('action', ACTION_COMMERCIAL_PRODUIT_ASSIGNE)->count());
    }

    public function test_l_admin_peut_aussi_assigner_et_un_commercial_ne_peut_pas(): void
    {
        $admin = $this->creerAdmin();
        $commercial = $this->creerCommercial();
        $produit = $this->creerProduitPhysique();
        $url = "/api/v1/coordinateur/commerciaux/{$commercial->id}/produits";

        $this->en($admin)->postJson($url, ['produit_ids' => [$produit->id]])
            ->assertOk()->assertJsonPath('data.produits.0.produit_id', $produit->id);

        $this->en($commercial)->postJson($url, ['produit_ids' => [$produit->id]])->assertForbidden();
        $this->en($commercial)->deleteJson("{$url}/{$produit->id}")->assertForbidden();
    }

    public function test_le_catalogue_du_commercial_suit_ses_produits_assignes(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $commercial = $this->creerCommercial();
        $autre = $this->creerCommercial();
        $assigne = $this->creerProduitPhysique();
        $nonAssigne = $this->creerProduitPhysique();

        $ids = fn ($user) => collect($this->en($user)->getJson('/api/v1/produits?per_page=100')->assertOk()->json('data.data'))->pluck('id');

        // Sans assignation : tout le catalogue.
        $this->assertTrue($ids($commercial)->contains($nonAssigne->id));

        $this->en($coordinateur)->postJson("/api/v1/coordinateur/commerciaux/{$commercial->id}/produits", ['produit_ids' => [$assigne->id]])->assertOk();

        $this->assertEquals([$assigne->id], $ids($commercial)->values()->all());
        // Les autres commerciaux (sans assignation) gardent tout le catalogue.
        $this->assertTrue($ids($autre)->contains($nonAssigne->id));

        // Plus rien d'assigné : retour au catalogue complet.
        $this->en($coordinateur)->deleteJson("/api/v1/coordinateur/commerciaux/{$commercial->id}/produits/{$assigne->id}")->assertOk();
        $this->assertTrue($ids($commercial)->contains($nonAssigne->id));
    }

    public function test_un_commercial_restreint_ne_peut_commander_qu_un_produit_assigne(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $commercial = $this->creerCommercial();
        $assigne = $this->creerProduitPhysique();
        $nonAssigne = $this->creerProduitPhysique();
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);

        $this->en($coordinateur)->postJson("/api/v1/coordinateur/commerciaux/{$commercial->id}/produits", ['produit_ids' => [$assigne->id]])->assertOk();

        $commander = fn ($produit) => $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        ]);

        $this->assertStringContainsString('ne vous est pas assign', $commander($nonAssigne)->assertStatus(422)->json('error.fields.lignes.0'));
        $commander($assigne)->assertCreated();
    }

    public function test_validation_des_produits_et_commercial_supprime(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $commercial = $this->creerCommercial();
        $url = "/api/v1/coordinateur/commerciaux/{$commercial->id}/produits";

        $this->en($coordinateur)->postJson($url, ['produit_ids' => []])->assertStatus(422);
        $this->postJson($url, ['produit_ids' => [999999]])->assertStatus(422);

        $commercial->update(['statut_compte' => STATUT_COMPTE_SUPPRIME]);
        $this->postJson($url, ['produit_ids' => [$this->creerProduitPhysique()->id]])->assertStatus(422);
    }
}
