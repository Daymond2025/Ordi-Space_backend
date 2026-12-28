<?php

namespace Tests\Feature;

use App\Models\AchatExterne;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\ImageProduit;
use App\Models\JournalAudit;
use App\Models\Produit;
use App\Models\Stock\StockProduit;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Suppression définitive d'un fournisseur : tout part, sauf l'historique des commandes et l'argent déjà passé. */
class SuppressionFournisseurTest extends TestCase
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

    public function test_supprime_le_fournisseur_et_garde_les_commandes_et_l_argent(): void
    {
        $vendu = $this->creerProduitPhysique();
        $fournisseur = Fournisseur::findOrFail($vendu->fournisseur_id);
        $invendu = $this->creerProduitPhysique(['fournisseur_id' => $fournisseur->user_id, 'nom_produit' => 'Jamais vendu']);
        ImageProduit::create(['produit_id' => $invendu->id, 'url_image' => 'produits/x.jpg', 'ordre_affichage' => 0]);
        $ligne = $this->creerAchatLivre($this->creerClient(), $vendu);
        $credit = TransactionPortefeuilleFournisseur::create([
            'fournisseur_id' => $fournisseur->user_id, 'type' => TYPE_TRANSACTION_PORTEFEUILLE_DEBIT, 'montant' => 100000,
            'motif' => 'Paiement', 'commande_id' => $ligne->commande_id, 'solde_apres' => 0, 'date_transaction' => now(),
        ]);
        $externe = AchatExterne::create([
            'produit_id' => $vendu->id, 'fournisseur_id' => $fournisseur->user_id, 'montant_vente' => 200000,
            'taux_commission_applique' => 10, 'commission_due' => 20000, 'statut' => STATUT_ACHAT_EXTERNE_PAYE, 'date_vente' => now(),
        ]);
        $fournisseur->update(['solde_portefeuille' => 0]);

        $admin = $this->creerAdmin();
        $this->en($admin)->getJson("/api/v1/fournisseurs/{$fournisseur->user_id}/suppression")->assertOk()
            ->assertJsonPath('data.produits_supprimes', 1)->assertJsonPath('data.produits_retires', 1)
            ->assertJsonPath('data.commandes_gardees', 1)->assertJsonPath('data.blocages', []);

        $this->en($admin)->deleteJson("/api/v1/fournisseurs/{$fournisseur->user_id}", ['confirmation' => 'autre nom'])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['confirmation']]]);

        $this->en($admin)->deleteJson("/api/v1/fournisseurs/{$fournisseur->user_id}", ['confirmation' => 'fournisseur test'])
            ->assertOk()->assertJsonPath('data.produits_supprimes', 1);

        // Compte, fiche et produit jamais vendu : effacés.
        $this->assertNull(User::find($fournisseur->user_id));
        $this->assertNull(Fournisseur::find($fournisseur->user_id));
        $this->assertNull(Produit::withTrashed()->find($invendu->id));
        $this->assertSame(0, ImageProduit::where('produit_id', $invendu->id)->count());
        $this->assertFalse(StockProduit::where('produit_id', $invendu->id)->exists());

        // Commande du client et produit vendu (retiré) : gardés. Argent passé : gardé, sans fournisseur.
        $this->assertNotNull(Commande::find($ligne->commande_id));
        $this->assertTrue(Produit::withTrashed()->find($vendu->id)->trashed());
        $this->assertNotNull($credit->fresh());
        $this->assertNull($credit->fresh()->fournisseur);
        $this->assertNotNull($externe->fresh());

        // Le détail de la commande s'affiche toujours (produit retiré, sans fournisseur).
        $this->en($admin)->getJson("/api/v1/admin/commandes/{$ligne->commande_id}")->assertOk();

        // Plus dans la liste, plus de fiche.
        $this->en($admin)->getJson("/api/v1/fournisseurs/{$fournisseur->user_id}")->assertNotFound();
        $this->assertTrue(JournalAudit::where('action', ACTION_FOURNISSEUR_SUPPRIME)->exists());
        // La comptabilité se calcule toujours.
        foreach (['synthese', 'ventes', 'journal', 'tresorerie', 'engagements', 'accueil'] as $ecran) {
            $this->en($admin)->getJson("/api/v1/admin/comptabilite/{$ecran}")->assertOk();
        }
    }

    public function test_refuse_tant_qu_il_reste_quelque_chose_a_regler(): void
    {
        $produit = $this->creerProduitPhysique();
        $fournisseur = Fournisseur::findOrFail($produit->fournisseur_id);
        $ligne = $this->creerAchatLivre($this->creerClient(), $produit);
        Commande::find($ligne->commande_id)->updateQuietly(['statut_commande' => STATUT_COMMANDE_EN_LIVRAISON]);
        $fournisseur->update(['solde_portefeuille' => 50000]);

        $admin = $this->creerAdmin();
        $blocages = $this->en($admin)->getJson("/api/v1/fournisseurs/{$fournisseur->user_id}/suppression")->assertOk()->json('data.blocages');
        $this->assertCount(2, $blocages);

        $this->en($admin)->deleteJson("/api/v1/fournisseurs/{$fournisseur->user_id}", ['confirmation' => 'Fournisseur Test'])->assertStatus(422);
        $this->assertNotNull(Fournisseur::find($fournisseur->user_id));
    }

    public function test_compte_de_test_efface_tout_meme_l_argent_du_et_les_commandes(): void
    {
        $produit = $this->creerProduitPhysique();
        $fournisseur = Fournisseur::findOrFail($produit->fournisseur_id);
        $livree = $this->creerAchatLivre($this->creerClient(), $produit);
        $enCours = $this->creerAchatLivre($this->creerClient(), $produit);
        Commande::find($enCours->commande_id)->updateQuietly(['statut_commande' => STATUT_COMMANDE_EN_LIVRAISON]);
        $credit = TransactionPortefeuilleFournisseur::create([
            'fournisseur_id' => $fournisseur->user_id, 'type' => TYPE_TRANSACTION_PORTEFEUILLE_CREDIT, 'montant' => 300000,
            'motif' => 'Vente', 'commande_id' => $livree->commande_id, 'solde_apres' => 300000, 'date_transaction' => now(),
        ]);
        $externe = AchatExterne::create([
            'produit_id' => $produit->id, 'fournisseur_id' => $fournisseur->user_id, 'montant_vente' => 200000,
            'taux_commission_applique' => 10, 'commission_due' => 20000, 'statut' => STATUT_ACHAT_EXTERNE_EN_ATTENTE, 'date_vente' => now(),
        ]);
        $fournisseur->update(['solde_portefeuille' => 300000]);

        $admin = $this->creerAdmin();
        $apercu = $this->en($admin)->getJson("/api/v1/fournisseurs/{$fournisseur->user_id}/suppression")->assertOk()->json('data');
        $this->assertNotEmpty($apercu['blocages']);
        $this->assertSame([], $apercu['blocages_compte_test']);
        $this->assertEquals(300000, $apercu['argent_annule']);
        $this->assertSame(2, $apercu['commandes_gardees']);

        // Sans la case : refusé.
        $this->en($admin)->deleteJson("/api/v1/fournisseurs/{$fournisseur->user_id}", ['confirmation' => 'Fournisseur Test'])->assertStatus(422);

        $this->en($admin)->deleteJson("/api/v1/fournisseurs/{$fournisseur->user_id}", ['confirmation' => 'Fournisseur Test', 'compte_test' => true])
            ->assertOk()->assertJsonPath('data.commandes_effacees', 2)->assertJsonPath('data.produits_supprimes', 1);

        $this->assertNull(User::find($fournisseur->user_id));
        $this->assertNull(Commande::withoutGlobalScopes()->find($livree->commande_id));
        $this->assertNull(Commande::withoutGlobalScopes()->find($enCours->commande_id));
        $this->assertNull($credit->fresh());
        $this->assertNull($externe->fresh());
        $this->assertNull(Produit::withTrashed()->find($produit->id));
        $this->assertFalse(StockProduit::where('produit_id', $produit->id)->exists());

        foreach (['synthese', 'ventes', 'journal', 'tresorerie', 'engagements', 'accueil'] as $ecran) {
            $this->en($admin)->getJson("/api/v1/admin/comptabilite/{$ecran}")->assertOk();
        }
    }

    public function test_reserve_a_l_admin(): void
    {
        $produit = $this->creerProduitPhysique();
        $this->en($this->creerCoordinateur())->deleteJson("/api/v1/fournisseurs/{$produit->fournisseur_id}", ['confirmation' => 'Fournisseur Test'])->assertForbidden();
        $this->assertNotNull(Fournisseur::find($produit->fournisseur_id));
    }
}
