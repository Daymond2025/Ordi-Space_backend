<?php

namespace Tests\Feature;

use App\Models\Appel;
use App\Models\Message;
use App\Models\NotificationOrdispace;
use App\Models\Parametre;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Date;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/** Appels depuis une discussion produit : contacts, sonnerie, décroché, signaux WebRTC, fin. */
class AppelsTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
    }

    public function test_contacts_selon_le_role(): void
    {
        Parametre::ecrire(PARAMETRE_CONTACT_COMMERCIAL_APPEL, '+2250799000901');
        Parametre::ecrire(PARAMETRE_CONTACT_FOURNISSEUR_WHATSAPP, '+2250799000902');
        $produit = $this->creerProduitPhysique();
        $fournisseur = User::find($produit->fournisseur_id);
        $fournisseur->update(['telephone' => '+2250799000903']);
        $commercial = $this->creerCommercial(['telephone' => '+2250799000904']);
        Message::create(['produit_id' => $produit->id, 'auteur_id' => $commercial->id, 'type' => 'texte', 'contenu' => 'Bonjour', 'date_envoi' => now()]);

        // Commercial : Coordination (numéros du service commercial) + Fournisseur.
        $this->actingAs($commercial)->getJson("/api/v1/produits/{$produit->id}/contacts-appel")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.cle', 'coordination')
            ->assertJsonPath('data.0.telephone', '+2250799000901')
            ->assertJsonPath('data.1.user_id', $fournisseur->id)
            ->assertJsonPath('data.1.telephone', '+2250799000903');

        // Fournisseur : seulement la Coordination (numéros du service fournisseur).
        $this->actingAs($fournisseur)->getJson("/api/v1/produits/{$produit->id}/contacts-appel")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cle', 'coordination')
            ->assertJsonPath('data.0.whatsapp_url', lien_whatsapp('+2250799000902'));

        // Coordinateur : le Fournisseur + les commerciaux de la discussion.
        $this->actingAs($this->creerCoordinateur())->getJson("/api/v1/produits/{$produit->id}/contacts-appel")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.user_id', $fournisseur->id)
            ->assertJsonPath('data.1.user_id', $commercial->id);

        // Fournisseur d'un autre produit : refusé.
        $this->actingAs($this->creerFournisseur())->getJson("/api/v1/produits/{$produit->id}/contacts-appel")->assertForbidden();
    }

    public function test_appel_vers_la_coordination_de_bout_en_bout(): void
    {
        $produit = $this->creerProduitPhysique();
        $commercial = $this->creerCommercial();
        $coordA = $this->creerCoordinateur();
        $coordB = $this->creerCoordinateur();

        $appelId = $this->actingAs($commercial)->postJson('/api/v1/appels', ['produit_id' => $produit->id, 'destinataire' => 'coordination'])
            ->assertCreated()
            ->assertJsonPath('data.statut', STATUT_APPEL_SONNE)
            ->assertJsonPath('data.est_appelant', true)
            ->json('data.id');

        // Ça sonne chez les deux coordinateurs (et une notification les prévient).
        foreach ([$coordA, $coordB] as $coord) {
            $this->actingAs($coord)->getJson('/api/v1/appels/entrant')->assertOk()->assertJsonPath('data.id', $appelId);
            $this->assertTrue(NotificationOrdispace::where('user_id', $coord->id)->where('type_notification', 'appel_entrant')->exists());
        }

        // A décroche ; B ne peut plus.
        $this->actingAs($coordA)->postJson("/api/v1/appels/{$appelId}/accepter")->assertOk()->assertJsonPath('data.statut', STATUT_APPEL_EN_COURS);
        $this->actingAs($coordB)->postJson("/api/v1/appels/{$appelId}/accepter")->assertStatus(409);
        $this->actingAs($coordB)->getJson('/api/v1/appels/entrant')->assertOk()->assertJsonPath('data', null);
        $this->actingAs($coordB)->getJson("/api/v1/appels/{$appelId}/signaux")->assertForbidden();

        // Échange WebRTC : chacun ne reçoit que les signaux de l'autre.
        $this->actingAs($commercial)->postJson("/api/v1/appels/{$appelId}/signaux", ['type' => 'offre', 'contenu' => '{"sdp":"o"}'])->assertCreated();
        $this->actingAs($coordA)->postJson("/api/v1/appels/{$appelId}/signaux", ['type' => 'reponse', 'contenu' => '{"sdp":"r"}'])->assertCreated();

        $this->actingAs($coordA)->getJson("/api/v1/appels/{$appelId}/signaux?apres_id=0")
            ->assertOk()
            ->assertJsonCount(1, 'data.signaux')
            ->assertJsonPath('data.signaux.0.type', 'offre')
            ->assertJsonPath('data.appel.appele.id', $coordA->id);
        $this->actingAs($commercial)->getJson("/api/v1/appels/{$appelId}/signaux?apres_id=0")
            ->assertOk()
            ->assertJsonCount(1, 'data.signaux')
            ->assertJsonPath('data.signaux.0.type', 'reponse');

        // Raccrocher termine l'appel pour les deux.
        $this->actingAs($commercial)->postJson("/api/v1/appels/{$appelId}/raccrocher")->assertOk()->assertJsonPath('data.statut', STATUT_APPEL_TERMINE);
        $this->actingAs($coordA)->getJson("/api/v1/appels/{$appelId}/signaux")->assertJsonPath('data.appel.statut', STATUT_APPEL_TERMINE);
        $this->actingAs($coordA)->postJson("/api/v1/appels/{$appelId}/signaux", ['type' => 'ice', 'contenu' => '{}'])->assertStatus(409);
    }

    public function test_appel_direct_refuse_puis_manque(): void
    {
        $produit = $this->creerProduitPhysique();
        $fournisseur = User::find($produit->fournisseur_id);
        $coord = $this->creerCoordinateur();

        // Refus direct.
        $id = $this->actingAs($coord)->postJson('/api/v1/appels', ['produit_id' => $produit->id, 'destinataire' => (string) $fournisseur->id])
            ->assertCreated()->json('data.id');
        $this->actingAs($fournisseur)->postJson("/api/v1/appels/{$id}/refuser")->assertOk()->assertJsonPath('data.statut', STATUT_APPEL_REFUSE);

        // Sans réponse : manqué au-delà du délai de sonnerie, avec notification.
        $id2 = $this->actingAs($coord)->postJson('/api/v1/appels', ['produit_id' => $produit->id, 'destinataire' => (string) $fournisseur->id])
            ->assertCreated()->json('data.id');
        Date::setTestNow(now()->addSeconds(APPEL_SONNERIE_SECONDES + 5));
        $this->actingAs($fournisseur)->getJson('/api/v1/appels/entrant')->assertOk()->assertJsonPath('data', null);
        $this->assertSame(STATUT_APPEL_MANQUE, Appel::find($id2)->statut);
        $this->assertTrue(NotificationOrdispace::where('user_id', $fournisseur->id)->where('type_notification', 'appel_manque')->exists());
        Date::setTestNow();
    }

    public function test_un_appel_en_cours_sans_signe_de_vie_est_clos(): void
    {
        $produit = $this->creerProduitPhysique();
        $fournisseur = User::find($produit->fournisseur_id);
        $coord = $this->creerCoordinateur();

        $id = $this->actingAs($fournisseur)->postJson('/api/v1/appels', ['produit_id' => $produit->id, 'destinataire' => 'coordination'])->json('data.id');
        $this->actingAs($coord)->postJson("/api/v1/appels/{$id}/accepter")->assertOk();

        // Le fournisseur ferme l'app sans raccrocher : plus aucune interrogation de sa part.
        Date::setTestNow(now()->addSeconds(APPEL_INACTIVITE_SECONDES + 5));
        $this->actingAs($coord)->getJson("/api/v1/appels/{$id}/signaux")->assertJsonPath('data.appel.statut', STATUT_APPEL_TERMINE);
        Date::setTestNow();
    }

    public function test_destinataires_non_autorises(): void
    {
        $produit = $this->creerProduitPhysique();
        $fournisseur = User::find($produit->fournisseur_id);
        $commercial = $this->creerCommercial();

        // Le fournisseur n'appelle pas un commercial directement.
        $this->actingAs($fournisseur)->postJson('/api/v1/appels', ['produit_id' => $produit->id, 'destinataire' => (string) $commercial->id])->assertForbidden();
        // Un client n'a pas accès aux appels.
        $this->actingAs($this->creerClient())->getJson("/api/v1/produits/{$produit->id}/contacts-appel")->assertForbidden();
    }

    public function test_l_interrogation_rapide_n_est_pas_bloquee_par_la_limite_globale(): void
    {
        $produit = $this->creerProduitPhysique();
        $commercial = $this->creerCommercial();
        $id = $this->actingAs($commercial)->postJson('/api/v1/appels', ['produit_id' => $produit->id, 'destinataire' => 'coordination'])->json('data.id');

        for ($i = 0; $i < 90; $i++) {
            $this->actingAs($commercial)->getJson("/api/v1/appels/{$id}/signaux")->assertOk();
        }
    }
}
