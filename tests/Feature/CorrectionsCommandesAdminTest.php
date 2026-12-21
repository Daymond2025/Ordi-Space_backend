<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\Message;
use App\Models\NotificationOrdispace;
use App\Models\TransactionPortefeuilleCommercial;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Corrections de l'onglet Commandes de l'Admin :
 * - la commission du commercial n'est créditée qu'à la livraison (plus à la validation) ;
 * - l'annulation motivée notifie le commercial avec le motif ;
 * - la liste affiche la date et le lieu de livraison ;
 * - suppression définitive d'une commande (test, étude…).
 */
class CorrectionsCommandesAdminTest extends TestCase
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

    private function commandeDe(User $commercial, int $quantite = 1): Commande
    {
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $this->creerProduitPhysique()->id, 'quantite' => $quantite]],
        ])->assertCreated()->json('data.id');

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    private function credits(Commande $commande): int
    {
        return TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->where('type', 'credit')->count();
    }

    public function test_la_validation_ne_credite_plus_la_commission_seule_la_livraison_la_credite(): void
    {
        $commercial = $this->creerCommercial();
        $coordinateur = $this->creerCoordinateur();
        $commande = $this->commandeDe($commercial);

        $this->en($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/valider")->assertOk();
        $this->assertSame(0, $this->credits($commande));
        $this->assertDatabaseHas('commerciaux', ['user_id' => $commercial->id, 'solde_portefeuille' => 0]);

        foreach ([STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_REPORTEE] as $statut) {
            $this->en($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => $statut, 'motif' => 'Test'])->assertOk();
            $this->assertSame(0, $this->credits($commande), "Aucun crédit au statut {$statut}");
        }

        $this->en($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();

        $this->assertSame(1, $this->credits($commande));
        $this->assertDatabaseHas('commerciaux', ['user_id' => $commercial->id, 'solde_portefeuille' => 1000]);
        $this->assertSame('Commande livrée', TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->value('libelle'));
    }

    public function test_l_admin_qui_valide_ne_credite_pas_non_plus(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial);

        $this->en($this->creerAdmin())->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_VALIDEE])->assertOk();
        $this->assertSame(0, $this->credits($commande));

        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();
        $this->assertSame(1, $this->credits($commande));
    }

    public function test_validee_puis_annulee_ne_cree_aucun_mouvement(): void
    {
        $commercial = $this->creerCommercial();
        $coordinateur = $this->creerCoordinateur();
        $commande = $this->commandeDe($commercial);

        $this->en($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/valider")->assertOk();
        $this->en($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_ANNULEE])->assertOk();

        $this->assertSame(0, TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->count());
    }

    public function test_l_annulation_motivee_notifie_le_commercial_avec_le_motif(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial);

        $this->en($this->creerAdmin())->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_ANNULEE,
            'motif' => 'Le client a renoncé à son achat',
        ])->assertOk();

        $commande->refresh();
        $this->assertSame(STATUT_COMMANDE_ANNULEE, $commande->statut_commande);
        $this->assertSame('Le client a renoncé à son achat', $commande->motif_statut);

        $this->assertTrue(Message::where('commande_id', $commande->id)->where('contenu', 'like', 'Commande annulée. Motif : Le client a renoncé%')->exists());
        $this->assertTrue(NotificationOrdispace::where('user_id', $commercial->id)->where('type_notification', 'commande_annulee')
            ->where('contenu', 'like', '%Motif : Le client a renoncé à son achat%')->exists());
    }

    public function test_la_liste_affiche_la_date_et_le_lieu_de_livraison(): void
    {
        $commande = $this->commandeDe($this->creerCommercial());
        $commande->livraison->update(['date_livraison_prevue' => now()->addDays(2)->setTime(10, 0)]);

        $ligne = collect($this->en($this->creerAdmin())->getJson('/api/v1/admin/commandes?per_page=50')->assertOk()->json('data.commandes.data'))
            ->firstWhere('id', $commande->id);

        $this->assertSame('Cocody', $ligne['livraison']['localite']);
        $this->assertNotNull($ligne['livraison']['date_prevue']);
    }

    public function test_l_admin_supprime_definitivement_une_commande_et_le_stock_revient(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial, 2);
        $produit = $commande->lignes()->first()->produit;
        $stockAvant = $produit->fresh()->quantite_stock;
        $admin = $this->creerAdmin();

        // Garde-fou : le numéro de la commande est exigé.
        $this->en($admin)->deleteJson("/api/v1/admin/commandes/{$commande->id}", ['confirmation' => '999999'])->assertStatus(422);
        $this->assertDatabaseHas('commandes', ['id' => $commande->id]);

        $this->deleteJson("/api/v1/admin/commandes/{$commande->id}", ['confirmation' => (string) $commande->id])->assertOk();

        $this->assertDatabaseMissing('commandes', ['id' => $commande->id]);
        $this->assertDatabaseMissing('lignes_commande', ['commande_id' => $commande->id]);
        $this->assertDatabaseMissing('livraisons', ['commande_id' => $commande->id]);
        $this->assertDatabaseMissing('messages', ['commande_id' => $commande->id]);
        $this->assertSame($stockAvant + 2, $produit->fresh()->quantite_stock);
        $this->assertDatabaseMissing('notifications_ordispace', ['lien' => "/commande/{$commande->id}"]);
    }

    public function test_supprimer_une_commande_livree_reprend_la_commission_du_commercial(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial);
        // Livrée sans paiement fournisseur (cas d'une commande de test).
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();
        $commande->refresh();
        $commande->forceFill(['commissions_fournisseurs_versees' => false])->saveQuietly();
        $this->assertDatabaseHas('commerciaux', ['user_id' => $commercial->id, 'solde_portefeuille' => 1000]);

        $this->en($this->creerAdmin())->deleteJson("/api/v1/admin/commandes/{$commande->id}", ['confirmation' => (string) $commande->id])->assertOk();

        $this->assertDatabaseMissing('commandes', ['id' => $commande->id]);
        $this->assertDatabaseHas('commerciaux', ['user_id' => $commercial->id, 'solde_portefeuille' => 0]);
    }

    public function test_la_suppression_est_refusee_si_le_fournisseur_a_ete_paye(): void
    {
        $commande = $this->commandeDe($this->creerCommercial());
        $commande->forceFill(['commissions_fournisseurs_versees' => true])->saveQuietly();

        $this->en($this->creerAdmin())->deleteJson("/api/v1/admin/commandes/{$commande->id}", ['confirmation' => (string) $commande->id])
            ->assertStatus(422)->assertJsonPath('error.fields.commande.0', fn ($m) => str_contains($m, 'fournisseur a déjà été payé'));
        $this->assertDatabaseHas('commandes', ['id' => $commande->id]);
    }

    public function test_seul_l_admin_peut_supprimer(): void
    {
        $commande = $this->commandeDe($this->creerCommercial());

        $this->en($this->creerCoordinateur())->deleteJson("/api/v1/admin/commandes/{$commande->id}", ['confirmation' => (string) $commande->id])->assertForbidden();
        $this->assertDatabaseHas('commandes', ['id' => $commande->id]);
    }
}
