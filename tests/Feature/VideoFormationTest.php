<?php

namespace Tests\Feature;

use App\Models\Tutoriel;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Vidéos de formation téléversées depuis l'appareil de l'Admin (envoi par
 * morceaux, assemblage côté serveur) puis lues par les commerciaux.
 */
class VideoFormationTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        Storage::fake(IMAGE_PRODUIT_DISQUE);
    }

    /** En-tête MP4 minimal (boîte ftyp) reconnu comme video/mp4, complété de données. */
    private function contenuMp4(int $octets = 12000): string
    {
        $entete = "\x00\x00\x00\x20ftypisom\x00\x00\x02\x00isomiso2avc1mp41";

        return $entete.str_repeat("\x00", $octets - strlen($entete));
    }

    /** Envoie le contenu en N morceaux, renvoie la dernière réponse. */
    private function televerser(User $admin, string $contenu, string $nom = 'formation.mp4', int $morceaux = 3)
    {
        $identifiant = (string) Str::uuid();
        $taille = (int) ceil(strlen($contenu) / $morceaux);
        $reponse = null;
        foreach (str_split($contenu, $taille) as $index => $partie) {
            $reponse = $this->actingAs($admin)->post('/api/v1/tutoriels/videos', [
                'identifiant' => $identifiant,
                'index' => $index,
                'total' => $morceaux,
                'nom' => $nom,
                'morceau' => UploadedFile::fake()->createWithContent('blob', $partie),
            ], ['Accept' => 'application/json']);
        }

        return $reponse;
    }

    public function test_l_admin_televerse_une_video_et_la_publie_pour_les_commerciaux(): void
    {
        $admin = $this->creerAdmin();
        $contenu = $this->contenuMp4();

        $reponse = $this->televerser($admin, $contenu)->assertOk()->assertJsonPath('data.termine', true);
        $chemin = $reponse->json('data.chemin');
        $this->assertMatchesRegularExpression('#^tutoriels/videos/[0-9a-f-]{36}\.mp4$#', $chemin);
        Storage::disk(IMAGE_PRODUIT_DISQUE)->assertExists($chemin);
        $this->assertSame($contenu, Storage::disk(IMAGE_PRODUIT_DISQUE)->get($chemin));
        // Les morceaux temporaires sont nettoyés.
        $this->assertSame([], Storage::disk('local')->allFiles(TELEVERSEMENT_DOSSIER));

        $id = $this->actingAs($admin)->postJson('/api/v1/tutoriels', [
            'titre' => 'Présenter un ordinateur', 'type' => TYPE_TUTORIEL_FORMATION_VENTE,
            'statut' => STATUT_TUTORIEL_PUBLIE, 'fichier_video' => $chemin,
        ])->assertCreated()->json('data.id');

        $this->assertSame($chemin, Tutoriel::find($id)->cheminVideo());

        $video = $this->actingAs($this->creerCommercial())->getJson("/api/v1/tutoriels/{$id}")
            ->assertOk()->json('data.fichier_video');
        $this->assertStringEndsWith($chemin, $video);
    }

    public function test_les_morceaux_intermediaires_ne_terminent_pas(): void
    {
        $admin = $this->creerAdmin();
        $this->actingAs($admin)->post('/api/v1/tutoriels/videos', [
            'identifiant' => (string) Str::uuid(), 'index' => 0, 'total' => 2, 'nom' => 'a.mp4',
            'morceau' => UploadedFile::fake()->createWithContent('blob', 'abc'),
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.termine', false)->assertJsonPath('data.recus', 1);
    }

    public function test_un_fichier_qui_n_est_pas_une_video_est_refuse(): void
    {
        $admin = $this->creerAdmin();

        // Mauvaise extension : refusée dès le premier morceau.
        $this->televerser($admin, 'texte', 'script.php', 1)->assertUnprocessable();

        // Extension vidéo mais contenu texte : refusé à l'assemblage, rien ne reste.
        $this->televerser($admin, str_repeat('pas une video ', 500), 'faux.mp4')->assertUnprocessable();
        $this->assertSame([], Storage::disk(IMAGE_PRODUIT_DISQUE)->allFiles(TUTORIEL_VIDEO_DOSSIER));
    }

    public function test_seul_un_admin_gestionnaire_peut_televerser(): void
    {
        $this->actingAs($this->creerCommercial())->post('/api/v1/tutoriels/videos', [
            'identifiant' => (string) Str::uuid(), 'index' => 0, 'total' => 1, 'nom' => 'a.mp4',
            'morceau' => UploadedFile::fake()->createWithContent('blob', $this->contenuMp4()),
        ], ['Accept' => 'application/json'])->assertForbidden();
    }

    public function test_un_chemin_arbitraire_est_refuse(): void
    {
        $admin = $this->creerAdmin();
        foreach (['../../.env', 'tutoriels/videos/inexistante.mp4', 'tutoriels/videos/'.Str::uuid().'.mp4'] as $chemin) {
            $this->actingAs($admin)->postJson('/api/v1/tutoriels', [
                'titre' => 'X', 'type' => TYPE_TUTORIEL_FORMATION_VENTE, 'contenu' => 'x', 'fichier_video' => $chemin,
            ])->assertUnprocessable();
        }
    }

    public function test_remplacer_retirer_et_supprimer_nettoient_les_fichiers(): void
    {
        $admin = $this->creerAdmin();
        $disque = Storage::disk(IMAGE_PRODUIT_DISQUE);

        $premiere = $this->televerser($admin, $this->contenuMp4())->json('data.chemin');
        $id = $this->actingAs($admin)->postJson('/api/v1/tutoriels', [
            'titre' => 'Vidéo', 'type' => TYPE_TUTORIEL_FORMATION_VENTE, 'fichier_video' => $premiere,
        ])->assertCreated()->json('data.id');

        // Remplacement : l'ancienne vidéo est supprimée.
        $seconde = $this->televerser($admin, $this->contenuMp4(15000))->json('data.chemin');
        $this->actingAs($admin)->putJson("/api/v1/tutoriels/{$id}", ['fichier_video' => $seconde])->assertOk();
        $disque->assertMissing($premiere);
        $disque->assertExists($seconde);

        // Modifier un autre champ conserve la vidéo.
        $this->actingAs($admin)->putJson("/api/v1/tutoriels/{$id}", ['titre' => 'Vidéo renommée', 'fichier_video' => $seconde])->assertOk();
        $disque->assertExists($seconde);

        // Retrait explicite.
        $this->actingAs($admin)->putJson("/api/v1/tutoriels/{$id}", ['retirer_video' => true])->assertOk();
        $disque->assertMissing($seconde);
        $this->assertNull(Tutoriel::find($id)->cheminVideo());

        // Suppression du contenu : sa vidéo part avec.
        $troisieme = $this->televerser($admin, $this->contenuMp4())->json('data.chemin');
        $this->actingAs($admin)->putJson("/api/v1/tutoriels/{$id}", ['fichier_video' => $troisieme])->assertOk();
        $this->actingAs($admin)->deleteJson("/api/v1/tutoriels/{$id}")->assertOk();
        $disque->assertMissing($troisieme);
    }
}
