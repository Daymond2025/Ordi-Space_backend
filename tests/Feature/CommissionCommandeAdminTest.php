<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\NotificationOrdispace;
use App\Models\TransactionPortefeuilleCommercial;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Détail commande (Admin) : voir et modifier la commission du commercial. */
class CommissionCommandeAdminTest extends TestCase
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

    private function solde(User $commercial): float
    {
        return (float) \App\Models\Commercial::where('user_id', $commercial->id)->value('solde_portefeuille');
    }

    public function test_le_detail_affiche_la_commission_et_l_admin_la_fixe_avant_livraison(): void
    {
        $admin = $this->creerAdmin();
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial, 2);

        $this->en($admin)->getJson("/api/v1/admin/commandes/{$commande->id}")->assertOk()
            ->assertJsonPath('data.commission.applicable', true)
            ->assertJsonPath('data.commission.modifiable', true)
            ->assertJsonPath('data.commission.creditee', false)
            ->assertJsonPath('data.commission.montant', 2000)
            ->assertJsonPath('data.commission.calculee', 2000);

        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => 3500, 'motif' => 'Vente difficile'])
            ->assertOk()
            ->assertJsonPath('data.commission.montant', 3500)
            ->assertJsonPath('data.commission.manuelle', true)
            ->assertJsonPath('data.ecart_portefeuille', 0);
        $this->assertSame(0.0, $this->solde($commercial));

        // Le commercial est prévenu, avec le motif.
        $this->assertStringContainsString('Vente difficile', NotificationOrdispace::where('user_id', $commercial->id)
            ->where('type_notification', 'commission_modifiee')->value('contenu'));

        // À la livraison, c'est le montant fixé par l'Admin qui est versé, pas le barème.
        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();
        $this->assertSame(3500.0, $this->solde($commercial));
        $this->getJson("/api/v1/admin/commandes/{$commande->id}")->assertJsonPath('data.commission.creditee', true);
    }

    public function test_apres_livraison_le_portefeuille_est_ajuste_de_la_difference(): void
    {
        $admin = $this->creerAdmin();
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial);
        $this->en($admin)->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();
        $this->assertSame(1000.0, $this->solde($commercial));

        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => 1500])
            ->assertOk()->assertJsonPath('data.ecart_portefeuille', 500);
        $this->assertSame(1500.0, $this->solde($commercial));

        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => 800])
            ->assertOk()->assertJsonPath('data.ecart_portefeuille', -700);
        $this->assertSame(800.0, $this->solde($commercial));
        $this->assertSame(2, TransactionPortefeuilleCommercial::where('libelle', "Ajustement commission commande n°{$commande->id}")->count());

        // L'annulation reprend le montant réellement acquis (800), pas le crédit initial.
        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_ANNULEE])->assertOk();
        $this->assertSame(0.0, $this->solde($commercial));

        // Une fois reprise, la commission n'est plus modifiable.
        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => 1000])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['montant']]]);
    }

    public function test_une_baisse_ne_peut_pas_rendre_le_portefeuille_negatif(): void
    {
        $admin = $this->creerAdmin();
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial);
        $this->en($admin)->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();
        \App\Models\Commercial::where('user_id', $commercial->id)->update(['solde_portefeuille' => 200]);

        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => 0])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['montant']]]);
        $this->assertSame(200.0, $this->solde($commercial));
        $this->assertSame(1000.0, (float) $commande->fresh()->commission_commercial);
    }

    public function test_montant_invalide_refuse(): void
    {
        $commande = $this->commandeDe($this->creerCommercial());
        $this->en($this->creerAdmin())->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => -5])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['montant']]]);
    }
}
