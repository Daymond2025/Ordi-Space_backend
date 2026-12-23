<?php

namespace Tests\Feature;

use App\Models\Categorie;
use App\Models\Produit;
use App\Models\Stock\StockProduit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Tout produit physique publié au catalogue reçoit sa fiche stock, sans doublon. */
class FicheStockAutomatiqueTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function en(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    public function test_le_produit_d_un_fournisseur_recoit_sa_fiche_a_la_publication(): void
    {
        $categorie = Categorie::firstOrCreate(['nom_categorie' => 'Ordinateurs portables']);
        $id = $this->en($this->creerFournisseur())->postJson('/api/v1/produits', [
            'categorie_id' => $categorie->id, 'nom_produit' => 'Lenovo ThinkPad T14', 'marque' => 'Lenovo',
            'prix' => 320000, 'quantite_stock' => 5, 'type_livraison' => TYPE_LIVRAISON_PHYSIQUE, 'duree_garantie_mois' => 6,
        ])->assertCreated()->json('data.id');

        // En attente de validation : pas encore de fiche.
        $this->assertFalse(StockProduit::where('produit_id', $id)->exists());

        $coordinateur = $this->creerCoordinateur();
        $this->en($coordinateur)->postJson("/api/v1/produits/{$id}/publier", ['prix_vente' => 370000])->assertOk();

        $sp = StockProduit::where('produit_id', $id)->sole();
        $this->assertSame('LENOVO', $sp->marque); // marque normalisée par le catalogue
        $this->assertSame(6, $sp->garantie_mois);
        $this->assertSame(5, $sp->quantite_catalogue_reprise, 'La quantité au catalogue sera absorbée par la première entrée.');
        $this->assertSame($coordinateur->id, $sp->cree_par);
        $this->assertSame(0, $sp->unites()->count());

        // Republier / modifier ne crée pas de seconde fiche.
        Produit::find($id)->update(['statut_produit' => STATUT_PRODUIT_EN_ATTENTE]);
        Produit::find($id)->update(['statut_produit' => STATUT_PRODUIT_VALIDE]);
        $this->assertSame(1, StockProduit::where('produit_id', $id)->count());
    }

    public function test_un_produit_numerique_n_a_pas_de_fiche(): void
    {
        $produit = $this->creerProduitPhysique(['type_livraison' => TYPE_LIVRAISON_NUMERIQUE]);
        $this->assertFalse(StockProduit::where('produit_id', $produit->id)->exists());

        $physique = $this->creerProduitPhysique();
        $this->assertTrue(StockProduit::where('produit_id', $physique->id)->exists());
    }

    public function test_la_publication_depuis_le_stock_ne_cree_pas_de_doublon(): void
    {
        // Comme StockService::publier() : le produit du catalogue est créé puis relié à sa fiche
        // dans la même transaction ; la fiche automatique passe après et ne recrée rien.
        $categorie = Categorie::firstOrCreate(['nom_categorie' => 'Ordinateurs portables']);
        DB::transaction(function () use ($categorie) {
            $sp = StockProduit::create(['marque' => 'Apple', 'modele' => 'MacBook Air', 'etat' => 'neuf']);
            $produit = Produit::create([
                'categorie_id' => $categorie->id, 'nom_produit' => 'Apple MacBook Air', 'prix' => 600000, 'prix_vente' => 700000,
                'quantite_stock' => 0, 'statut_produit' => STATUT_PRODUIT_VALIDE, 'type_livraison' => TYPE_LIVRAISON_PHYSIQUE,
            ]);
            $sp->update(['produit_id' => $produit->id]);
        });

        $this->assertSame(1, StockProduit::where('modele', 'like', '%MacBook%')->count());
    }
}
