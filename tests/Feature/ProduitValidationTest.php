<?php

namespace Tests\Feature;

use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

class ProduitValidationTest extends TestCase
{
    use RefreshDatabase, InteragitAvecApi;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_le_coordinateur_modifie_le_prix_d_un_produit_en_attente(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $produit = $this->creerProduitPhysique(['statut_produit' => STATUT_PRODUIT_EN_ATTENTE, 'prix' => 100000]);

        $reponse = $this->actingAs($coordinateur)->patchJson("/api/v1/produits/{$produit->id}/prix", [
            'prix' => 120000,
        ]);

        $reponse->assertOk();
        $this->assertEquals(120000, $produit->fresh()->prix);
    }

    /**
     * Le menu d'actions (☰) permet de corriger le prix même après
     * publication — modifierPrix() n'est plus restreint par statut,
     * contrairement à valider() (cf. ProduitPolicy::modifierPrix()).
     */
    public function test_le_coordinateur_modifie_le_prix_d_un_produit_deja_valide(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $produit = $this->creerProduitPhysique(['statut_produit' => STATUT_PRODUIT_VALIDE, 'prix' => 100000]);

        $reponse = $this->actingAs($coordinateur)->patchJson("/api/v1/produits/{$produit->id}/prix", [
            'prix' => 120000,
        ]);

        $reponse->assertOk();
        $this->assertEquals(120000, $produit->fresh()->prix);
    }

    public function test_un_fournisseur_ne_peut_pas_modifier_le_prix_via_cet_endpoint(): void
    {
        $produit = $this->creerProduitPhysique(['statut_produit' => STATUT_PRODUIT_EN_ATTENTE, 'prix' => 100000]);
        $proprietaire = \App\Models\User::findOrFail($produit->fournisseur_id);

        $this->actingAs($proprietaire)->patchJson("/api/v1/produits/{$produit->id}/prix", [
            'prix' => 120000,
        ])->assertForbidden();
    }

    public function test_le_coordinateur_publie_un_produit_avec_prix_de_vente_et_commissions(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $produit = $this->creerProduitPhysique(['statut_produit' => STATUT_PRODUIT_EN_ATTENTE, 'prix' => 15000]);

        $reponse = $this->actingAs($coordinateur)->postJson("/api/v1/produits/{$produit->id}/publier", [
            'prix_vente' => 18000,
            'commission_agent' => 1500,
            'commission_apporteur' => 750,
        ]);

        $reponse->assertOk();
        $produit->refresh();
        $this->assertSame(STATUT_PRODUIT_VALIDE, $produit->statut_produit);
        $this->assertEquals(18000, $produit->prix_vente);
        $this->assertEquals(1500, $produit->commission_agent);
        $this->assertEquals(750, $produit->commission_apporteur);
        $this->assertEquals(15000, $produit->prix, 'le prix partenaire ne doit jamais être modifié par cet écran');
        $this->assertEquals(3000, $produit->commission_ordispace);
        $this->assertDatabaseHas('validations_produits', [
            'produit_id' => $produit->id, 'coordinateur_id' => $coordinateur->id, 'decision' => 'valide',
        ]);
    }

    public function test_publier_applique_les_valeurs_par_defaut_des_commissions(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $produit = $this->creerProduitPhysique(['statut_produit' => STATUT_PRODUIT_EN_ATTENTE, 'prix' => 15000]);

        $this->actingAs($coordinateur)->postJson("/api/v1/produits/{$produit->id}/publier", [
            'prix_vente' => 18000,
        ])->assertOk();

        $produit->refresh();
        $this->assertEquals(1000, $produit->commission_agent);
        $this->assertEquals(750, $produit->commission_apporteur); // 25% de 3000
    }

    public function test_le_coordinateur_fixe_la_commission_du_commercial_independant(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $produit = $this->creerProduitPhysique(['statut_produit' => STATUT_PRODUIT_EN_ATTENTE, 'prix' => 200000]);

        // Barème utilisé pour la marge estimée : mêmes montants que le calcul réel.
        $this->actingAs($coordinateur)->getJson('/api/v1/commissions-commerciaux/defaut')->assertOk()
            ->assertJsonPath('data.commission_commercial_interne', 1000)
            ->assertJsonPath('data.commission_commercial_independant', 2500);

        $this->postJson("/api/v1/produits/{$produit->id}/publier", ['prix_vente' => 240000, 'commission_commercial_independant' => 4000])->assertOk();
        $this->assertEquals(4000, $produit->fresh()->commission_commercial_independant);

        // Modifiable après publication, et vidable (retour au montant par défaut).
        $this->patchJson("/api/v1/produits/{$produit->id}/boutique", ['commission_commercial_independant' => 5000])->assertOk();
        $this->assertEquals(5000, $produit->fresh()->commission_commercial_independant);
        $this->patchJson("/api/v1/produits/{$produit->id}/boutique", ['commission_commercial_independant' => null])->assertOk();
        $this->assertNull($produit->fresh()->commission_commercial_independant);

        // Un fournisseur ne voit pas le barème.
        $this->actingAs($this->creerFournisseur())->getJson('/api/v1/commissions-commerciaux/defaut')->assertForbidden();
    }

    public function test_un_fournisseur_ne_peut_pas_publier(): void
    {
        $produit = $this->creerProduitPhysique(['statut_produit' => STATUT_PRODUIT_EN_ATTENTE]);
        $proprietaire = \App\Models\User::findOrFail($produit->fournisseur_id);

        $this->actingAs($proprietaire)->postJson("/api/v1/produits/{$produit->id}/publier", [
            'prix_vente' => 20000,
        ])->assertForbidden();
    }

    public function test_le_coordinateur_supprime_un_produit_sans_commande_associee(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $produit = $this->creerProduitPhysique();

        $this->actingAs($coordinateur)->deleteJson("/api/v1/produits/{$produit->id}")->assertOk();
        $this->assertNull(\App\Models\Produit::find($produit->id));
    }

    /**
     * Produit déjà commandé : il n'est plus refusé mais retiré de la
     * plateforme — invisible de tous les catalogues, l'historique des
     * commandes garde son nom.
     */
    public function test_un_produit_deja_commande_est_retire_de_la_plateforme(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $client = $this->creerClient();
        $produit = $this->creerProduitPhysique(['nom_produit' => 'HP Retiré']);
        $ligne = $this->creerAchatLivre($client, $produit);

        $this->actingAs($coordinateur)->deleteJson("/api/v1/produits/{$produit->id}")
            ->assertOk()->assertJsonPath('data.retire', true);

        $this->assertNull(\App\Models\Produit::find($produit->id));
        $this->assertSoftDeleted('produits', ['id' => $produit->id]);

        // Plus dans aucun catalogue (coordinateur « tous », client).
        $this->app['auth']->forgetGuards();
        $ids = collect($this->actingAs($coordinateur)->getJson('/api/v1/produits?statut=tous&per_page=200')->json('data.data'))->pluck('id');
        $this->assertFalse($ids->contains($produit->id));
        $this->app['auth']->forgetGuards();
        $ids = collect($this->actingAs($client)->getJson('/api/v1/produits?per_page=200')->json('data.data'))->pluck('id');
        $this->assertFalse($ids->contains($produit->id));
        $this->app['auth']->forgetGuards();
        $this->actingAs($client)->getJson("/api/v1/produits/{$produit->id}")->assertNotFound();

        // L'historique garde le produit (nom) et la fiche reste lisible en interne.
        $this->assertSame('HP Retiré', $ligne->fresh()->produit?->nom_produit);
        $this->app['auth']->forgetGuards();
        $this->actingAs($coordinateur)->getJson("/api/v1/produits/{$produit->id}")->assertOk();
    }

    /**
     * Menu ☰ "Supprimer" (app Fournisseur) — le fournisseur peut désormais
     * supprimer SON propre produit (ProduitPolicy::delete()), même garde-fou
     * "déjà commandé" que pour le Coordinateur.
     */
    public function test_un_fournisseur_peut_supprimer_son_propre_produit_sans_commande_associee(): void
    {
        $produit = $this->creerProduitPhysique();
        $proprietaire = \App\Models\User::findOrFail($produit->fournisseur_id);

        $this->actingAs($proprietaire)->deleteJson("/api/v1/produits/{$produit->id}")->assertOk();
        $this->assertNull(\App\Models\Produit::find($produit->id));
    }

    public function test_un_fournisseur_ne_peut_pas_supprimer_le_produit_d_un_autre_fournisseur(): void
    {
        $produit = $this->creerProduitPhysique();
        $autreFournisseur = $this->creerFournisseur();

        $this->actingAs($autreFournisseur)->deleteJson("/api/v1/produits/{$produit->id}")->assertForbidden();
        $this->assertNotNull(\App\Models\Produit::find($produit->id));
    }

    public function test_un_fournisseur_retire_son_produit_deja_commande(): void
    {
        $produit = $this->creerProduitPhysique();
        $proprietaire = \App\Models\User::findOrFail($produit->fournisseur_id);
        $client = $this->creerClient();
        $this->creerAchatLivre($client, $produit);

        $this->actingAs($proprietaire)->deleteJson("/api/v1/produits/{$produit->id}")->assertOk();
        $this->assertSoftDeleted('produits', ['id' => $produit->id]);
    }
}
