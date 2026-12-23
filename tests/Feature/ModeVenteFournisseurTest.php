<?php

namespace Tests\Feature;

use App\Models\Categorie;
use App\Models\Produit;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockUnite;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Mode de vente choisi par le fournisseur : dépôt-vente (entrée préparée) ou sous-traitance. */
class ModeVenteFournisseurTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private StockLieu $entrepot;

    private User $fournisseur;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        $this->fournisseur = $this->creerFournisseur();
        $this->entrepot = StockLieu::create([
            'nom' => 'Entrepôt principal', 'type' => 'entrepot', 'commune' => 'Plateau', 'adresse' => 'Plateau',
            'latitude' => 5.32, 'longitude' => -4.02, 'telephone' => '0000', 'statut' => 'actif',
        ]);
    }

    private function en(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function soumettre(array $extra = []): int
    {
        return $this->en($this->fournisseur)->postJson('/api/v1/produits', array_merge([
            'categorie_id' => Categorie::firstOrCreate(['nom_categorie' => 'Ordinateurs portables'])->id,
            'nom_produit' => 'Dell Latitude 5420', 'prix' => 250000, 'quantite_stock' => 2,
            'type_livraison' => TYPE_LIVRAISON_PHYSIQUE,
        ], $extra))->assertCreated()->json('data.id');
    }

    private function publier(int $id): void
    {
        $this->en($this->creerCoordinateur())->postJson("/api/v1/produits/{$id}/publier", ['prix_vente' => 300000])->assertOk();
    }

    public function test_le_fournisseur_voit_les_lieux_de_depot_actifs(): void
    {
        StockLieu::create(['nom' => 'Fermé', 'type' => 'entrepot', 'commune' => 'X', 'adresse' => 'X', 'latitude' => 0, 'longitude' => 0, 'telephone' => '0', 'statut' => 'inactif']);
        $this->en($this->fournisseur)->getJson('/api/v1/fournisseur/lieux-depot')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.nom', 'Entrepôt principal');
    }

    public function test_depot_vente_prepare_l_entree_a_la_publication_et_suit_le_fournisseur(): void
    {
        $id = $this->soumettre(['mode_vente' => 'depot_vente', 'lieu_depot_id' => $this->entrepot->id, 'numeros_serie_depot' => ['dl-1', 'DL-2']]);
        $this->assertSame(0, StockEntree::count(), 'Rien avant la publication par la coordination.');

        $this->publier($id);

        $entree = StockEntree::sole();
        $this->assertSame('brouillon', $entree->statut);
        $this->assertSame('depot_vente', $entree->type_transaction);
        $this->assertSame($this->fournisseur->id, $entree->fournisseur_id);
        $this->assertSame($this->entrepot->id, $entree->lieu_id);
        $this->assertNull($entree->saisi_par);
        $this->assertEqualsCanonicalizing(['DL-1', 'DL-2'], $entree->lignes->pluck('numero_serie_fabricant')->all());
        $this->assertTrue($entree->lignes->every(fn ($l) => (float) $l->prix_achat === 250000.0 && (float) $l->prix_vente === 300000.0));

        // Tant que la gestionnaire n'y a pas touché, le brouillon suit le fournisseur.
        Produit::find($id)->update(['quantite_stock' => 3, 'numeros_serie_depot' => ['DL-1', 'DL-2', 'DL-3']]);
        $this->assertCount(3, $entree->fresh()->lignes);
        $this->assertSame(1, StockEntree::count());

        // Repassé en sous-traitance : le brouillon disparaît.
        Produit::find($id)->update(['mode_vente' => 'sous_traitance']);
        $this->assertSame(0, StockEntree::count());
    }

    public function test_la_gestionnaire_receptionne_puis_le_dg_valide_et_publie_sans_dette(): void
    {
        $id = $this->soumettre(['mode_vente' => 'depot_vente', 'numeros_serie_depot' => ['DL-1', 'DL-2']]);
        $this->publier($id);
        $entree = StockEntree::sole();

        $gestionnaire = $this->creerAdminRestreint(['stock']);
        $this->en($gestionnaire)->getJson('/api/v1/admin/stock/entrees?onglet=brouillon')->assertOk()->assertJsonPath('data.entrees.data.0.id', $entree->id);
        $this->en($gestionnaire)->getJson("/api/v1/admin/stock/entrees/{$entree->id}")->assertOk()->assertJsonPath('data.peut_modifier', true);

        $lignes = $entree->lignes->map(fn ($l) => [
            'stock_produit_id' => $l->stock_produit_id, 'numero_serie_fabricant' => $l->numero_serie_fabricant,
            'quantite' => 1, 'prix_achat' => 250000, 'prix_vente' => 300000,
        ])->all();
        $this->en($gestionnaire)->post("/api/v1/admin/stock/entrees/{$entree->id}", [
            '_method' => 'PUT', 'fournisseur_id' => $this->fournisseur->id, 'type_transaction' => 'depot_vente',
            'lieu_id' => $this->entrepot->id, 'date_reception' => now()->toDateString(), 'envoyer' => 1,
            'lignes' => json_encode($lignes), 'bon_livraison' => UploadedFile::fake()->create('bon.pdf', 20, 'application/pdf'),
        ], ['Accept' => 'application/json'])->assertSuccessful();

        $entree->refresh();
        $this->assertSame('a_valider', $entree->statut);
        $this->assertSame($gestionnaire->id, $entree->saisi_par);
        $this->assertSame($id, $entree->produit_catalogue_id);

        // Prise en main : les modifications du fournisseur ne la touchent plus.
        Produit::find($id)->update(['quantite_stock' => 5]);
        $this->assertCount(2, $entree->fresh()->lignes);

        $this->en($this->creerAdmin())->postJson("/api/v1/admin/stock/entrees/{$entree->id}/valider")->assertOk();

        $unites = StockUnite::where('entree_id', $entree->id)->get();
        $this->assertCount(2, $unites);
        $this->assertTrue($unites->every(fn ($u) => $u->publie && $u->type_transaction === 'depot_vente'));
        $this->assertSame(0, StockDetteFournisseur::count(), 'Dépôt-vente : le fournisseur est payé à la vente.');
    }

    public function test_les_numeros_deposes_ne_sont_vus_que_du_proprietaire(): void
    {
        $id = $this->soumettre(['mode_vente' => 'depot_vente', 'lieu_depot_id' => $this->entrepot->id, 'numeros_serie_depot' => ['DL-1', 'DL-2']]);
        $this->publier($id);

        $this->app['auth']->forgetGuards();
        $public = $this->getJson("/api/v1/produits/{$id}")->assertOk();
        $this->assertArrayNotHasKey('numeros_serie_depot', $public->json('data'));

        $this->en($this->fournisseur)->getJson("/api/v1/produits/{$id}")->assertOk()
            ->assertJsonPath('data.numeros_serie_depot', ['DL-1', 'DL-2'])
            ->assertJsonPath('data.lieu_depot.nom', 'Entrepôt principal')
            ->assertJsonPath('data.depot_pris_en_charge', false);
    }

    public function test_sous_traitance_par_defaut_sans_entree(): void
    {
        $id = $this->soumettre();
        $this->publier($id);

        $produit = Produit::find($id);
        $this->assertSame('sous_traitance', $produit->mode_vente);
        $this->assertSame('sous_traitance', $produit->typeTransactionStock());
        $this->assertTrue(StockProduit::where('produit_id', $id)->exists());
        $this->assertSame(0, StockEntree::count());
    }

    public function test_numeros_en_double_refuses(): void
    {
        $this->en($this->fournisseur)->postJson('/api/v1/produits', [
            'categorie_id' => Categorie::firstOrCreate(['nom_categorie' => 'Ordinateurs portables'])->id,
            'nom_produit' => 'Dell', 'prix' => 250000, 'quantite_stock' => 2, 'mode_vente' => 'depot_vente',
            'numeros_serie_depot' => ['AB-1', 'ab-1'],
        ])->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['numeros_serie_depot']]]);
    }
}
