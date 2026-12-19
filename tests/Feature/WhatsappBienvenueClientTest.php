<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Commande;
use App\Models\Localite;
use App\Models\User;
use App\Services\Whatsapp\WhatsappBienvenueClient;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use RuntimeException;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Message WhatsApp de bienvenue (lien de l'app client) envoyé
 * automatiquement au client créé par un admin, un commercial ou un
 * coordinateur — jamais à un client existant, ni si la création est annulée.
 */
class WhatsappBienvenueClientTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    /** Messages « envoyés » (destinataire + paramètres Twilio), sans réseau. */
    private array $envoyes = [];

    private bool $echec = false;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        config([
            'services.twilio.sid' => 'AC_test',
            'services.twilio.auth_token' => 'secret',
            'services.twilio.whatsapp_from' => 'whatsapp:+22571494905',
            'services.twilio.whatsapp_bienvenue_content_sid' => null,
            'plateformes.client' => 'https://client.ordispaces.com',
        ]);

        $test = $this;
        $this->app->instance(WhatsappBienvenueClient::class, new class($test) extends WhatsappBienvenueClient
        {
            public function __construct(private WhatsappBienvenueClientTest $test) {}

            protected function transmettre(string $sid, string $token, string $destinataire, array $params): void
            {
                $this->test->enregistrerEnvoi($destinataire, $params);
            }
        });
    }

    public function enregistrerEnvoi(string $destinataire, array $params): void
    {
        if ($this->echec) {
            throw new RuntimeException('Twilio indisponible');
        }
        $this->envoyes[] = ['to' => $destinataire, 'params' => $params];
    }

    private function payloadAdmin(int $produitId, int $livreurId, int $quantite = 1): array
    {
        return [
            'nom' => 'Kouadio', 'prenom' => 'Ange', 'telephone' => '0505050505',
            'localite_id' => Localite::where('nom', 'Cocody')->value('id'),
            'livreur_id' => $livreurId,
            'commande' => ['lignes' => [['produit_id' => $produitId, 'quantite' => $quantite]], 'frais_livraison' => 2000],
        ];
    }

    public function test_le_nouveau_client_de_ladmin_recoit_le_lien_de_lapp(): void
    {
        $this->creerAgentIa();
        $produit = $this->creerProduitPhysique();

        $clientId = $this->actingAs($this->creerAdmin())
            ->postJson('/api/v1/admin/clients/nouvelle-commande', $this->payloadAdmin($produit->id, $this->creerLivreur()->id))
            ->assertCreated()->json('data.client_id');

        $this->assertCount(1, $this->envoyes);
        $this->assertSame('whatsapp:+2250505050505', $this->envoyes[0]['to']);
        $this->assertSame('whatsapp:+22571494905', $this->envoyes[0]['params']['from']);
        $this->assertStringContainsString('Ange Kouadio', $this->envoyes[0]['params']['body']);
        $this->assertStringContainsString('https://client.ordispaces.com/connexion?telephone=%2B2250505050505', $this->envoyes[0]['params']['body']);
        $this->assertNotNull(Client::find($clientId)->bienvenue_whatsapp_envoye_le);
    }

    public function test_creation_annulee_aucun_message(): void
    {
        $this->creerAgentIa();
        $produit = $this->creerProduitPhysique(['quantite_stock' => 1]);

        $this->actingAs($this->creerAdmin())
            ->postJson('/api/v1/admin/clients/nouvelle-commande', $this->payloadAdmin($produit->id, $this->creerLivreur()->id, quantite: 3))
            ->assertUnprocessable();

        $this->assertSame([], $this->envoyes);
    }

    public function test_commercial_et_coordinateur_declenchent_lenvoi_mais_pas_pour_un_client_existant(): void
    {
        $this->actingAs($this->creerCommercial())->postJson('/api/v1/clients/creation-rapide', ['nom' => 'Yao Serge', 'telephone' => '0102030405'])->assertCreated();
        $this->actingAs($this->creerCoordinateur())->postJson('/api/v1/clients/creation-rapide', ['nom' => 'Bamba Awa', 'telephone' => '0708091011'])->assertCreated();
        $this->assertCount(2, $this->envoyes);

        // Même numéro : client existant récupéré, pas de second message.
        $this->postJson('/api/v1/clients/creation-rapide', ['nom' => 'Yao Serge', 'telephone' => '01 02 03 04 05'])->assertOk();
        $this->assertCount(2, $this->envoyes);
    }

    public function test_modele_approuve_utilise_sil_est_configure(): void
    {
        config(['services.twilio.whatsapp_bienvenue_content_sid' => 'HX123']);

        $this->actingAs($this->creerCommercial())->postJson('/api/v1/clients/creation-rapide', ['nom' => 'Yao Serge', 'telephone' => '0102030405'])->assertCreated();

        $params = $this->envoyes[0]['params'];
        $this->assertSame('HX123', $params['contentSid']);
        $this->assertArrayNotHasKey('body', $params);
        $this->assertSame(['1' => 'Yao Serge', '2' => 'https://client.ordispaces.com/connexion?telephone=%2B2250102030405'], json_decode($params['contentVariables'], true));
    }

    public function test_echec_twilio_ou_twilio_absent_ne_bloque_pas_la_creation(): void
    {
        $this->echec = true;
        $id = $this->actingAs($this->creerCommercial())->postJson('/api/v1/clients/creation-rapide', ['nom' => 'Yao Serge', 'telephone' => '0102030405'])
            ->assertCreated()->json('data.id');
        $this->assertNull(Client::find($id)->bienvenue_whatsapp_envoye_le);

        $this->echec = false;
        config(['services.twilio.sid' => null]);
        $this->postJson('/api/v1/clients/creation-rapide', ['nom' => 'Bamba Awa', 'telephone' => '0708091011'])->assertCreated();
        $this->assertSame([], $this->envoyes);
    }

    public function test_le_commercial_recoit_le_lien_de_lapp_client_dans_le_detail_commande(): void
    {
        $commercial = $this->creerCommercial();
        $client = $this->creerClient(['telephone' => '+2250700000001']);
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->actingAs($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $this->creerProduitPhysique()->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');

        $this->getJson("/api/v1/commandes/{$id}")
            ->assertJsonPath('meta.lien_app_client', 'https://client.ordispaces.com/connexion?telephone=%2B2250700000001');
        $this->assertNotNull(Commande::find($id));
        $this->assertNotNull(User::find($client->id));
    }
}
