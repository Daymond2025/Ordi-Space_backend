<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\NotificationService;
use App\Services\PushNotificationService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Defer\DeferredCallbackCollection;
use Illuminate\Support\Facades\Date;
use Mockery;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Notifications push quand l'app est fermée : priorité haute pour les appels
 * et les alertes urgentes, sonnerie d'appel relancée tant que ça sonne,
 * appel manqué qui remplace la notification d'appel, route de test.
 */
class PushPrioriteTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    /** @var list<array{user: int, donnees: array, options: array}> */
    private array $envois = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->mock(PushNotificationService::class, function ($mock) {
            $mock->shouldReceive('envoyer')->andReturnUsing(function (User $user, string $titre, string $corps, array $donnees = [], array $options = []) {
                $this->envois[] = ['user' => $user->id, 'titre' => $titre, 'donnees' => $donnees, 'options' => $options];

                return ['abonnements' => 1, 'envoyes' => 1];
            });
            $mock->shouldReceive('estConfigure')->andReturn(true);
        });
    }

    public function test_options_selon_l_importance(): void
    {
        $this->assertSame(['TTL' => APPEL_SONNERIE_SECONDES, 'urgency' => 'high', 'topic' => 'appel-12'], PushNotificationService::optionsPour('appel', 'appel-12'));
        $this->assertSame('high', PushNotificationService::optionsPour('urgente')['urgency']);
        $this->assertSame('normal', PushNotificationService::optionsPour('normale')['urgency']);
    }

    public function test_appel_entrant_en_priorite_haute_puis_relance_puis_manque(): void
    {
        $produit = $this->creerProduitPhysique();
        $fournisseur = User::find($produit->fournisseur_id);
        $coord = $this->creerCoordinateur();

        $appelId = $this->actingAs($coord)->postJson('/api/v1/appels', ['produit_id' => $produit->id, 'destinataire' => (string) $fournisseur->id])
            ->assertCreated()->json('data.id');

        // 1) Notification « Appel entrant » : priorité haute, courte durée de vie, étiquette de l'appel.
        $entrant = collect($this->envois)->firstWhere('donnees.type', 'appel_entrant');
        $this->assertNotNull($entrant);
        $this->assertSame($fournisseur->id, $entrant['user']);
        $this->assertSame('high', $entrant['options']['urgency']);
        $this->assertSame(APPEL_SONNERIE_SECONDES, $entrant['options']['TTL']);
        $this->assertSame("appel-{$appelId}", $entrant['donnees']['tag']);
        $this->assertSame($appelId, $entrant['donnees']['appel_id']);
        $this->assertStringContainsString("?appel={$appelId}", $entrant['donnees']['lien']);

        // 2) Tant que ça sonne, l'interrogation de l'appelant relance la sonnerie (une fois par intervalle).
        $this->envois = [];
        Date::setTestNow(now()->addSeconds(APPEL_RAPPEL_PUSH_SECONDES + 1));
        $this->actingAs($coord)->getJson("/api/v1/appels/{$appelId}/signaux")->assertOk();
        $this->actingAs($coord)->getJson("/api/v1/appels/{$appelId}/signaux")->assertOk();
        $relances = collect($this->envois)->where('donnees.tag', "appel-{$appelId}");
        $this->assertCount(1, $relances);
        $this->assertSame('high', $relances->first()['options']['urgency']);

        // L'appelé qui interroge ne déclenche pas de relance.
        $this->envois = [];
        Date::setTestNow(now()->addSeconds(APPEL_RAPPEL_PUSH_SECONDES + 1));
        $this->actingAs($fournisseur)->getJson("/api/v1/appels/{$appelId}/signaux")->assertOk();
        $this->assertCount(0, $this->envois);

        // 3) Sans réponse : « Appel manqué » avec la même étiquette (remplace la notification qui sonnait).
        Date::setTestNow(now()->addSeconds(APPEL_SONNERIE_SECONDES));
        $this->actingAs($fournisseur)->getJson('/api/v1/appels/entrant')->assertOk();
        $manque = collect($this->envois)->firstWhere('donnees.type', 'appel_manque');
        $this->assertNotNull($manque);
        $this->assertSame("appel-{$appelId}", $manque['donnees']['tag']);
        Date::setTestNow();
    }

    public function test_une_alerte_urgente_part_en_priorite_haute(): void
    {
        $coord = $this->creerCoordinateur();
        NotificationService::notifier($coord->id, 'commande_a_valider', 'Nouvelle commande', 'À valider', '/commande/1', urgente: true);
        // defer() : exécuté à la fin de la requête — ici, on le déclenche à la main.
        app(DeferredCallbackCollection::class)->invoke();

        $envoi = collect($this->envois)->firstWhere('user', $coord->id);
        $this->assertNotNull($envoi);
        $this->assertSame('high', $envoi['options']['urgency']);
    }

    public function test_route_de_test_des_notifications(): void
    {
        $commercial = $this->creerCommercial();

        $this->actingAs($commercial)->postJson('/api/v1/moi/push/test')
            ->assertOk()
            ->assertJsonPath('data.serveur_configure', true)
            ->assertJsonPath('data.envoyes', 1);
        $this->assertSame('test', $this->envois[0]['donnees']['type']);
        $this->assertSame('high', $this->envois[0]['options']['urgency']);
    }

    public function test_route_de_test_sans_cles_vapid(): void
    {
        $this->mock(PushNotificationService::class, fn ($mock) => $mock->shouldReceive('estConfigure')->andReturn(false));

        $this->actingAs($this->creerCommercial())->postJson('/api/v1/moi/push/test')
            ->assertOk()
            ->assertJsonPath('data.serveur_configure', false)
            ->assertJsonPath('data.envoyes', 0);
        Mockery::close();
    }
}
