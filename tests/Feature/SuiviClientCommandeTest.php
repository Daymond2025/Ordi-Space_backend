<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\Message;
use App\Models\NotificationOrdispace;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Suivi du client depuis le détail commande (Admin et Coordinateur) : client
 * injoignable / numéro incorrect / livraison reportée, avec un motif et — pour
 * un report — la nouvelle date de livraison. Le motif est publié dans la
 * discussion de la commande et repris dans les notifications.
 */
class SuiviClientCommandeTest extends TestCase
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

    private function commandeDe(User $commercial): Commande
    {
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $this->creerProduitPhysique()->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_le_coordinateur_signale_un_client_injoignable_avec_un_motif(): void
    {
        $commercial = $this->creerCommercial();
        $coordinateur = $this->creerCoordinateur();
        $commande = $this->commandeDe($commercial);

        $this->en($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_CLIENT_INJOIGNABLE,
            'motif' => 'Trois appels sans réponse, messagerie pleine',
        ])->assertOk();

        $commande->refresh();
        $this->assertSame(STATUT_COMMANDE_CLIENT_INJOIGNABLE, $commande->statut_commande);
        $this->assertSame('Trois appels sans réponse, messagerie pleine', $commande->motif_statut);

        // Le motif arrive dans la discussion de la commande (visible du commercial).
        $message = Message::where('commande_id', $commande->id)->where('contenu', 'like', 'Client injoignable%')->first();
        $this->assertNotNull($message);
        $this->assertStringContainsString('messagerie pleine', $message->contenu);
        $this->en($commercial)->getJson("/api/v1/commandes/{$commande->id}/messages")->assertOk()
            ->assertSee('messagerie pleine');
    }

    public function test_le_report_enregistre_la_nouvelle_date_de_livraison(): void
    {
        $coordinateur = $this->creerCoordinateur();
        $commande = $this->commandeDe($this->creerCommercial());
        $date = now()->addDays(3)->setTime(15, 30);

        $this->en($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_REPORTEE,
            'motif' => 'Le client est en voyage',
            'date_report' => $date->toDateTimeString(),
        ])->assertOk();

        $commande->refresh();
        $this->assertSame(STATUT_COMMANDE_REPORTEE, $commande->statut_commande);
        $this->assertEquals($date->toDateTimeString(), $commande->date_report->toDateTimeString());
        $this->assertEquals($date->toDateTimeString(), $commande->livraison->date_livraison_prevue->toDateTimeString());
        $this->assertTrue(Message::where('commande_id', $commande->id)->where('contenu', 'like', 'Livraison reportée au%')->exists());

        // Client joint : retour en attente, motif et date de report effacés (la livraison garde sa date).
        $this->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_EN_ATTENTE])->assertOk();
        $commande->refresh();
        $this->assertNull($commande->motif_statut);
        $this->assertNull($commande->date_report);
        $this->assertEquals($date->toDateTimeString(), $commande->livraison->date_livraison_prevue->toDateTimeString());
    }

    public function test_une_date_de_report_passee_est_refusee(): void
    {
        $commande = $this->commandeDe($this->creerCommercial());

        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_REPORTEE,
            'date_report' => now()->subDay()->toDateTimeString(),
        ])->assertStatus(422);
    }

    public function test_l_admin_signale_aussi_et_retrouve_le_motif_dans_la_liste(): void
    {
        $admin = $this->creerAdmin();
        $commande = $this->commandeDe($this->creerCommercial());

        $this->en($admin)->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_NUMERO_INCORRECT,
            'motif' => 'Numéro attribué à une autre personne',
        ])->assertOk();

        $this->assertSame('Numéro attribué à une autre personne', $commande->refresh()->motif_statut);

        $ligne = collect($this->getJson('/api/v1/admin/commandes?statut='.STATUT_COMMANDE_NUMERO_INCORRECT.'&per_page=50')
            ->assertOk()->json('data.commandes.data'))->firstWhere('id', $commande->id);
        $this->assertSame('Numéro attribué à une autre personne', $ligne['motif_statut'] ?? null);

        $this->getJson("/api/v1/admin/commandes/{$commande->id}")->assertOk()
            ->assertJsonPath('data.motif_statut', 'Numéro attribué à une autre personne');
    }

    /** « Notifier le commercial » (détail commande Admin) : chaque résultat d'appel arrive chez le commercial. */
    public function test_l_admin_notifie_le_commercial_a_chaque_resultat_d_appel(): void
    {
        $admin = $this->creerAdmin();
        $commercial = $this->creerCommercial();
        $commande = $this->commandeDe($commercial);
        $notifications = fn () => NotificationOrdispace::where('user_id', $commercial->id)
            ->where('lien', "/commande/{$commande->id}")->pluck('contenu')->implode(' | ');

        $this->en($admin)->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_CLIENT_INJOIGNABLE,
            'motif' => 'Répondeur trois fois',
        ])->assertOk();
        $this->assertStringContainsString('Répondeur trois fois', $notifications());

        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_REPORTEE,
            'motif' => 'En déplacement',
            'date_report' => now()->addDays(2)->toDateTimeString(),
        ])->assertOk();
        $this->assertStringContainsString('est reportée', $notifications());

        // Client joint : le commercial est prévenu aussi, avec le commentaire.
        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/statut", [
            'statut_commande' => STATUT_COMMANDE_EN_ATTENTE,
            'motif' => 'Livraison confirmée pour demain',
        ])->assertOk();
        $this->assertSame(STATUT_COMMANDE_EN_ATTENTE, $commande->refresh()->statut_commande);
        $this->assertStringContainsString('Client joint', $notifications());
        $this->assertStringContainsString('Livraison confirmée pour demain', $notifications());
    }
}
