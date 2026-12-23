<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\Commercial;
use App\Models\Produit;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockProduit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Reprise de l'existant : le catalogue et les ventes déjà livrées nourrissent
 * le module stock, sans inventer de donnée ni compter deux fois le même stock.
 */
class ModuleStockRepriseTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private User $dg;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        Storage::fake('public');
        $this->dg = $this->creerAdmin();
    }

    private function en(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function venteLivree(Produit $produit, int $quantite, ?User $commercial = null): Commande
    {
        $commercial ??= $this->creerCommercial();
        Commercial::where('user_id', $commercial->id)->update(['categorie_commercial' => CATEGORIE_COMMERCIAL_INTERNE]);
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => $quantite]],
        ])->assertCreated()->json('data.id');
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_apercu_puis_reprise_du_catalogue_et_des_ventes_livrees(): void
    {
        // Produit fournisseur avec un prix de vente Ordi'Space distinct (prix fournisseur connu).
        // Produits « d'avant » la fiche stock automatique : créés sans déclencher les événements.
        [$laptop, $numerique] = Produit::withoutEvents(fn () => [
            $this->creerProduitPhysique(['nom_produit' => 'HP EliteBook 840', 'marque' => 'HP', 'prix' => 400000, 'prix_vente' => 450000, 'quantite_stock' => 6]),
            $this->creerProduitPhysique(['nom_produit' => 'Office 2021', 'type_livraison' => TYPE_LIVRAISON_NUMERIQUE]),
        ]);
        $this->venteLivree($laptop, 2);

        // Aperçu : rien n'est écrit.
        $apercu = $this->en($this->dg)->getJson('/api/v1/admin/stock/reprise')->assertOk()->json('data');
        $this->assertSame(0, StockProduit::count());
        $ids = collect($apercu['produits']['a_creer'])->pluck('produit_id');
        $this->assertTrue($ids->contains($laptop->id));
        $this->assertFalse($ids->contains($numerique->id), 'Un produit numérique n’a pas de stock physique.');
        $this->assertSame(2, $apercu['ventes']['unites']);

        // Réservé au DG.
        $this->en($this->creerAdminRestreint(['stock']))->postJson('/api/v1/admin/stock/reprise')->assertForbidden();

        $r = $this->en($this->dg)->postJson('/api/v1/admin/stock/reprise')->assertOk()->json('data');
        $this->assertGreaterThanOrEqual(1, $r['produits_crees']);
        $this->assertSame(2, $r['colis_crees']);

        $sp = StockProduit::where('produit_id', $laptop->id)->firstOrFail();
        $this->assertSame('HP', $sp->marque);
        $this->assertSame('EliteBook 840', $sp->modele);
        $this->assertTrue($sp->suivi_serie);
        $this->assertSame(4, $sp->quantite_catalogue_reprise, 'Quantité restante au catalogue au moment de la reprise.');
        $this->assertSame(0, $sp->unites()->count(), 'Aucune unité inventée sans numéro de série.');

        // Historique : prix fournisseur connu → marge calculée, commission réellement créditée.
        $colis = StockColis::where('stock_produit_id', $sp->id)->get();
        $this->assertCount(2, $colis);
        $c = $colis->first();
        $this->assertSame('reprise', $c->origine);
        $this->assertSame('commercial_entrepot', $c->circuit);
        $this->assertSame(450000.0, $c->prix_vente);
        $this->assertSame(400000.0, $c->prix_achat);
        $this->assertSame(1000.0, $c->commission_commercial);
        $this->assertNull($c->surcout_livraison, 'Coût réel du livreur inconnu : Non disponible.');
        $this->assertSame(49000.0, $c->marge_reelle);

        // Rejouer ne crée aucun doublon.
        $r2 = $this->en($this->dg)->postJson('/api/v1/admin/stock/reprise')->assertOk()->json('data');
        $this->assertSame(0, $r2['produits_crees']);
        $this->assertSame(0, $r2['colis_crees']);

        // La fiche produit montre fournisseur et prix du catalogue, et la quantité non identifiée.
        $fiche = $this->en($this->dg)->getJson("/api/v1/admin/stock/produits/{$sp->id}")->assertOk()->json('data');
        $this->assertSame('catalogue', $fiche['reference']['source']);
        $this->assertEquals(400000, $fiche['reference']['prix_achat']);
        $this->assertSame(4, $fiche['catalogue_non_identifie']);
    }

    public function test_une_vente_sans_prix_fournisseur_garde_une_marge_non_disponible(): void
    {
        // Ancien circuit : pas de prix de vente distinct → le prix fournisseur de la vente est inconnu.
        $produit = $this->creerProduitPhysique(['prix' => 300000, 'prix_vente' => null]);
        $this->venteLivree($produit, 1);
        $this->en($this->dg)->postJson('/api/v1/admin/stock/reprise')->assertOk();

        $c = StockColis::firstOrFail();
        $this->assertNull($c->prix_achat);
        $this->assertNull($c->marge_reelle);

        $marges = $this->en($this->dg)->getJson('/api/v1/admin/stock/colis?date_debut=2020-01-01')->assertOk()->json('data');
        $this->assertSame(1, $marges['totaux']['colis']);
        $this->assertNull($marges['totaux']['marge'], 'Jamais 0 quand le prix d’achat est inconnu.');
        $this->assertSame(1, $marges['totaux']['colis_sans_marge']);
    }

    public function test_les_unites_saisies_identifient_le_stock_du_catalogue_sans_le_doubler(): void
    {
        $produit = $this->creerProduitPhysique(['nom_produit' => 'Dell Latitude 5490', 'marque' => 'Dell', 'quantite_stock' => 3, 'prix' => 200000, 'prix_vente' => 240000]);
        $this->en($this->dg)->postJson('/api/v1/admin/stock/reprise')->assertOk();
        $sp = StockProduit::where('produit_id', $produit->id)->firstOrFail();

        // Une entrée de 2 unités est saisie, validée puis publiée.
        $lieu = StockLieu::create([
            'nom' => 'Entrepôt principal', 'type' => 'entrepot', 'commune' => 'Plateau', 'adresse' => 'Plateau',
            'latitude' => 5.32, 'longitude' => -4.02, 'responsable_id' => $this->dg->id, 'telephone' => '0000', 'statut' => 'actif',
        ]);
        $png = UploadedFile::fake()->createWithContent('bl.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII='));
        $id = $this->en($this->dg)->post('/api/v1/admin/stock/entrees', [
            'fournisseur_id' => $produit->fournisseur_id, 'type_transaction' => 'depot_vente', 'lieu_id' => $lieu->id,
            'date_reception' => now()->toDateString(), 'bon_livraison' => $png, 'envoyer' => 1,
            'lignes' => json_encode([
                ['stock_produit_id' => $sp->id, 'numero_serie_fabricant' => 'DL-001', 'quantite' => 1, 'prix_achat' => 200000, 'prix_vente' => 240000],
                ['stock_produit_id' => $sp->id, 'numero_serie_fabricant' => 'DL-002', 'quantite' => 1, 'prix_achat' => 200000, 'prix_vente' => 240000],
            ]),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');
        $this->en($this->dg)->postJson("/api/v1/admin/stock/entrees/{$id}/valider")->assertOk();
        $this->en($this->dg)->postJson("/api/v1/admin/stock/produits/{$sp->id}/distribuer", ['publier' => true, 'catalogues' => ['client']])->assertOk();

        $this->assertSame(3, (int) $produit->fresh()->quantite_stock, 'Les 2 unités identifient le stock existant : pas 5.');
        $this->assertSame(1, $sp->fresh()->quantite_catalogue_reprise);
        $fiche = $this->en($this->dg)->getJson("/api/v1/admin/stock/produits/{$sp->id}")->assertOk()->json('data');
        $this->assertSame(1, $fiche['catalogue_non_identifie']);
    }

    public function test_une_livraison_apres_reprise_sans_unite_alimente_quand_meme_les_marges(): void
    {
        $produit = $this->creerProduitPhysique(['prix' => 100000, 'prix_vente' => 130000, 'quantite_stock' => 5]);
        $this->en($this->dg)->postJson('/api/v1/admin/stock/reprise')->assertOk();
        $this->assertSame(0, StockColis::count());

        $this->venteLivree($produit, 1);

        $c = StockColis::firstOrFail();
        $this->assertSame('catalogue', $c->origine);
        $this->assertSame(29000.0, $c->marge_reelle);
    }
}
