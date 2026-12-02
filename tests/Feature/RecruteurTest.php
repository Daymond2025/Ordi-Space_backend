<?php

namespace Tests\Feature;

use App\Jobs\GenererLotQrJob;
use App\Models\Commerce;
use App\Models\QrBatch;
use App\Models\QrCode;
use App\Models\QrTemplate;
use App\Models\RecruteurWallet;
use App\Models\RecruteurWeeklyProgress;
use App\Models\User;
use App\Services\Qr\QrAfficheService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Recruteur (système QR Commerces repris de Daymond) : inscription par
 * téléphone, scan d'une affiche QR vierge, association au code de parrainage
 * du commerçant, enregistrement du commerce (100 F), retrait validé par
 * l'Admin, paie du samedi et redirection publique du QR.
 */
class RecruteurTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('public');
    }

    private function inscrireRecruteur(string $telephone = '07 99 00 91 01'): User
    {
        $inscription = $this->postJson('/api/v1/auth/telephone/inscription', [
            'telephone' => $telephone, 'nom' => 'Kone', 'prenom' => 'Awa', 'ville' => 'Abidjan', 'type_utilisateur' => ROLE_RECRUTEUR,
        ])->assertCreated();

        $this->postJson('/api/v1/auth/verify-otp', [
            'user_id' => $inscription->json('data.user_id'), 'code' => $inscription->json('data.code_debug'), 'device_name' => 'recruteur-web',
        ])->assertOk();

        return User::findOrFail($inscription->json('data.user_id'));
    }

    private function qrVierge(string $identifiant = 'QR-ABJ-000001'): QrCode
    {
        $modele = QrTemplate::create(['name' => 'Test', 'file_path' => 'qr_templates/test.png', 'qr_width' => 200, 'qr_height' => 200]);
        $lot = QrBatch::create(['template_id' => $modele->id, 'quantity' => 1, 'prefix' => 'ABJ', 'status' => 'done', 'generated_count' => 1]);

        return QrCode::create(['batch_id' => $lot->id, 'qr_identifier' => $identifiant, 'status' => QR_STATUS_NON_CONFIGURE]);
    }

    /** Vrai PNG 1×1 (sans GD, contrairement à UploadedFile::fake()->image()). */
    private function photo(string $nom): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($nom, base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg=='
        ));
    }

    /** Scan QR → scan du code commerçant → association → formulaire du commerce. */
    private function recruterCommerce(User $recruteur, QrCode $qr, User $commercant, string $telephone = '0707070707'): TestResponse
    {
        $this->actingAs($recruteur)->getJson("/api/v1/recruteur/qr/check/{$qr->qr_identifier}")
            ->assertOk()->assertJsonPath('data.qr_code.id', $qr->id);

        $code = $commercant->client->code_parrainage;
        $this->actingAs($recruteur)->postJson('/api/v1/recruteur/qr/check-affiliate', ['affiliate_link' => "https://ordispace.ci/?parrain={$code}"])
            ->assertOk()->assertJsonPath('data.seller.id', $commercant->id);

        $this->actingAs($recruteur)->postJson('/api/v1/recruteur/qr/associate', [
            'qr_identifier' => $qr->qr_identifier, 'affiliate_link' => $code, 'seller_id' => $commercant->id,
        ])->assertOk()->assertJsonPath('data.status', QR_STATUS_CONFIGURE);

        return $this->actingAs($recruteur)->post('/api/v1/recruteur/commerces', [
            'qr_code_id' => $qr->id, 'seller_id' => $commercant->id, 'name' => 'Boutique Awa', 'manager_name' => 'Awa',
            'phone' => $telephone, 'activity' => 'boutique', 'latitude' => 5.35, 'longitude' => -4.0,
            'photo_facade' => $this->photo('facade.png'), 'photo_interior' => $this->photo('interieur.png'),
        ], ['Accept' => 'application/json']);
    }

    public function test_un_recruteur_s_inscrit_par_telephone_avec_sa_ville(): void
    {
        $recruteur = $this->inscrireRecruteur();

        $this->assertSame(ROLE_RECRUTEUR, $recruteur->type_utilisateur);
        $this->assertTrue($recruteur->hasRole(ROLE_RECRUTEUR));
        $this->assertSame('Abidjan', $recruteur->profilRecruteur->ville);
        $this->actingAs($recruteur)->getJson('/api/v1/moi/profil')->assertOk()->assertJsonPath('data.ville', 'Abidjan');
        $this->actingAs($recruteur)->getJson('/api/v1/recruteur/dashboard')->assertOk()
            ->assertJsonPath('data.agent.name', 'Awa Kone')
            ->assertJsonPath('data.weekly_progress.weekly_quota', RECRUTEUR_WEEKLY_QUOTA);
    }

    public function test_recrutement_complet_d_un_commerce_credite_100_f_et_la_progression(): void
    {
        $recruteur = $this->inscrireRecruteur();
        $commercant = $this->creerClient();
        $qr = $this->qrVierge();

        $this->recruterCommerce($recruteur, $qr, $commercant)->assertCreated()
            ->assertJsonPath('data.seller.id', $commercant->id)
            ->assertJsonCount(2, 'data.photos');

        $this->assertSame(QR_STATUS_ACTIF, $qr->fresh()->status);
        $wallet = RecruteurWallet::pour($recruteur->id);
        $this->assertSame(RECRUTEUR_INSTANT_COMMISSION, $wallet->instant_balance);
        $this->assertSame(1, RecruteurWeeklyProgress::getOrCreateCurrent($recruteur->id)->total_commerces);

        $this->actingAs($recruteur)->getJson('/api/v1/recruteur/commerces')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('meta.total', 1);
        $this->actingAs($recruteur)->getJson('/api/v1/recruteur/dashboard')->assertOk()
            ->assertJsonPath('data.total_commerces_all_time', 1)->assertJsonPath('data.streak_days', 1);

        // Le même QR ne se configure plus ; le commerçant ne peut pas être recruté deux fois.
        $this->actingAs($recruteur)->getJson("/api/v1/recruteur/qr/check/{$qr->qr_identifier}")
            ->assertStatus(409)->assertJsonPath('error.message', 'Ce QR code est déjà configuré');
        $autreQr = $this->qrVierge('QR-ABJ-000002');
        $this->actingAs($recruteur)->postJson('/api/v1/recruteur/qr/associate', [
            'qr_identifier' => $autreQr->qr_identifier, 'affiliate_link' => 'x', 'seller_id' => $commercant->id,
        ])->assertStatus(409);
    }

    public function test_code_de_parrainage_inconnu_et_qr_inconnu_sont_refuses_avec_message(): void
    {
        $recruteur = $this->inscrireRecruteur();

        $this->actingAs($recruteur)->getJson('/api/v1/recruteur/qr/check/QR-ABJ-999999')
            ->assertNotFound()->assertJsonPath('error.message', 'QR code non reconnu');
        $this->actingAs($recruteur)->postJson('/api/v1/recruteur/qr/check-affiliate', ['affiliate_link' => 'ACHAT-ZZ-0000'])
            ->assertNotFound();
    }

    public function test_l_espace_recruteur_est_reserve_au_role(): void
    {
        $this->actingAs($this->creerClient())->getJson('/api/v1/recruteur/dashboard')->assertForbidden();
    }

    public function test_retrait_demande_puis_valide_par_l_admin_debite_le_solde(): void
    {
        $recruteur = $this->inscrireRecruteur();
        RecruteurWallet::pour($recruteur->id)->creditInstant(1500, 'test');

        $this->actingAs($recruteur)->postJson('/api/v1/recruteur/wallet/withdrawal', ['amount' => 2000, 'method' => 'wave', 'details' => '0707'])
            ->assertStatus(400);
        $retrait = $this->actingAs($recruteur)->postJson('/api/v1/recruteur/wallet/withdrawal', ['amount' => 1000, 'method' => 'wave', 'details' => '0707'])
            ->assertCreated();
        $this->actingAs($recruteur)->postJson('/api/v1/recruteur/wallet/withdrawal', ['amount' => 500, 'method' => 'wave', 'details' => '0707'])
            ->assertStatus(409);

        $admin = $this->creerAdmin();
        $this->actingAs($admin)->getJson('/api/v1/admin/qr/agent-withdrawals')->assertOk()
            ->assertJsonPath('data.0.agent.name', 'Awa Kone');
        $this->actingAs($admin)->putJson("/api/v1/admin/qr/agent-withdrawals/{$retrait->json('data.id')}/valider", ['reference' => 'WAVE-1'])
            ->assertOk()->assertJsonPath('data.status', 'valide');

        $this->assertSame(500, RecruteurWallet::pour($recruteur->id)->instant_balance);
        $this->assertDatabaseHas('notifications_ordispace', ['user_id' => $recruteur->id, 'type_notification' => 'retrait_valide']);
    }

    public function test_paie_du_samedi_2000_f_par_tranche_de_15_commerces(): void
    {
        $recruteur = $this->inscrireRecruteur();
        RecruteurWeeklyProgress::getOrCreateCurrent($recruteur->id)->update(['total_commerces' => 47]);

        $this->artisan('recruteurs:payer-semaine')->assertSuccessful();

        $wallet = RecruteurWallet::pour($recruteur->id);
        $this->assertSame(3 * RECRUTEUR_DAILY_RATE, $wallet->weekly_balance);
        $this->assertSame('paid', RecruteurWeeklyProgress::getOrCreateCurrent($recruteur->id)->status);

        // Deuxième passage : rien n'est payé deux fois.
        $this->artisan('recruteurs:payer-semaine')->assertSuccessful();
        $this->assertSame(3 * RECRUTEUR_DAILY_RATE, $wallet->fresh()->weekly_balance);
    }

    public function test_le_qr_public_redirige_vers_la_plateforme_client_avec_le_parrain(): void
    {
        $recruteur = $this->inscrireRecruteur();
        $commercant = $this->creerClient();
        $qr = $this->qrVierge();
        $plateforme = rtrim(config('plateformes.client'), '/');

        $this->get("/qr/{$qr->qr_identifier}")->assertRedirect($plateforme);

        $this->recruterCommerce($recruteur, $qr, $commercant)->assertCreated();
        $code = $commercant->client->code_parrainage;

        $this->get("/qr/{$qr->qr_identifier}")->assertRedirect($plateforme.'/?parrain='.rawurlencode($code));
        $this->assertSame(1, $qr->fresh()->scan_count);
        $this->assertSame(1, Commerce::first()->scan_count);
    }

    public function test_admin_suit_recruteurs_commerces_et_codes_et_peut_suspendre(): void
    {
        $recruteur = $this->inscrireRecruteur();
        $commercant = $this->creerClient();
        $qr = $this->qrVierge();
        $this->recruterCommerce($recruteur, $qr, $commercant)->assertCreated();
        $admin = $this->creerAdmin();

        $this->actingAs($admin)->getJson('/api/v1/admin/qr/agents')->assertOk()
            ->assertJsonPath('data.0.commerces_count', 1)->assertJsonPath('data.0.city', 'Abidjan');
        $this->actingAs($admin)->getJson('/api/v1/admin/qr/agents/stats')->assertOk()->assertJsonPath('data.total_commerces', 1);
        $this->actingAs($admin)->getJson('/api/v1/admin/qr/codes/stats')->assertOk()->assertJsonPath('data.actif', 1);
        $this->actingAs($admin)->getJson('/api/v1/admin/qr/commerces')->assertOk()->assertJsonPath('data.0.agent.name', 'Awa Kone');

        $commerce = Commerce::first();
        $this->actingAs($admin)->postJson("/api/v1/admin/qr/commerces/{$commerce->id}/toggle")->assertOk()->assertJsonPath('data.status', 'suspendu');
        $this->assertSame(QR_STATUS_DESACTIVE, $qr->fresh()->status);

        $this->actingAs($admin)->postJson("/api/v1/admin/qr/agents/{$recruteur->id}/toggle")->assertOk()->assertJsonPath('data.status', 'suspended');

        // Admin restreint sans l'espace « recruteurs » : refusé.
        $this->actingAs($this->creerAdminRestreint(['clients']))->getJson('/api/v1/admin/qr/agents')->assertForbidden();
    }

    public function test_creation_d_un_lot_lance_la_generation(): void
    {
        if (! QrAfficheService::gdDisponible()) {
            $this->markTestSkipped('Extension GD absente.');
        }
        Bus::fake();
        $admin = $this->creerAdmin();

        $modele = $this->actingAs($admin)->post('/api/v1/admin/qr/templates', [
            'name' => 'A4', 'default_format' => 'a4_portrait', 'qr_x' => 250, 'qr_y' => 380, 'qr_width' => 300, 'qr_height' => 300,
            'font_size' => 22, 'text_color' => '#0D1B34',
        ], ['Accept' => 'application/json'])->assertCreated();

        $this->actingAs($admin)->postJson('/api/v1/admin/qr/batches', ['template_id' => $modele->json('data.id'), 'quantity' => 2, 'prefix' => 'abj'])
            ->assertCreated()->assertJsonPath('data.prefix', 'ABJ');

        Bus::assertDispatchedAfterResponse(GenererLotQrJob::class);
    }

    public function test_le_job_genere_les_affiches_et_le_zip(): void
    {
        if (! QrAfficheService::gdDisponible()) {
            $this->markTestSkipped('Extension GD absente.');
        }
        $chemin = app(QrAfficheService::class)->genererFondPredefini('square_boutique', 250, 250, 300, 300);
        $modele = QrTemplate::create(['name' => 'Carré', 'file_path' => $chemin, 'qr_x' => 250, 'qr_y' => 250, 'qr_width' => 300, 'qr_height' => 300, 'font_size' => 20]);
        $lot = QrBatch::create(['template_id' => $modele->id, 'quantity' => 2, 'prefix' => 'ABJ', 'status' => 'pending']);

        (new GenererLotQrJob($lot->id))->handle(app(QrAfficheService::class));

        $lot->refresh();
        $this->assertSame('done', $lot->status, (string) $lot->error_message);
        $this->assertSame(['QR-ABJ-000001', 'QR-ABJ-000002'], QrCode::orderBy('id')->pluck('qr_identifier')->all());
        Storage::disk('public')->assertExists($lot->zip_path);
        Storage::disk('public')->assertExists('qr_posters/batch_'.$lot->id.'/QR-ABJ-000002.jpg');
    }
}
