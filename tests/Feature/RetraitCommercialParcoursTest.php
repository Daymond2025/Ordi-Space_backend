<?php

namespace Tests\Feature;

use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\JournalAudit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Portefeuille d'un commercial et retraits : un retrait marqué payé est déduit
 * partout (application, admin, comptabilité), une demande en attente est
 * visible, la validation est protégée, et les écarts sont détectés et corrigés.
 */
class RetraitCommercialParcoursTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function en(User $u): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($u);
    }

    private function commercialAvec(float $montant): User
    {
        $u = $this->creerCommercial();
        Commercial::find($u->id)->crediterPortefeuille($montant, 'Commande validée', null, null, null);

        return $u;
    }

    private function demander(User $u, int $montant): DemandeRetrait
    {
        $this->en($u)->postJson('/api/v1/commercial/espace/retraits', ['montant' => $montant, 'operateur' => 'Wave', 'telephone' => '0700000000'])->assertCreated();

        return DemandeRetrait::where('user_id', $u->id)->latest('id')->first();
    }

    private function portefeuille(User $u): array
    {
        return $this->en($u)->getJson('/api/v1/commercial/espace/portefeuille?periode=tout')->assertOk()->json('data');
    }

    public function test_15000_retrait_de_5000_marque_paye_il_reste_10000_partout(): void
    {
        $u = $this->commercialAvec(15000);
        $admin = $this->creerAdmin();
        $r = $this->demander($u, 5000);

        // En attente : encore à lui (pas payé), mais réservé et affiché comme tel.
        $p = $this->portefeuille($u);
        $this->assertEquals([15000, 5000, 10000], [$p['solde'], $p['en_cours_de_retrait'], $p['disponible']]);
        $liste = $this->en($admin)->getJson('/api/v1/admin/retraits?role=commercial')->assertOk();
        $this->assertEquals(15000, $liste->json('data.retraits.data.0.solde_portefeuille'));

        $this->en($admin)->postJson("/api/v1/admin/retraits/{$r->id}/valider", ['reference' => 'TX1'])->assertOk();

        $p = $this->portefeuille($u);
        $this->assertEquals([10000, 0, 10000, 15000, 5000, 0], [$p['solde'], $p['en_cours_de_retrait'], $p['disponible'], $p['total_gagne'], $p['total_retire'], $p['total_repris']]);
        $this->en($admin)->getJson("/api/v1/admin/commerciaux/{$u->id}/portefeuille")->assertOk()
            ->assertJsonPath('data.solde', 10000)->assertJsonPath('data.controle.coherent', true);
        $commerciaux = collect($this->en($admin)->getJson('/api/v1/admin/comptabilite/engagements')->json('data.a_payer'))->firstWhere('cle', 'commerciaux');
        $this->assertEquals(10000, $commerciaux['montant']);
    }

    public function test_tout_retirer_laisse_zero(): void
    {
        $u = $this->commercialAvec(5000);
        $r = $this->demander($u, 5000);
        $this->en($this->creerAdmin())->postJson("/api/v1/admin/retraits/{$r->id}/valider", ['reference' => 'TX2'])->assertOk();

        $p = $this->portefeuille($u);
        $this->assertEquals([0, 0], [$p['solde'], $p['disponible']]);
    }

    public function test_un_retrait_ne_peut_pas_etre_paye_deux_fois(): void
    {
        $u = $this->commercialAvec(15000);
        $admin = $this->creerAdmin();
        $r = $this->demander($u, 5000);

        $this->en($admin)->postJson("/api/v1/admin/retraits/{$r->id}/valider", ['reference' => 'TX1'])->assertOk();
        $this->en($admin)->postJson("/api/v1/admin/retraits/{$r->id}/valider", ['reference' => 'TX1'])->assertStatus(422);
        $this->assertEquals(10000, (float) Commercial::find($u->id)->solde_portefeuille);
    }

    public function test_paiement_refuse_si_la_commission_a_ete_reprise_depuis_la_demande(): void
    {
        $u = $this->commercialAvec(15000);
        $r = $this->demander($u, 10000);
        Commercial::find($u->id)->debiterPortefeuille(8000, 'Commande annulée', null, null, null);

        $this->en($this->creerAdmin())->postJson("/api/v1/admin/retraits/{$r->id}/valider", ['reference' => 'TX3'])
            ->assertStatus(422)->assertJsonPath('error.fields.statut.0', fn ($m) => str_contains($m, '7 000'));
        $this->assertEquals(7000, (float) Commercial::find($u->id)->solde_portefeuille);
        $this->assertSame(STATUT_RETRAIT_EN_ATTENTE, $r->fresh()->statut);
    }

    public function test_un_retrait_paye_jamais_deduit_est_detecte_et_corrige(): void
    {
        $u = $this->commercialAvec(15000);
        // Ancien retrait payé sans débit (l'écart signalé par l'administratrice).
        DemandeRetrait::create(['user_id' => $u->id, 'montant' => 5000, 'operateur' => 'Wave', 'telephone' => '0700000000', 'statut' => STATUT_RETRAIT_VALIDE, 'reference' => 'ANCIEN', 'traite_le' => now()]);
        $admin = $this->creerAdmin();

        $controle = $this->en($admin)->getJson('/api/v1/admin/commerciaux/portefeuilles/controle')->assertOk();
        $controle->assertJsonPath('data.coherent', false)->assertJsonPath('data.anomalies.0.id', $u->id)
            ->assertJsonPath('data.anomalies.0.controle.retraits_payes_non_deduits', 5000);

        $this->en($admin)->postJson("/api/v1/admin/commerciaux/{$u->id}/portefeuille/corriger")->assertOk()
            ->assertJsonPath('data.solde', 10000)->assertJsonPath('data.controle.coherent', true);
        $this->en($admin)->getJson('/api/v1/admin/commerciaux/portefeuilles/controle')->assertJsonPath('data.coherent', true);
        $this->assertTrue(JournalAudit::where('action', ACTION_PORTEFEUILLE_COMMERCIAL_CORRIGE)->exists());
        $this->assertEquals(10000, $this->portefeuille($u)['solde']);
    }
}
