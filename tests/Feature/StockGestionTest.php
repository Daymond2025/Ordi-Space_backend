<?php

namespace Tests\Feature;

use App\Models\Categorie;
use App\Models\Produit;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockUnite;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Gestionnaire de stock (fiche technique du 24/12/2026) : compteurs, moyenne pondérée, actions de la fiche. */
class StockGestionTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private User $dg;

    private StockLieu $entrepot;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->dg = $this->creerAdmin();
        $this->entrepot = StockLieu::create([
            'nom' => 'Entrepôt principal', 'type' => 'entrepot', 'commune' => 'Plateau', 'adresse' => 'Plateau',
            'latitude' => 5.32, 'longitude' => -4.02, 'telephone' => '0000', 'statut' => 'actif',
        ]);
    }

    /** Produit d'Ordi'Space au catalogue, relié à sa fiche de stock. */
    private function produit(int $quantiteCatalogue = 0): StockProduit
    {
        $cat = Categorie::firstOrCreate(['nom_categorie' => 'Souris']);
        $catalogue = Produit::create([
            'fournisseur_id' => null, 'categorie_id' => $cat->id, 'nom_produit' => 'Souris test', 'prix' => 100000,
            'prix_vente' => 150000, 'quantite_stock' => $quantiteCatalogue, 'statut_produit' => STATUT_PRODUIT_VALIDE,
            'date_ajout' => now(), 'type_livraison' => TYPE_LIVRAISON_PHYSIQUE,
        ]);

        return StockProduit::create([
            'categorie_id' => $cat->id, 'marque' => 'Logi', 'modele' => 'M100', 'etat' => 'neuf', 'suivi_serie' => false,
            'garantie_mois' => 0, 'seuil_alerte' => 1, 'produit_id' => $catalogue->id,
        ]);
    }

    private function unite(StockProduit $p, float $prix, array $extra = []): StockUnite
    {
        return StockUnite::create(array_merge([
            'stock_produit_id' => $p->id, 'type_transaction' => 'achat_vente', 'prix_achat' => $prix, 'prix_vente' => 150000,
            'statut' => 'en_stock', 'lieu_id' => $this->entrepot->id, 'publie' => true, 'date_entree' => now(),
        ], $extra));
    }

    private function fiche(StockProduit $p): array
    {
        return $this->actingAs($this->dg)->getJson("/api/v1/admin/stock/gestion/produits/{$p->id}")->assertOk()->json('data');
    }

    public function test_compteurs_et_prix_fournisseur_en_moyenne_ponderee(): void
    {
        $p = $this->produit(3);
        $this->unite($p, 100000, ['numero_serie_fabricant' => 'A1']);
        $this->unite($p, 100000);
        $this->unite($p, 160000); // arrivage plus cher

        $c = $this->fiche($p)['compteurs'];
        $this->assertSame(3, $c['depot']);
        $this->assertSame(3, $c['catalogue']);
        $this->assertSame(3, $c['introduits']);
        $this->assertSame(3, $c['disponibles']);
        $this->assertSame(2, $c['depot_sans_numero']);
        $this->assertTrue($c['juste']);
        $this->assertEquals(120000, $c['prix_fournisseur']); // (2 × 100 000 + 160 000) / 3
        $this->assertEquals(360000, $c['cout_stock']);
        $this->assertSame('ok', $c['statut']);

        $accueil = $this->actingAs($this->dg)->getJson('/api/v1/admin/stock/gestion/accueil')->assertOk()->json('data');
        $this->assertSame(StockProduit::count(), $accueil['general']['modeles']);
        $this->assertGreaterThanOrEqual(3, $accueil['general']['disponibles']);
        $this->assertTrue($accueil['general']['juste']);
    }

    public function test_defectueux_remise_en_stock_perte_et_echange(): void
    {
        $p = $this->produit(4);
        $u1 = $this->unite($p, 100000, ['numero_serie_fabricant' => 'S1']);
        $this->unite($p, 100000, ['numero_serie_fabricant' => 'S2']);
        $this->unite($p, 100000, ['numero_serie_fabricant' => 'S3']);
        $donnee = $this->unite($p, 100000, ['numero_serie_fabricant' => 'S4']);
        $base = "/api/v1/admin/stock/gestion/produits/{$p->id}";

        $this->actingAs($this->dg)->postJson("$base/defectueux", ['unites' => [$u1->id], 'motif' => 'Écran cassé'])->assertOk();
        $c = $this->fiche($p)['compteurs'];
        $this->assertSame([3, 1, 3], [$c['depot'], $c['defectueux'], $c['catalogue']]);
        $this->assertSame(3, (int) Produit::find($p->produit_id)->quantite_stock); // retiré du catalogue

        $this->actingAs($this->dg)->postJson("$base/perte", ['source' => 'defectueux', 'unites' => [$u1->id], 'motif' => 'Irréparable'])->assertOk();
        $c = $this->fiche($p)['compteurs'];
        $this->assertSame([0, 1], [$c['defectueux'], $c['pertes']]);
        $this->assertEquals(100000, $c['valeur_pertes']);
        $this->assertTrue($c['juste']);
        $this->assertSame(4, $c['introduits']);

        // Échange : l'appareil vendu revient défectueux, le client reçoit S4.
        $vendue = StockUnite::where('numero_serie_fabricant', 'S2')->first();
        $vendue->update(['statut' => 'vendu', 'lieu_id' => null, 'publie' => false, 'commande_id' => 999, 'date_vente' => now()]);
        Produit::whereKey($p->produit_id)->decrement('quantite_stock'); // la commande a réservé l'article au catalogue
        $this->actingAs($this->dg)->postJson('/api/v1/admin/stock/gestion/echange', ['rendue' => 's2', 'donnee' => 'S4', 'motif' => 'Ne démarre plus'])->assertOk();
        $this->assertSame('sav', $vendue->fresh()->statut);
        $this->assertSame(['vendu', 999], [$donnee->fresh()->statut, $donnee->fresh()->commande_id]);
        $c = $this->fiche($p)['compteurs'];
        $this->assertSame([1, 1, 1, 1], [$c['vendus'], $c['defectueux'], $c['echanges'], $c['depot']]);

        $this->actingAs($this->dg)->postJson("$base/remettre", ['unites' => [$vendue->id]])->assertOk();
        $this->assertSame('en_stock', $vendue->fresh()->statut);
        $this->assertTrue(StockMouvement::where('type', 'echange')->count() === 2);
    }

    public function test_ajouter_des_numeros_identifie_le_stock_du_catalogue(): void
    {
        $p = $this->produit(3);
        $this->assertSame(3, $this->fiche($p)['compteurs']['non_identifie']);

        $this->actingAs($this->dg)->postJson("/api/v1/admin/stock/gestion/produits/{$p->id}/numeros", ['numeros' => ['n-01', 'N-02']])
            ->assertOk()->assertJsonPath('data.enregistres', 2);
        $c = $this->fiche($p)['compteurs'];
        $this->assertSame([3, 1, 3], [$c['depot'], $c['non_identifie'], $c['catalogue']]);
        $this->assertSame(3, (int) Produit::find($p->produit_id)->quantite_stock); // le même appareil n'est pas compté deux fois
        $this->assertEquals(100000, StockUnite::where('numero_serie_fabricant', 'N-01')->value('prix_achat'));

        // Un numéro est unique dans tout le stock.
        $this->actingAs($this->dg)->postJson("/api/v1/admin/stock/gestion/produits/{$p->id}/numeros", ['numeros' => ['N-01']])->assertStatus(422);
        // Pas plus de numéros que d'unités sans numéro.
        $this->actingAs($this->dg)->postJson("/api/v1/admin/stock/gestion/produits/{$p->id}/numeros", ['numeros' => ['X1', 'X2']])->assertStatus(422);
    }

    public function test_le_coordinateur_ne_voit_ni_prix_fournisseur_ni_clients(): void
    {
        $p = $this->produit(1);
        $coord = $this->creerAdminRestreint(['stock']);
        \App\Models\Stock\StockAcces::create(['user_id' => $coord->id, 'role' => 'coordinateur']);

        $data = $this->actingAs($coord)->getJson("/api/v1/admin/stock/gestion/produits/{$p->id}")->assertOk()->json('data');
        $this->assertNull($data['compteurs']['prix_fournisseur']);
        $this->assertNull($data['compteurs']['benefice']);
        $this->assertFalse($data['droits']['voit_clients']);
        $this->actingAs($coord)->postJson("/api/v1/admin/stock/gestion/produits/{$p->id}/perte", ['quantite' => 1, 'motif' => 'Test'])->assertForbidden();
    }
}
