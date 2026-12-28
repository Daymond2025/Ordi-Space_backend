<?php

namespace Tests\Feature;

use App\Models\Fournisseur;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Bouton « Payer » d'un fournisseur : portefeuille + dettes du stock réglés en une fois. */
class PaiementFournisseurTest extends TestCase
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

    /** @return array{0: Fournisseur, 1: TransactionPortefeuilleFournisseur, 2: StockDetteFournisseur} */
    private function fournisseurAvecDettes(): array
    {
        $produit = $this->creerProduitPhysique();
        $f = Fournisseur::findOrFail($produit->fournisseur_id);
        $credit = TransactionPortefeuilleFournisseur::create([
            'fournisseur_id' => $f->user_id, 'type' => TYPE_TRANSACTION_PORTEFEUILLE_CREDIT, 'montant' => 300000,
            'motif' => 'Vente', 'statut' => STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE, 'solde_apres' => 300000, 'date_transaction' => now(),
        ]);
        $f->update(['solde_portefeuille' => 300000]);
        $dette = StockDetteFournisseur::create(['fournisseur_id' => $f->user_id, 'origine' => 'achat', 'montant' => 50000]);

        return [$f, $credit, $dette];
    }

    public function test_payer_regle_portefeuille_et_dettes_du_stock(): void
    {
        [$f, $credit, $dette] = $this->fournisseurAvecDettes();
        $admin = $this->creerAdmin();

        $this->en($admin)->getJson("/api/v1/fournisseurs/{$f->user_id}/a-payer")->assertOk()
            ->assertJsonPath('data.portefeuille', 300000)->assertJsonPath('data.dettes_stock', 50000)
            ->assertJsonPath('data.total', 350000)->assertJsonPath('data.stock_reglable', true);

        $this->en($admin)->postJson("/api/v1/fournisseurs/{$f->user_id}/payer", ['mode_paiement' => 'Wave', 'reference_paiement' => 'TX-42'])
            ->assertOk()->assertJsonPath('data.total', 350000);

        $this->assertEquals(0, (float) $f->fresh()->solde_portefeuille);
        $this->assertSame(STATUT_TRANSACTION_PORTEFEUILLE_PAYE, $credit->fresh()->statut);
        $this->assertTrue(TransactionPortefeuilleFournisseur::where('fournisseur_id', $f->user_id)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->where('montant', 300000)->exists());
        $this->assertSame('payee', $dette->fresh()->statut);
        $this->assertSame('Wave', $dette->fresh()->mode_paiement);

        // Plus rien à payer : le deuxième clic est refusé, la comptabilité ne le compte plus.
        $this->en($admin)->postJson("/api/v1/fournisseurs/{$f->user_id}/payer", ['mode_paiement' => 'Wave'])->assertStatus(422);
        $aPayer = collect($this->en($admin)->getJson('/api/v1/admin/comptabilite/engagements')->assertOk()->json('data.a_payer'));
        $this->assertEquals(0, $aPayer->firstWhere('cle', 'fournisseurs')['montant']);
        $this->assertEquals(0, $aPayer->firstWhere('cle', 'achats_stock')['montant']);
    }

    public function test_sans_acces_finance_seul_le_portefeuille_est_paye(): void
    {
        [$f, , $dette] = $this->fournisseurAvecDettes();
        $admin = $this->creerAdminRestreint(['fournisseurs']);

        $this->en($admin)->getJson("/api/v1/fournisseurs/{$f->user_id}/a-payer")->assertOk()
            ->assertJsonPath('data.total', 300000)->assertJsonPath('data.stock_reglable', false);
        $this->en($admin)->postJson("/api/v1/fournisseurs/{$f->user_id}/payer", ['mode_paiement' => 'Espèces'])
            ->assertOk()->assertJsonPath('data.dettes_stock', 0);
        $this->assertSame('due', $dette->fresh()->statut);
    }

    public function test_mode_de_paiement_obligatoire(): void
    {
        [$f] = $this->fournisseurAvecDettes();
        $this->en($this->creerAdmin())->postJson("/api/v1/fournisseurs/{$f->user_id}/payer", [])
            ->assertStatus(422)->assertJsonStructure(['error' => ['fields' => ['mode_paiement']]]);
    }
}
