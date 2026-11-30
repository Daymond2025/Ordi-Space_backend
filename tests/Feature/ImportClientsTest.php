<?php

namespace Tests\Feature;

use App\Models\Adresse;
use App\Models\JournalAudit;
use App\Models\Localite;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Import d'une liste de clients (CSV mis au format par l'Admin) : POST /admin/clients/import. */
class ImportClientsTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private const URL = '/api/v1/admin/clients/import';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_les_clients_sont_crees_avec_leur_adresse(): void
    {
        $cocody = Localite::create(['nom' => 'Cocody', 'type' => TYPE_LOCALITE_COMMUNE_ABIDJAN]);
        $admin = $this->creerAdmin();

        $reponse = $this->actingAs($admin)->postJson(self::URL, ['lignes' => [
            ['numero_ligne' => 2, 'nom' => 'Kone', 'prenom' => 'Awa', 'telephone' => '07 99 00 51 01', 'email' => 'awa.kone@exemple.ci', 'commune' => 'COCODY', 'adresse' => 'Riviera 2, près de la pharmacie'],
            ['numero_ligne' => 3, 'nom_complet' => 'Toure Mamadou', 'telephone' => '+225 0799005102'],
        ]]);

        $reponse->assertOk()
            ->assertJsonPath('data.crees', 2)
            ->assertJsonPath('data.existants', 0)
            ->assertJsonPath('data.erreurs', []);

        $awa = User::where('telephone', normaliser_telephone('0799005101'))->firstOrFail();
        $this->assertSame(ROLE_CLIENT, $awa->type_utilisateur);
        $this->assertTrue($awa->hasRole(ROLE_CLIENT));
        $this->assertSame('Awa', $awa->prenom);
        $this->assertSame('awa.kone@exemple.ci', $awa->email);
        $this->assertNotNull($awa->client->code_parrainage);

        $adresse = Adresse::where('client_id', $awa->id)->firstOrFail();
        $this->assertSame($cocody->id, $adresse->localite_id);
        $this->assertSame('Riviera 2, près de la pharmacie', $adresse->precision_lieu);

        $mamadou = User::where('telephone', normaliser_telephone('0799005102'))->firstOrFail();
        $this->assertSame('Toure Mamadou', $mamadou->nom);
        $this->assertSame(0, Adresse::where('client_id', $mamadou->id)->count());

        $this->assertTrue(JournalAudit::where('action', ACTION_CLIENTS_IMPORTES)->where('acteur_id', $admin->id)->exists());
    }

    public function test_un_client_deja_present_n_est_ni_recree_ni_modifie(): void
    {
        $existant = $this->creerClient(['nom' => 'Original', 'telephone' => normaliser_telephone('0799005103')]);

        $this->actingAs($this->creerAdmin())->postJson(self::URL, ['lignes' => [
            ['nom' => 'Autre nom', 'telephone' => '0799005103'],
            ['nom' => 'Doublon du fichier', 'telephone' => '0799005104'],
            ['nom' => 'Doublon du fichier bis', 'telephone' => '07 99 00 51 04'],
        ]])->assertOk()
            ->assertJsonPath('data.crees', 1)
            ->assertJsonPath('data.existants', 2);

        $this->assertSame('Original', $existant->fresh()->nom);
        $this->assertSame(1, User::where('telephone', normaliser_telephone('0799005104'))->count());
    }

    public function test_les_lignes_invalides_sont_signalees_sans_bloquer_les_autres(): void
    {
        $this->actingAs($this->creerAdmin())->postJson(self::URL, ['lignes' => [
            ['numero_ligne' => 2, 'nom' => 'Sans numero'],
            ['numero_ligne' => 3, 'nom' => 'Numero court', 'telephone' => '123'],
            ['numero_ligne' => 4, 'telephone' => '0799005105'],
            ['numero_ligne' => 5, 'nom' => 'Valide', 'telephone' => '0799005106 / 0599005106', 'email' => 'pas-un-email', 'commune' => 'Inconnue-ville'],
        ]])->assertOk()
            ->assertJsonPath('data.crees', 1)
            ->assertJsonPath('data.erreurs.0.ligne', 2)
            ->assertJsonPath('data.erreurs.0.motif', 'Téléphone manquant.')
            ->assertJsonPath('data.erreurs.1.ligne', 3)
            ->assertJsonPath('data.erreurs.2.motif', 'Nom manquant.')
            ->assertJsonCount(2, 'data.avertissements');

        $valide = User::where('telephone', normaliser_telephone('0799005106'))->firstOrFail();
        $this->assertNull($valide->email);
        $adresse = Adresse::where('client_id', $valide->id)->firstOrFail();
        $this->assertNull($adresse->localite_id);
        $this->assertSame('Inconnue-ville', $adresse->ville);
    }

    public function test_un_email_deja_pris_par_un_client_est_ignore(): void
    {
        $this->creerClient(['email' => 'deja@exemple.ci']);

        $this->actingAs($this->creerAdmin())->postJson(self::URL, ['lignes' => [
            ['nom' => 'Nouveau', 'telephone' => '0799005107', 'email' => 'DEJA@exemple.ci'],
        ]])->assertOk()->assertJsonPath('data.crees', 1)->assertJsonCount(1, 'data.avertissements');

        $this->assertNull(User::where('telephone', normaliser_telephone('0799005107'))->value('email'));
    }

    public function test_reserve_a_l_espace_clients(): void
    {
        $ligne = ['lignes' => [['nom' => 'X', 'telephone' => '0799005108']]];

        $this->actingAs($this->creerCommercial())->postJson(self::URL, $ligne)->assertForbidden();
        $this->actingAs($this->creerAdminRestreint(['livreurs']))->postJson(self::URL, $ligne)->assertForbidden();
        $this->actingAs($this->creerAdminRestreint(['clients']))->postJson(self::URL, $ligne)->assertOk();
    }
}
