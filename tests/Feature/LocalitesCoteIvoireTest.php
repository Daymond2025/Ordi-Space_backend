<?php

namespace Tests\Feature;

use App\Models\FraisLivraisonProduit;
use App\Models\Localite;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\LocaliteSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Toutes les villes de Côte d'Ivoire dans les lieux de livraison : les villes
 * ajoutées après coup reçoivent le tarif hors Abidjan des produits existants,
 * pour qu'on puisse y commander tout de suite.
 */
class LocalitesCoteIvoireTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    /** Simule une base de production d'avant l'enrichissement : quelques villes retirées. */
    private function retirerVilles(array $noms): void
    {
        Localite::whereIn('nom', $noms)->delete();
    }

    public function test_une_ville_ajoutee_apres_coup_recoit_le_tarif_hors_abidjan_et_on_peut_y_commander(): void
    {
        $this->retirerVilles(['Bouna', 'Tengréla']);

        $produit = $this->creerProduitPhysique();
        $cocody = Localite::where('nom', 'Cocody')->firstOrFail();
        $bouake = Localite::where('nom', 'Bouaké')->firstOrFail();
        $korhogo = Localite::where('nom', 'Korhogo')->firstOrFail();
        FraisLivraisonProduit::updateOrCreate(['produit_id' => $produit->id, 'localite_id' => $cocody->id], ['montant' => 1500]);
        FraisLivraisonProduit::create(['produit_id' => $produit->id, 'localite_id' => $bouake->id, 'montant' => 3000]);
        FraisLivraisonProduit::create(['produit_id' => $produit->id, 'localite_id' => $korhogo->id, 'montant' => 3500]);

        $this->seed(LocaliteSeeder::class);

        $bouna = Localite::where('nom', 'Bouna')->firstOrFail();
        $this->assertSame(TYPE_LOCALITE_VILLE, $bouna->type);
        $this->assertEquals(3500, FraisLivraisonProduit::where('produit_id', $produit->id)->where('localite_id', $bouna->id)->value('montant'));

        // Une commande vers la nouvelle ville passe, avec ce tarif.
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client, 'Bouna');
        $id = $this->actingAs($this->creerCommercial())->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');
        $this->assertEquals(3500, \App\Models\Commande::withoutGlobalScopes()->findOrFail($id)->frais_livraison);
    }

    public function test_les_exclusions_existantes_ne_sont_pas_touchees_et_le_seeder_est_rejouable(): void
    {
        $this->retirerVilles(['Bouna']);

        // Produit livré seulement à Abidjan : il ne doit pas s'ouvrir aux villes.
        $abidjanSeulement = $this->creerProduitPhysique(['nom_produit' => 'Abidjan seulement']);
        // Produit qui exclut volontairement Daloa.
        $produit = $this->creerProduitPhysique();
        $daloa = Localite::where('nom', 'Daloa')->firstOrFail();
        FraisLivraisonProduit::create(['produit_id' => $produit->id, 'localite_id' => Localite::where('nom', 'Man')->value('id'), 'montant' => 3000]);

        $avant = Localite::count();
        $this->seed(LocaliteSeeder::class);
        $this->seed(LocaliteSeeder::class);

        $this->assertSame($avant + 1, Localite::count());
        $this->assertFalse(FraisLivraisonProduit::where('produit_id', $produit->id)->where('localite_id', $daloa->id)->exists());
        $this->assertFalse(FraisLivraisonProduit::where('produit_id', $abidjanSeulement->id)
            ->whereHas('localite', fn ($q) => $q->where('type', TYPE_LOCALITE_VILLE))->exists());
        $this->assertSame(1, FraisLivraisonProduit::where('produit_id', $produit->id)
            ->where('localite_id', Localite::where('nom', 'Bouna')->value('id'))->count());
    }
}
