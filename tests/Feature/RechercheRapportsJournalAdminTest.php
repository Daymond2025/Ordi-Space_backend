<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Admin : recherche globale (barre du haut), écran Rapports, journal d'audit
 * et décompte des commerciaux du tableau de bord général (humains seulement).
 */
class RechercheRapportsJournalAdminTest extends TestCase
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

    private function commande(User $commercial, ?User $client = null): Commande
    {
        $client ??= $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $this->creerProduitPhysique(['nom_produit' => 'Zenbook Rapport'])->id, 'quantite' => 2]],
        ])->assertCreated()->json('data.id');

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_la_recherche_trouve_commande_client_et_produit_avec_liens(): void
    {
        $client = $this->creerClient(['nom' => 'Brou', 'prenom' => 'Annick', 'telephone' => '+2250701020304']);
        $commande = $this->commande($this->creerCommercial(), $client);
        $admin = $this->creerAdmin();

        $groupes = $this->en($admin)->getJson('/api/v1/admin/recherche?q=Annick Brou')->assertOk()->json('data.groupes');
        $this->assertSame("/clients/consultation/{$client->id}", $groupes['clients'][0]['lien']);
        $this->assertSame("/clients/commandes/{$commande->id}", $groupes['commandes'][0]['lien']);

        // Téléphone saisi avec espaces : comparé sur les chiffres.
        $parTelephone = $this->en($admin)->getJson('/api/v1/admin/recherche?q='.urlencode('07 01 02'))->assertOk()->json('data.groupes.clients');
        $this->assertContains($client->id, array_column($parTelephone, 'id'));

        // Numéro de commande avec préfixe.
        $parNumero = $this->en($admin)->getJson('/api/v1/admin/recherche?q='.urlencode("n°{$commande->id}"))->assertOk()->json('data.groupes.commandes');
        $this->assertSame($commande->id, $parNumero[0]['id']);

        $produits = $this->en($admin)->getJson('/api/v1/admin/recherche?q=Zenbook')->assertOk()->json('data.groupes.produits');
        $this->assertStringStartsWith('/operations/produits/', $produits[0]['lien']);
    }

    public function test_la_recherche_respecte_les_espaces_de_l_admin_restreint(): void
    {
        $this->commande($this->creerCommercial(), $this->creerClient(['nom' => 'Restreint']));
        $admin = $this->creerAdminRestreint(['clients']);

        $groupes = $this->en($admin)->getJson('/api/v1/admin/recherche?q=Restreint')->assertOk()->json('data.groupes');
        $this->assertArrayHasKey('clients', $groupes);
        $this->assertArrayNotHasKey('commandes', $groupes);

        $this->en($admin)->getJson('/api/v1/admin/recherche?q=a')->assertStatus(422);
        $this->en($this->creerCoordinateur())->getJson('/api/v1/admin/recherche?q=Restreint')->assertForbidden();
    }

    public function test_le_rapport_calcule_commande_livre_et_commission_sur_la_periode(): void
    {
        $commercial = $this->creerCommercial();
        $coordinateur = $this->creerCoordinateur();
        $livree = $this->commande($commercial);
        $annulee = $this->commande($commercial);
        $this->commande($commercial);

        $this->en($coordinateur)->postJson("/api/v1/commandes/{$livree->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();
        $this->en($coordinateur)->postJson("/api/v1/commandes/{$annulee->id}/statut", ['statut_commande' => STATUT_COMMANDE_ANNULEE, 'motif' => 'Test'])->assertOk();

        $debut = now()->subDay()->toDateString();
        $fin = now()->toDateString();
        $data = $this->en($this->creerAdmin())->getJson("/api/v1/admin/rapports?date_debut={$debut}&date_fin={$fin}")->assertOk()->json('data');

        $livree->refresh();
        $i = $data['indicateurs'];
        $this->assertSame(3, $i['commandes']);
        $this->assertSame(1, $i['livrees']);
        $this->assertSame(1, $i['annulees']);
        $this->assertEquals($livree->montantNet(), $i['montant_livre']);
        $this->assertEquals(round(100 / 3, 1), $i['taux_annulation']);
        $this->assertEquals(50.0, $i['taux_livraison']);
        $this->assertEquals(2000, $i['commission_commerciaux']);
        $this->assertSame(4, $i['produits_vendus']);
        $this->assertSame('Zenbook Rapport', $data['top_produits'][0]['nom']);
        $this->assertSame('Cocody', $data['par_ville'][0]['nom']);
        $this->assertSame(2, $data['par_ville'][0]['commandes']);
        $this->assertCount(2, $data['evolution']['points']);
        $this->assertSame('jour', $data['evolution']['granularite']);
        $this->assertSame(3, collect($data['par_commercial'])->firstWhere('commercial_id', $commercial->id)['commandes']);
    }

    public function test_le_rapport_est_reserve_a_l_espace_reports(): void
    {
        $this->en($this->creerAdminRestreint(['clients']))->getJson('/api/v1/admin/rapports')->assertForbidden();
        $this->en($this->creerAdminRestreint(['reports']))->getJson('/api/v1/admin/rapports')->assertOk()
            ->assertJsonPath('data.periode.debut', now()->startOfMonth()->toDateString());
    }

    public function test_le_journal_d_audit_liste_et_filtre_les_actions_pour_le_super_admin(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commande($commercial);
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_ANNULEE, 'motif' => 'Doublon'])->assertOk();
        $admin = $this->creerAdmin();

        $data = $this->en($admin)->getJson("/api/v1/admin/journal-audit?q={$commande->id}")->assertOk()->json('data');
        $this->assertNotEmpty($data['entrees']['data']);
        $this->assertContains(ACTION_COMMANDE_STATUT_MODIFIE, $data['actions']);
        $this->assertTrue(collect($data['entrees']['data'])->every(fn ($e) => $e['commande_id'] === $commande->id));

        $coord = $this->en($admin)->getJson('/api/v1/admin/journal-audit?role=coordinateur&action='.ACTION_COMMANDE_STATUT_MODIFIE)->assertOk()->json('data.entrees.data');
        $this->assertNotEmpty($coord);
        $this->assertTrue(collect($coord)->every(fn ($e) => $e['acteur']['role'] === 'coordinateur'));

        $this->en($this->creerAdminRestreint(['reports']))->getJson('/api/v1/admin/journal-audit')->assertForbidden();
    }

    public function test_le_tableau_de_bord_ne_compte_pas_l_agent_ia_parmi_les_commerciaux(): void
    {
        $avant = $this->en($this->creerAdmin())->getJson('/api/v1/admin/statistiques/tableau-de-bord')->json('data.utilisateurs.commerciaux');
        $this->creerAgentIa();
        $this->creerCommercial();

        $apres = $this->en($this->creerAdmin())->getJson('/api/v1/admin/statistiques/tableau-de-bord')->json('data.utilisateurs.commerciaux');
        $this->assertSame($avant + 1, $apres);
    }
}
