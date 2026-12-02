<?php

namespace Tests\Feature;

use App\Models\Localite;
use App\Models\Produit;
use App\Models\User;
use App\Models\VenteBoutique;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Revendeur : apporteur d'affaire (comme le Livreur) qui revend le catalogue
 * depuis sa propre app — inscription et connexion par téléphone + code
 * WhatsApp, puis toute la Boutique (liens, vitrine, ventes, portefeuille).
 */
class RevendeurTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->creerAgentIa();
    }

    private function inscrireEtConnecter(string $telephone = '07 99 00 81 01'): array
    {
        $inscription = $this->postJson('/api/v1/auth/telephone/inscription', [
            'telephone' => $telephone, 'nom' => 'Bamba', 'prenom' => 'Issa', 'type_utilisateur' => ROLE_REVENDEUR,
        ])->assertCreated();

        $session = $this->postJson('/api/v1/auth/verify-otp', [
            'user_id' => $inscription->json('data.user_id'), 'code' => $inscription->json('data.code_debug'), 'device_name' => 'revendeur-web',
        ])->assertOk();

        return [$inscription->json('data.user_id'), $session->json('data.token')];
    }

    public function test_un_revendeur_s_inscrit_par_telephone_sans_pieces_puis_se_connecte(): void
    {
        [$userId, $token] = $this->inscrireEtConnecter();

        $user = User::findOrFail($userId);
        $this->assertSame(ROLE_REVENDEUR, $user->type_utilisateur);
        $this->assertTrue($user->hasRole(ROLE_REVENDEUR));
        $this->assertSame(normaliser_telephone('0799008101'), $user->telephone);
        $this->assertNotEmpty($token);

        // Connexion suivante : le numéro est reconnu comme compte Revendeur.
        $this->postJson('/api/v1/auth/telephone/otp', ['telephone' => '0799008101', 'type_utilisateur' => ROLE_REVENDEUR])
            ->assertOk()->assertJsonPath('data.compte_existant', true);

        // Même numéro, autre rôle : compte distinct (unicité par rôle).
        $this->postJson('/api/v1/auth/telephone/otp', ['telephone' => '0799008101', 'type_utilisateur' => ROLE_LIVREUR])
            ->assertOk()->assertJsonPath('data.compte_existant', false);
    }

    public function test_pas_d_inscription_revendeur_par_email(): void
    {
        $this->postJson('/api/v1/auth/register', [
            'nom' => 'X', 'email' => 'revendeur@test.local', 'password' => 'MotDePasse1', 'password_confirmation' => 'MotDePasse1',
            'type_utilisateur' => ROLE_REVENDEUR, 'device_name' => 'test',
        ])->assertUnprocessable();
    }

    public function test_le_revendeur_a_toute_la_boutique_et_ses_ventes_lui_sont_rattachees(): void
    {
        [$userId] = $this->inscrireEtConnecter();
        $revendeur = User::findOrFail($userId);
        $produit = $this->creerProduitPhysique(['quantite_stock' => 5, 'prix' => 100000, 'commission_apporteur' => 15000]);

        $this->actingAs($revendeur)->getJson('/api/v1/boutique/profil')->assertOk()->assertJsonPath('data.livreur.nom', 'Bamba');
        $this->actingAs($revendeur)->getJson('/api/v1/boutique/portefeuille')->assertOk();
        $lien = $this->actingAs($revendeur)->postJson("/api/v1/boutique/produits/{$produit->id}/lien")->assertSuccessful();
        $this->assertNotEmpty($lien->json('data.code') ?? $lien->json('data.url'));

        // Commande passée pour un client : la vente et sa commission reviennent au revendeur.
        $commande = $this->actingAs($revendeur)->postJson('/api/v1/boutique/commandes', [
            'produit_id' => $produit->id, 'nom' => 'Client Revendeur', 'telephone' => '07 00 81 02 03',
            'localite_id' => Localite::where('nom', 'Cocody')->value('id'),
        ])->assertCreated();

        $vente = VenteBoutique::where('commande_id', $commande->json('data.reference'))->firstOrFail();
        $this->assertSame($revendeur->id, $vente->livreur_id);
        $this->assertEquals(15000, (float) $vente->commission);
        $this->actingAs($revendeur)->getJson('/api/v1/boutique/ventes')->assertOk();
    }

    public function test_le_revendeur_n_a_pas_les_ecrans_du_livreur_ni_de_la_coordination(): void
    {
        [$userId] = $this->inscrireEtConnecter();
        $revendeur = User::findOrFail($userId);
        $produit = Produit::first() ?? $this->creerProduitPhysique();

        $this->actingAs($revendeur)->patchJson('/api/v1/moi/disponibilite', ['disponible' => true])->assertForbidden();
        $this->actingAs($revendeur)->getJson("/api/v1/produits/{$produit->id}/conversation")->assertForbidden();
    }

    public function test_l_admin_peut_creer_un_revendeur(): void
    {
        $this->actingAs($this->creerAdmin())->postJson('/api/v1/admin/utilisateurs', [
            'nom' => 'Koné', 'telephone' => '0799008104', 'type_utilisateur' => ROLE_REVENDEUR,
        ])->assertCreated()->assertJsonPath('data.type_utilisateur', ROLE_REVENDEUR);
    }
}
