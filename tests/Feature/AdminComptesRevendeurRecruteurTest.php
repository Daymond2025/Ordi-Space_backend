<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Comptes Revendeur et Recruteur gérés par l'Admin (en plus de leur
 * auto-inscription par téléphone) : création, liste avec recherche,
 * modification (ville du recruteur), suspension et suppression.
 */
class AdminComptesRevendeurRecruteurTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    public function test_l_admin_cree_un_revendeur_et_un_recruteur_qui_se_connectent_par_telephone(): void
    {
        $admin = $this->creerAdmin();

        $revendeur = $this->actingAs($admin)->postJson('/api/v1/admin/utilisateurs', [
            'nom' => 'Kouassi', 'prenom' => 'Ange', 'telephone' => '07 99 00 71 01', 'type_utilisateur' => ROLE_REVENDEUR,
        ])->assertCreated();
        $recruteur = $this->actingAs($admin)->postJson('/api/v1/admin/utilisateurs', [
            'nom' => 'Yao', 'telephone' => '07 99 00 71 02', 'ville' => 'Bouaké', 'type_utilisateur' => ROLE_RECRUTEUR,
        ])->assertCreated();

        $this->assertTrue(User::find($revendeur->json('data.id'))->hasRole(ROLE_REVENDEUR));
        $this->assertSame('Bouaké', User::find($recruteur->json('data.id'))->profilRecruteur->ville);

        // Le compte créé par l'Admin est reconnu à la connexion par téléphone.
        $this->postJson('/api/v1/auth/telephone/otp', ['telephone' => '0799007102', 'type_utilisateur' => ROLE_RECRUTEUR])
            ->assertOk()->assertJsonPath('data.compte_existant', true);

        // Numéro déjà pris pour ce rôle : refusé.
        $this->actingAs($admin)->postJson('/api/v1/admin/utilisateurs', [
            'nom' => 'Doublon', 'telephone' => '0799007101', 'type_utilisateur' => ROLE_REVENDEUR,
        ])->assertUnprocessable();
    }

    public function test_liste_recherche_modification_et_statut(): void
    {
        $admin = $this->creerAdmin();
        $id = $this->actingAs($admin)->postJson('/api/v1/admin/utilisateurs', [
            'nom' => 'Traore', 'prenom' => 'Moussa', 'telephone' => '0799007201', 'ville' => 'Abidjan', 'type_utilisateur' => ROLE_RECRUTEUR,
        ])->assertCreated()->json('data.id');
        $this->actingAs($admin)->postJson('/api/v1/admin/utilisateurs', [
            'nom' => 'Kone', 'telephone' => '0799007202', 'type_utilisateur' => ROLE_RECRUTEUR,
        ])->assertCreated();

        $this->actingAs($admin)->getJson('/api/v1/admin/utilisateurs?type_utilisateur=recruteur&search=Traore')->assertOk()
            ->assertJsonCount(1, 'data.data')->assertJsonPath('data.data.0.profil_recruteur.ville', 'Abidjan');

        $this->actingAs($admin)->patchJson("/api/v1/admin/utilisateurs/{$id}", ['nom' => 'Traoré', 'ville' => 'San-Pédro', 'telephone' => '07 99 00 72 09'])
            ->assertOk()->assertJsonPath('data.nom', 'Traoré');
        $this->assertSame('San-Pédro', User::find($id)->profilRecruteur->ville);
        $this->assertSame(normaliser_telephone('0799007209'), User::find($id)->telephone);

        // Téléphone d'un autre recruteur : refusé.
        $this->actingAs($admin)->patchJson("/api/v1/admin/utilisateurs/{$id}", ['telephone' => '0799007202'])->assertUnprocessable();

        // Suspendu : plus de connexion possible.
        $this->actingAs($admin)->patchJson("/api/v1/admin/utilisateurs/{$id}/statut", ['statut_compte' => STATUT_COMPTE_SUSPENDU])->assertOk();
        $this->postJson('/api/v1/auth/telephone/otp', ['telephone' => '0799007209', 'type_utilisateur' => ROLE_RECRUTEUR])->assertUnprocessable();
    }

    public function test_l_auto_inscription_reste_ouverte_aux_deux_roles(): void
    {
        foreach ([ROLE_REVENDEUR => '0799007301', ROLE_RECRUTEUR => '0799007302'] as $role => $telephone) {
            $this->postJson('/api/v1/auth/telephone/inscription', ['telephone' => $telephone, 'nom' => 'Test', 'type_utilisateur' => $role])
                ->assertCreated();
            $this->assertTrue(User::where('telephone', normaliser_telephone($telephone))->where('type_utilisateur', $role)->exists());
        }
    }
}
