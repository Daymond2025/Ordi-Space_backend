<?php

namespace Tests\Feature;

use App\Models\CanalVente;
use App\Models\Commande;
use App\Models\Commercial;
use App\Models\LigneCommande;
use App\Models\User;
use App\Services\PerformanceCommerciaux;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * GET /admin/commerciaux/performance — métriques par commercial, score,
 * classement, objectifs (mensuels proratisés) et comparaison avec la période
 * précédente ; PUT /admin/commerciaux/objectifs et PATCH …/{commercial}/objectif.
 */
class AdminPerformanceCommerciauxTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        // Milieu de mois fixe : périodes et proratisations prévisibles.
        Carbon::setTestNow('2026-12-15 12:00:00');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function commande(User $commercial, string $statut, float $montant, string $date, ?User $client = null, int $quantite = 1): Commande
    {
        $client ??= $this->creerClient();
        $produit = $this->creerProduitPhysique(['prix' => $montant]);
        $commande = Commande::create([
            'client_id' => $client->id,
            'commercial_id' => $commercial->id,
            'canal_vente_id' => CanalVente::firstOrCreate(['nom_canal' => 'Boutique en ligne'])->id,
            'statut_commande' => $statut,
            'montant_total' => $montant,
            'date_commande' => $date,
        ]);
        LigneCommande::create(['commande_id' => $commande->id, 'produit_id' => $produit->id, 'quantite' => $quantite, 'prix_unitaire' => $montant]);

        return $commande;
    }

    private function nommer(User $user, string $nom): User
    {
        $user->update(['nom' => $nom, 'prenom' => null]);

        return $user;
    }

    public function test_metriques_classement_et_statuts_sur_le_mois(): void
    {
        $admin = $this->creerAdmin();
        $fort = $this->nommer($this->creerCommercial(), 'Fort');
        $moyen = $this->nommer($this->creerCommercial(), 'Moyen');
        $inactif = $this->nommer($this->creerCommercial(), 'Inactif');
        $this->creerAgentIa(); // jamais dans le classement

        // Fort : 3 ventes (dont 1 livrée, 2 produits sur une), 1 annulée, 1 en attente — 2 clients.
        $client = $this->creerClient();
        $this->commande($fort, STATUT_COMMANDE_LIVREE, 300000, '2026-12-02', $client, 2);
        $this->commande($fort, STATUT_COMMANDE_VALIDEE, 200000, '2026-12-05', $client);
        $this->commande($fort, STATUT_COMMANDE_EN_LIVRAISON, 100000, '2026-12-10');
        $this->commande($fort, STATUT_COMMANDE_ANNULEE, 50000, '2026-12-11');
        $this->commande($fort, STATUT_COMMANDE_EN_ATTENTE, 80000, '2026-12-12');
        // Mois précédent : base de comparaison (300 000 → évolution +100 %).
        $this->commande($fort, STATUT_COMMANDE_LIVREE, 300000, '2026-11-20');
        // Moyen : 1 vente, 1 annulée.
        $this->commande($moyen, STATUT_COMMANDE_VALIDEE, 100000, '2026-12-03');
        $this->commande($moyen, STATUT_COMMANDE_ANNULEE, 100000, '2026-12-04');

        $reponse = $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/performance?periode=mois')->assertOk();
        $classement = collect($reponse->json('data.classement'));

        $this->assertSame(['Fort', 'Moyen', 'Inactif'], $classement->pluck('nom')->all());
        $this->assertSame([1, 2, 3], $classement->pluck('rang')->all());

        $f = $classement->firstWhere('nom', 'Fort');
        $this->assertSame(5, $f['commandes_envoyees']);
        $this->assertSame(3, $f['ventes']);
        $this->assertSame(1, $f['livrees']);
        $this->assertSame(1, $f['annulees']);
        $this->assertSame(1, $f['en_attente']);
        $this->assertEquals(600000, $f['chiffre_affaires']);
        $this->assertEquals(200000, $f['panier_moyen']);
        $this->assertEquals(0.6, $f['taux_conversion']);
        $this->assertEquals(0.2, $f['taux_annulation']);
        $this->assertSame(4, $f['produits_vendus']);
        $this->assertSame(2, $f['clients_servis']);
        $this->assertEquals(1.0, $f['evolution_ca']);
        $this->assertSame(1, $f['ventes_precedentes']);
        $this->assertGreaterThan(0, $f['commission']);
        // Objectif interne par défaut : 20 ventes / mois → 3/20 ; mi-mois (≈ 47 % écoulé) : sous la performance.
        $this->assertSame(20, $f['objectif']['ventes']);
        $this->assertEquals(0.15, $f['objectif']['progression']);
        $this->assertSame('sous_performance', $f['statut_performance']);

        $this->assertSame('inactif', $classement->firstWhere('nom', 'Inactif')['statut_performance']);
        $this->assertSame(0, $classement->firstWhere('nom', 'Inactif')['score']);
        $this->assertGreaterThan($classement->firstWhere('nom', 'Moyen')['score'], $f['score']);

        $reponse->assertJsonPath('data.equipe.commerciaux', 3)
            ->assertJsonPath('data.equipe.actifs', 2)
            ->assertJsonPath('data.equipe.ventes', 4)
            ->assertJsonPath('data.series.granularite', 'jour')
            ->assertJsonPath('data.periode.jours', 31);
        $this->assertEquals(700000, $reponse->json('data.equipe.chiffre_affaires'));
        $this->assertCount(31, $reponse->json('data.series.ca'));
    }

    public function test_objectifs_par_defaut_et_individuels(): void
    {
        $admin = $this->creerAdmin();
        $commercial = $this->creerCommercial();
        foreach (['2026-12-01', '2026-12-02', '2026-12-03'] as $date) {
            $this->commande($commercial, STATUT_COMMANDE_VALIDEE, 100000, $date);
        }

        // Objectif individuel : 3 ventes / mois → atteint.
        $this->actingAs($admin)->patchJson("/api/v1/admin/commerciaux/{$commercial->id}/objectif", [
            'objectif_ventes_mensuel' => 3, 'objectif_ca_mensuel' => null,
        ])->assertOk();

        $ligne = $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/performance?periode=mois')->json('data.classement.0');
        $this->assertTrue($ligne['objectif']['personnalise']);
        $this->assertSame('objectif_atteint', $ligne['statut_performance']);

        // Retour à l'objectif de catégorie, modifié par l'Admin : 6 ventes et 600 000 F / mois.
        $this->actingAs($admin)->patchJson("/api/v1/admin/commerciaux/{$commercial->id}/objectif", [
            'objectif_ventes_mensuel' => null, 'objectif_ca_mensuel' => null,
        ])->assertOk();
        $this->actingAs($admin)->putJson('/api/v1/admin/commerciaux/objectifs', [
            'interne' => ['ventes' => 6, 'ca' => 600000],
            'independant' => ['ventes' => 4, 'ca' => 0],
        ])->assertOk()->assertJsonPath('data.interne.ventes', 6);

        $ligne = $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/performance?periode=mois')->json('data.classement.0');
        $this->assertFalse($ligne['objectif']['personnalise']);
        $this->assertEquals(0.5, $ligne['objectif']['progression']);
        $this->assertSame('en_bonne_voie', $ligne['statut_performance']);

        // Sur « tout », pas d'objectif : statut fondé sur le score.
        $ligne = $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/performance?periode=tout')->json('data.classement.0');
        $this->assertNull($ligne['objectif']['progression']);
        $this->assertSame('performant', $ligne['statut_performance']);
    }

    public function test_filtre_categorie_et_acces(): void
    {
        $admin = $this->creerAdmin();
        $interne = $this->creerCommercial();
        $independant = $this->creerCommercial();
        Commercial::where('user_id', $independant->id)->update(['categorie_commercial' => CATEGORIE_COMMERCIAL_INDEPENDANT]);

        $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/performance?categorie=independant')->assertOk()
            ->assertJsonCount(1, 'data.classement')->assertJsonPath('data.classement.0.user_id', $independant->id);

        $this->actingAs($admin)->getJson('/api/v1/admin/commerciaux/performance?periode=inconnue')->assertUnprocessable();
        $this->actingAs($this->creerAdminRestreint(['clients']))->getJson('/api/v1/admin/commerciaux/performance')->assertForbidden();
        $this->actingAs($interne)->getJson('/api/v1/admin/commerciaux/performance')->assertForbidden();
    }

    public function test_bornes_des_periodes(): void
    {
        $mois = PerformanceCommerciaux::bornes('mois');
        $this->assertSame('2026-12-01', $mois['debut']->toDateString());
        $this->assertSame('2026-11-30', $mois['precedent'][1]->toDateString());
        $this->assertSame('2026-11-01', PerformanceCommerciaux::bornes('mois_dernier')['debut']->toDateString());
        $this->assertNull(PerformanceCommerciaux::bornes('tout')['debut']);
    }
}
