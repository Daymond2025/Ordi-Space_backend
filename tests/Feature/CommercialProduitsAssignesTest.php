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
 * le commercial garde tout le catalogue, et chaque produit assigné s'affiche
 * en carte sur son accueil pour qu'il commande directement dessus.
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
            ->assertOk()->assertJsonCount(0, 'data.produits');

        $reponse = $this->postJson($url, ['produit_ids' => [$p1->id, $p2->id]])->assertOk();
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

    public function test_le_commercial_garde_tout_le_catalogue_et_commande_tout_produit(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $commercial = $this->creerCommercial();
        $assigne = $this->creerProduitPhysique();
        $nonAssigne = $this->creerProduitPhysique();
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);

        $this->en($coordinateur)->postJson("/api/v1/coordinateur/commerciaux/{$commercial->id}/produits", ['produit_ids' => [$assigne->id]])->assertOk();

        $ids = collect($this->en($commercial)->getJson('/api/v1/produits?per_page=100')->assertOk()->json('data.data'))->pluck('id');
        $this->assertTrue($ids->contains($assigne->id));
        $this->assertTrue($ids->contains($nonAssigne->id));

        $this->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $nonAssigne->id, 'quantite' => 1]],
        ])->assertCreated();
    }

    public function test_un_produit_assigne_s_affiche_en_carte_sur_l_accueil_du_commercial(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $commercial = $this->creerCommercial();
        $assigne = $this->creerProduitPhysique(['nom_produit' => 'HP Assigné']);

        $this->en($commercial)->getJson('/api/v1/commercial/espace/produits-actifs')->assertOk()->assertJsonCount(0, 'data');

        $this->en($coordinateur)->postJson("/api/v1/coordinateur/commerciaux/{$commercial->id}/produits", ['produit_ids' => [$assigne->id]])->assertOk();

        $cartes = $this->en($commercial)->getJson('/api/v1/commercial/espace/produits-actifs')->assertOk()->json('data');
        $this->assertCount(1, $cartes);
        $this->assertSame($assigne->id, $cartes[0]['produit_id']);
        $this->assertTrue($cartes[0]['assigne']);
        $this->assertSame(0, $cartes[0]['statistiques']['recues']);
        $this->assertNotNull($cartes[0]['derniere_activite']);

        // Il commande depuis cette carte : la carte compte alors sa commande.
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $this->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $assigne->id, 'quantite' => 1]],
        ])->assertCreated();

        $cartes = $this->en($commercial)->getJson('/api/v1/commercial/espace/produits-actifs')->json('data');
        $this->assertCount(1, $cartes);
        $this->assertSame(1, $cartes[0]['statistiques']['recues']);

        // Désassigné et sans commande : la carte disparaît (ici elle reste, il y a une commande).
        $autre = $this->creerProduitPhysique();
        $this->en($coordinateur)->postJson("/api/v1/coordinateur/commerciaux/{$commercial->id}/produits", ['produit_ids' => [$autre->id]])->assertOk();
        $this->en($coordinateur)->deleteJson("/api/v1/coordinateur/commerciaux/{$commercial->id}/produits/{$autre->id}")->assertOk();
        $this->assertCount(1, $this->en($commercial)->getJson('/api/v1/commercial/espace/produits-actifs')->json('data'));
    }

    public function test_le_coordinateur_vend_un_produit_depuis_son_application(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $admin = $this->creerAdmin();
        $produit = $this->creerProduitPhysique(['prix_vente' => 300000]);
        $client = $this->creerClient();
        $localite = \App\Models\Localite::where('nom', 'Yopougon')->first() ?? \App\Models\Localite::where('nom', '!=', 'Cocody')->firstOrFail();

        $adresse = $this->en($coordinateur)->postJson("/api/v1/clients/{$client->id}/adresses", [
            'localite_id' => $localite->id, 'precision' => 'Carrefour Siporex',
        ])->assertCreated()->json('data');

        // Localité sans barème : accepté, le coordinateur fixe lui-même les frais.
        $id = $this->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse['id'],
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
            'frais_livraison' => 2500,
            'date_livraison_prevue' => now()->addDays(2)->toDateTimeString(),
        ])->assertCreated()->json('data.id');

        $commande = \App\Models\Commande::withoutGlobalScopes()->findOrFail($id);
        $this->assertSame($coordinateur->id, $commande->cree_par_id);
        $this->assertEquals(2500, (float) $commande->frais_livraison);
        $this->assertNull($commande->coordinateur_id, "La commande n'est pas validée à sa création.");
        $this->assertNull($commande->date_transmission, 'Un coordinateur transmet tout de suite.');

        // L'Admin voit le coordinateur comme vendeur.
        $ligne = collect($this->en($admin)->getJson('/api/v1/admin/commandes?per_page=100')->assertOk()->json('data.commandes.data'))
            ->firstWhere('id', $id);
        $this->assertSame('coordinateur', $ligne['vendue_par']['role'] ?? null);
        $this->en($admin)->getJson("/api/v1/admin/commandes/{$id}")->assertOk()
            ->assertJsonPath('data.cree_par.id', $coordinateur->id);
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
