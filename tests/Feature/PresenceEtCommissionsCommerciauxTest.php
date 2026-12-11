<?php

namespace Tests\Feature;

use App\Models\CanalVente;
use App\Models\Commande;
use App\Models\Commercial;
use App\Models\LigneCommande;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Présence « en ligne » des commerciaux (activité API récente, distincte du
 * statut du compte) et rapport des commissions interne / indépendant du
 * tableau de bord Admin.
 */
class PresenceEtCommissionsCommerciauxTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_un_appel_api_marque_le_commercial_en_ligne_puis_il_passe_hors_ligne(): void
    {
        $admin = $this->creerAdmin();
        $commercial = $this->creerCommercial();
        $this->assertNull($commercial->fresh()->derniere_activite);

        // Le commercial utilise son app (n'importe quel appel authentifié).
        $this->actingAs($commercial)->getJson('/api/v1/moi/profil')->assertOk();
        $this->assertNotNull($commercial->fresh()->derniere_activite);

        $ligne = collect($this->actingAs($admin)->getJson('/api/v1/coordinateur/commerciaux')->assertOk()->json('data'))
            ->firstWhere('user_id', $commercial->id);
        $this->assertTrue($ligne['en_ligne']);
        $this->assertTrue($ligne['actif']);

        $this->actingAs($admin)->getJson("/api/v1/coordinateur/commerciaux/{$commercial->id}")->assertOk()
            ->assertJsonPath('data.en_ligne', true);
        $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/tableau-de-bord')->assertOk()
            ->assertJsonPath('data.presence.en_ligne', 1)
            ->assertJsonPath('data.presence.recents.0.user_id', $commercial->id);

        // Sans activité depuis plus de 2 minutes : hors ligne (compte toujours actif).
        Carbon::setTestNow(now()->addMinutes(3));
        $ligne = collect($this->actingAs($admin)->getJson('/api/v1/coordinateur/commerciaux')->json('data'))->firstWhere('user_id', $commercial->id);
        $this->assertFalse($ligne['en_ligne']);
        $this->assertTrue($ligne['actif']);
    }

    public function test_l_activite_n_est_ecrite_qu_une_fois_par_minute(): void
    {
        $commercial = $this->creerCommercial();
        $this->actingAs($commercial)->getJson('/api/v1/moi/profil');
        $premiere = $commercial->fresh()->derniere_activite;

        Carbon::setTestNow(now()->addSeconds(20));
        $this->actingAs($commercial->fresh())->getJson('/api/v1/moi/profil');
        $this->assertEquals($premiere, $commercial->fresh()->derniere_activite);

        Carbon::setTestNow(now()->addSeconds(70));
        $this->actingAs($commercial->fresh())->getJson('/api/v1/moi/profil');
        $this->assertTrue($commercial->fresh()->derniere_activite->gt($premiere));
    }

    public function test_commissions_par_categorie_et_par_commercial(): void
    {
        $admin = $this->creerAdmin();
        $interne = $this->creerCommercial();
        Commercial::where('user_id', $interne->id)->update(['categorie_commercial' => CATEGORIE_COMMERCIAL_INTERNE]);
        $independant = $this->creerCommercial();
        Commercial::where('user_id', $independant->id)->update(['categorie_commercial' => CATEGORIE_COMMERCIAL_INDEPENDANT]);

        $vendre = function (User $commercial, int $quantite, string $statut = STATUT_COMMANDE_VALIDEE) {
            $produit = $this->creerProduitPhysique(['prix' => 100000]);
            $commande = Commande::create([
                'client_id' => $this->creerClient()->id,
                'commercial_id' => $commercial->id,
                'canal_vente_id' => CanalVente::firstOrCreate(['nom_canal' => 'Boutique en ligne'])->id,
                'statut_commande' => $statut,
                'montant_total' => 100000 * $quantite,
                'date_commande' => now(),
            ]);
            LigneCommande::create(['commande_id' => $commande->id, 'produit_id' => $produit->id, 'quantite' => $quantite, 'prix_unitaire' => 100000]);
        };

        $vendre($interne, 3);          // 3 × 1 000 F
        $vendre($independant, 2);      // 2 × 2 500 F
        $vendre($independant, 1, STATUT_COMMANDE_ANNULEE); // ne compte pas

        $rapport = $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/commissions?periode=mois')->assertOk()->json('data');

        $this->assertEquals(3000, $rapport['par_categorie']['interne']['commission_generee']);
        $this->assertEquals(1000, $rapport['par_categorie']['interne']['commission_par_produit']);
        $this->assertSame(3, $rapport['par_categorie']['interne']['produits_vendus']);
        $this->assertEquals(5000, $rapport['par_categorie']['independant']['commission_generee']);
        $this->assertEquals(2500, $rapport['par_categorie']['independant']['commission_par_produit']);
        $this->assertSame(2500, $rapport['par_categorie']['independant']['taux_reference']);
        $this->assertEquals(8000, $rapport['totaux']['commission_generee']);

        $parCommercial = collect($rapport['par_commercial']);
        $this->assertSame($independant->id, $parCommercial->first()['user_id']); // trié par commission générée
        $this->assertSame(1, $parCommercial->firstWhere('user_id', $independant->id)['ventes']);
        $this->assertEquals(1000, $parCommercial->firstWhere('user_id', $interne->id)['taux_reference']);

        $this->actingAs($this->creerAdminRestreint(['clients']))->getJson('/api/v1/admin/commerciaux/commissions')->assertForbidden();
    }
}
