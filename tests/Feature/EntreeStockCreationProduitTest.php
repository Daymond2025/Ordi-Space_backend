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

/** Produit d'Ordi'Space créé par l'admin : prix d'achat + lieu + quantité → entrée de stock. */
class EntreeStockCreationProduitTest extends TestCase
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

    private function donnees(string $categorie, array $entree, array $extra = []): array
    {
        return array_merge([
            'categorie_id' => Categorie::firstOrCreate(['nom_categorie' => $categorie])->id,
            'nom_produit' => 'Produit test', 'prix' => 300000, 'prix_vente' => 360000,
            'quantite_stock' => 2, 'type_livraison' => TYPE_LIVRAISON_PHYSIQUE,
            'entree_stock' => array_merge(['fournisseur_id' => $this->fournisseur->id, 'lieu_id' => $this->entrepot->id], $entree),
        ], $extra);
    }

    public function test_le_dg_cree_valide_et_publie_d_un_coup(): void
    {
        $reponse = $this->en($this->creerAdmin())->post('/api/v1/produits', $this->donnees('Ordinateurs portables', [
            'frais_approche' => 5000, 'numeros_serie' => ['sn-001', 'SN-002'],
        ], ['bon_livraison_stock' => UploadedFile::fake()->create('bon.pdf', 20, 'application/pdf')]), ['Accept' => 'application/json']);

        $reponse->assertCreated()->assertJsonPath('data.entree_stock.statut', 'validee');
        $produit = Produit::findOrFail($reponse->json('data.id'));
        $fiche = StockProduit::where('produit_id', $produit->id)->sole();
        $this->assertTrue($fiche->suivi_serie);

        $entree = StockEntree::sole();
        $this->assertSame($produit->id, $entree->produit_catalogue_id);
        $this->assertSame('achat_vente', $entree->type_transaction);

        $unites = StockUnite::where('stock_produit_id', $fiche->id)->get();
        $this->assertCount(2, $unites);
        $this->assertTrue($unites->every(fn ($u) => $u->publie && (float) $u->prix_achat === 300000.0 && (float) $u->frais_approche === 5000.0));
        $this->assertEqualsCanonicalizing(['SN-001', 'SN-002'], $unites->pluck('numero_serie_fabricant')->all());

        // Pas de double comptage : les 2 unités identifient les 2 déjà au catalogue.
        $this->assertSame(2, (int) $produit->fresh()->quantite_stock);
        $this->assertSame(0, (int) $fiche->fresh()->quantite_catalogue_reprise);

        // La dette d'achat apparaît dans les dettes du stock.
        $dette = StockDetteFournisseur::sole();
        $this->assertSame($this->fournisseur->id, $dette->fournisseur_id);
        $this->assertSame(600000.0, (float) $dette->montant);
    }

    public function test_la_gestionnaire_envoie_au_dg_qui_valide_et_publie(): void
    {
        $gestionnaire = $this->creerAdminRestreint(['operations', 'stock']);
        $id = $this->en($gestionnaire)->post('/api/v1/produits', $this->donnees('Accessoires', [], [
            'quantite_stock' => 3, 'bon_livraison_stock' => UploadedFile::fake()->create('bon.pdf', 20, 'application/pdf'),
        ]), ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.entree_stock.statut', 'a_valider')->json('data.id');

        $entree = StockEntree::sole();
        $this->assertCount(1, $entree->lignes);
        $this->assertSame(3, (int) $entree->lignes->first()->quantite);
        $this->assertSame(0, StockUnite::count());

        $this->en($this->creerAdmin())->postJson("/api/v1/admin/stock/entrees/{$entree->id}/valider")->assertOk();

        $this->assertSame(3, StockUnite::where('publie', true)->count());
        $this->assertSame(3, (int) Produit::find($id)->quantite_stock);
    }

    public function test_sans_bon_ou_sans_numeros_l_entree_reste_en_brouillon(): void
    {
        $this->en($this->creerAdmin())->post('/api/v1/produits', $this->donnees('Ordinateurs portables', [
            'numeros_serie' => ['SN-010'],
        ], ['bon_livraison_stock' => UploadedFile::fake()->create('bon.pdf', 20, 'application/pdf')]), ['Accept' => 'application/json'])
            ->assertCreated()->assertJsonPath('data.entree_stock.statut', 'brouillon');

        $this->assertCount(2, StockEntree::sole()->lignes);
        $this->assertSame(0, StockUnite::count());
        $this->assertSame(0, StockDetteFournisseur::count());
    }

    public function test_refus_sans_acces_stock_ou_pour_un_produit_fournisseur(): void
    {
        $this->en($this->creerAdminRestreint(['operations']))
            ->post('/api/v1/produits', $this->donnees('Accessoires', []), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['entree_stock']]]);

        $this->en($this->creerAdmin())
            ->post('/api/v1/produits', $this->donnees('Accessoires', [], ['fournisseur_id' => $this->fournisseur->id]), ['Accept' => 'application/json'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['entree_stock']]]);

        // Rien n'a été créé : la création du produit est annulée avec l'entrée.
        $this->assertSame(0, Produit::where('nom_produit', 'Produit test')->count());
        $this->assertSame(0, StockEntree::count());
    }

    public function test_un_numero_deja_en_stock_annule_la_creation(): void
    {
        $admin = $this->creerAdmin();
        $bon = fn () => UploadedFile::fake()->create('bon.pdf', 20, 'application/pdf');
        $this->en($admin)->post('/api/v1/produits', $this->donnees('Ordinateurs portables', ['numeros_serie' => ['SN-1', 'SN-2']], ['bon_livraison_stock' => $bon()]), ['Accept' => 'application/json'])
            ->assertCreated();

        $this->en($admin)->post('/api/v1/produits', $this->donnees('Ordinateurs portables', ['numeros_serie' => ['SN-2', 'SN-3']], ['nom_produit' => 'Autre', 'bon_livraison_stock' => $bon()]), ['Accept' => 'application/json'])
            ->assertStatus(422);
        $this->assertSame(0, Produit::where('nom_produit', 'Autre')->count());
    }
}
