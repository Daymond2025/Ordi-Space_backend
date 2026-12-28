<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Panorama du tableau de bord général : tous les modules, par période, selon les accès. */
class PanoramaAdminTest extends TestCase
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

    public function test_le_super_admin_voit_tous_les_modules(): void
    {
        $produit = $this->creerProduitPhysique();
        $this->creerAchatLivre($this->creerClient(), $produit);
        $enAttente = $this->creerAchatLivre($this->creerClient(), $produit);
        Commande::find($enAttente->commande_id)->updateQuietly(['statut_commande' => STATUT_COMMANDE_EN_ATTENTE]);

        foreach (\App\Services\PanoramaAdmin::PERIODES as $periode) {
            $r = $this->en($this->creerAdmin())->getJson("/api/v1/admin/statistiques/panorama?periode={$periode}")->assertOk();
            foreach (['periode', 'commandes', 'finance', 'livraisons', 'commerciaux', 'fournisseurs', 'clients', 'maintenance', 'stock', 'partenaires', 'activite_recente'] as $bloc) {
                $r->assertJsonPath("data.{$bloc}", fn ($v) => $v !== null);
            }
        }

        $d = $this->en($this->creerAdmin())->getJson('/api/v1/admin/statistiques/panorama?periode=30j')->assertOk()->json('data');
        $this->assertSame(2, $d['commandes']['periode']['total']);
        $this->assertSame(1, $d['commandes']['periode']['livrees']);
        $this->assertCount(30, $d['commandes']['courbe']);
        $this->assertGreaterThanOrEqual(2, $d['commandes']['top_produits'][0]['quantite']);
        $this->assertSame('Fournisseur Test', $d['fournisseurs']['top'][0]['nom']);
        $this->assertSame(1, $d['commandes']['par_statut'][STATUT_COMMANDE_EN_ATTENTE]);
    }

    public function test_un_admin_restreint_ne_voit_que_ses_espaces(): void
    {
        $d = $this->en($this->creerAdminRestreint(['commandes', 'clients']))->getJson('/api/v1/admin/statistiques/panorama')->assertOk()->json('data');
        $this->assertArrayHasKey('commandes', $d);
        $this->assertArrayHasKey('clients', $d);
        foreach (['finance', 'stock', 'livraisons', 'fournisseurs', 'activite_recente'] as $bloc) {
            $this->assertArrayNotHasKey($bloc, $d);
        }
    }

    public function test_periode_invalide_refusee(): void
    {
        $this->en($this->creerAdmin())->getJson('/api/v1/admin/statistiques/panorama?periode=siecle')->assertStatus(422);
    }
}
