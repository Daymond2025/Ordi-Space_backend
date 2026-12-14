<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\JournalAudit;
use App\Models\ProgressionTutoriel;
use App\Models\Tutoriel;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;

class TutorielController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = Tutoriel::query();

        if ($request->user()->type_utilisateur !== ROLE_ADMINISTRATEUR) {
            $query->where('statut', STATUT_TUTORIEL_PUBLIE);
        }

        // Les commerciaux ne voient que les formations de vente ; elles ne
        // sont montrées à aucun autre public (Academy Space des clients…).
        if ($request->user()->type_utilisateur === ROLE_COMMERCIAL) {
            $query->where('type', TYPE_TUTORIEL_FORMATION_VENTE);
        } elseif ($request->user()->type_utilisateur !== ROLE_ADMINISTRATEUR) {
            $query->where('type', '!=', TYPE_TUTORIEL_FORMATION_VENTE);
        }

        if ($request->filled('type')) {
            $query->where('type', $request->string('type'));
        }

        return $this->success($query->latest('date_publication')->paginate(paginate_per_page($request)));
    }

    public function show(Request $request, Tutoriel $tutoriel): JsonResponse
    {
        if ($tutoriel->statut !== STATUT_TUTORIEL_PUBLIE && $request->user()->type_utilisateur !== ROLE_ADMINISTRATEUR) {
            abort(404);
        }

        $role = $request->user()->type_utilisateur;
        $estFormationVente = $tutoriel->type === TYPE_TUTORIEL_FORMATION_VENTE;
        if ($role !== ROLE_ADMINISTRATEUR && ($role === ROLE_COMMERCIAL) !== $estFormationVente) {
            abort(404);
        }

        return $this->success($tutoriel);
    }

    public function store(Request $request): JsonResponse
    {
        $data = collect($this->validerDonnees($request))->except(['image', 'retirer_video'])->all();

        $tutoriel = Tutoriel::create([
            ...$data,
            'type' => $data['type'] ?? TYPE_TUTORIEL_RAPIDE,
            'statut' => $data['statut'] ?? STATUT_TUTORIEL_BROUILLON,
            'image_couverture' => $this->stockerImage($request),
            'date_publication' => ($data['statut'] ?? STATUT_TUTORIEL_BROUILLON) === STATUT_TUTORIEL_PUBLIE ? now() : null,
        ]);

        return $this->success($tutoriel, status: 201);
    }

    public function update(Request $request, Tutoriel $tutoriel): JsonResponse
    {
        $valide = $this->validerDonnees($request, $tutoriel);
        $data = collect($valide)->except(['image', 'retirer_video'])->all();

        // Vidéo téléversée remplacée ou retirée : l'ancien fichier est supprimé.
        $ancienneVideo = $tutoriel->cheminVideo();
        if (! empty($valide['retirer_video'])) {
            $data['fichier_video'] = null;
        }
        if (array_key_exists('fichier_video', $data) && $ancienneVideo && $data['fichier_video'] !== $ancienneVideo) {
            Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($ancienneVideo);
        }

        $nouvelleImage = $this->stockerImage($request);
        if ($nouvelleImage) {
            if ($tutoriel->cheminStockage()) {
                Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($tutoriel->cheminStockage());
            }
            $data['image_couverture'] = $nouvelleImage;
        }

        if (($data['statut'] ?? $tutoriel->statut) === STATUT_TUTORIEL_PUBLIE && $tutoriel->statut !== STATUT_TUTORIEL_PUBLIE) {
            $data['date_publication'] = now();
        }

        $tutoriel->update($data);

        return $this->success($tutoriel->fresh());
    }

    /**
     * Suivi individuel Academy Space : appelé par l'app mobile à l'ouverture
     * d'un tuto/formation — première fois pour ce client = "vu", les
     * ouvertures suivantes ne créent pas de doublon (contrainte unique).
     */
    public function marquerVu(Request $request, Tutoriel $tutoriel): JsonResponse
    {
        abort_unless($request->user()->type_utilisateur === ROLE_CLIENT, 403);

        $progression = ProgressionTutoriel::firstOrCreate(
            ['client_id' => $request->user()->id, 'tutoriel_id' => $tutoriel->id],
            ['statut' => STATUT_PROGRESSION_VU, 'date_vue' => now()]
        );

        if ($progression->wasRecentlyCreated) {
            JournalAudit::enregistrer(
                $request->user()->id,
                ACTION_TUTORIEL_VU,
                'tutoriel',
                "A consulté « {$tutoriel->titre} »."
            );
        }

        return $this->success($progression);
    }

    public function destroy(Tutoriel $tutoriel): JsonResponse
    {
        if ($tutoriel->cheminStockage()) {
            Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($tutoriel->cheminStockage());
        }
        if ($tutoriel->cheminVideo()) {
            Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($tutoriel->cheminVideo());
        }
        $tutoriel->delete();

        return $this->success(['message' => 'Tutoriel supprimé.']);
    }

    /**
     * Téléversement d'une vidéo de formation par morceaux (Admin) : chaque
     * appel envoie un morceau de 5 Mo maximum — ça passe sous les limites
     * upload_max_filesize / post_max_size de l'hébergement mutualisé et
     * permet des vidéos jusqu'à 500 Mo. Au dernier morceau reçu, le fichier
     * est assemblé dans le disque public et son chemin est renvoyé ; le
     * formulaire l'envoie ensuite dans `fichier_video` (store/update).
     */
    public function televerserVideo(Request $request): JsonResponse
    {
        $maxMorceaux = (int) ceil(TUTORIEL_VIDEO_MAX_POIDS_KO / TELEVERSEMENT_MORCEAU_MAX_KO);

        $data = $request->validate([
            'identifiant' => ['required', 'uuid'],
            'index' => ['required', 'integer', 'min:0'],
            'total' => ['required', 'integer', 'min:1', 'max:'.$maxMorceaux, 'gt:index'],
            'nom' => ['required', 'string', 'max:255', 'regex:/\.('.str_replace(',', '|', TUTORIEL_VIDEO_MIMES_AUTORISES).')$/i'],
            'morceau' => ['required', 'file', 'max:'.TELEVERSEMENT_MORCEAU_MAX_KO],
        ], [
            'nom.regex' => 'Format de vidéo non pris en charge (MP4, MOV, WEBM ou M4V).',
            'total.max' => 'La vidéo dépasse la taille maximale de 500 Mo.',
        ]);

        $identifiant = strtolower($data['identifiant']);
        // Dossier propre à l'Admin : un autre compte ne peut pas compléter ses morceaux.
        $dossier = TELEVERSEMENT_DOSSIER.'/'.$request->user()->id.'-'.$identifiant;
        $disque = Storage::disk('local');
        $disque->putFileAs($dossier, $request->file('morceau'), sprintf('%05d.part', $data['index']));

        $morceaux = collect($disque->files($dossier))->filter(fn ($f) => str_ends_with($f, '.part'))->sort()->values();
        if ($morceaux->count() < $data['total']) {
            return $this->success(['termine' => false, 'recus' => $morceaux->count()]);
        }

        $poids = $morceaux->sum(fn ($f) => $disque->size($f));
        if ($poids > TUTORIEL_VIDEO_MAX_POIDS_KO * 1024) {
            $disque->deleteDirectory($dossier);
            abort(422, 'La vidéo dépasse la taille maximale de 500 Mo.');
        }

        $extension = strtolower(pathinfo($data['nom'], PATHINFO_EXTENSION));
        $chemin = TUTORIEL_VIDEO_DOSSIER.'/'.$identifiant.'.'.$extension;
        $public = Storage::disk(IMAGE_PRODUIT_DISQUE);
        $public->makeDirectory(TUTORIEL_VIDEO_DOSSIER);

        $sortie = fopen($public->path($chemin), 'wb');
        foreach ($morceaux as $morceau) {
            $entree = fopen($disque->path($morceau), 'rb');
            stream_copy_to_stream($entree, $sortie);
            fclose($entree);
        }
        fclose($sortie);
        $disque->deleteDirectory($dossier);

        // Contrôle du contenu réel : le nom de fichier seul ne suffit pas.
        $type = (new \finfo(FILEINFO_MIME_TYPE))->file($public->path($chemin)) ?: '';
        if (! str_starts_with($type, 'video/') && $type !== 'application/mp4') {
            $public->delete($chemin);
            abort(422, "Ce fichier n'est pas une vidéo valide.");
        }

        return $this->success([
            'termine' => true,
            'chemin' => $chemin,
            'url' => $public->url($chemin),
        ]);
    }

    private function validerDonnees(Request $request, ?Tutoriel $tutoriel = null): array
    {
        $requis = $tutoriel ? 'sometimes' : 'required';

        return $request->validate([
            'titre' => [$requis, 'string', 'max:200'],
            'type' => ['nullable', Rule::in([TYPE_TUTORIEL_RAPIDE, TYPE_TUTORIEL_FORMATION, TYPE_TUTORIEL_FORMATION_VENTE])],
            'url_video' => ['nullable', 'url', 'regex:/^https?:\/\/(www\.)?(youtube\.com|youtu\.be)\//'],
            // Chemin renvoyé par televerserVideo() : uniquement un fichier déjà
            // assemblé dans le dossier des vidéos de formation.
            'fichier_video' => [
                'bail', 'nullable', 'string', 'max:255',
                'regex:/^'.preg_quote(TUTORIEL_VIDEO_DOSSIER, '/').'\/[0-9a-f-]{36}\.('.str_replace(',', '|', TUTORIEL_VIDEO_MIMES_AUTORISES).')$/',
                function (string $attribut, mixed $valeur, \Closure $echec) use ($tutoriel) {
                    if ($valeur && $valeur !== $tutoriel?->cheminVideo() && ! Storage::disk(IMAGE_PRODUIT_DISQUE)->exists($valeur)) {
                        $echec('La vidéo téléversée est introuvable, renvoyez-la.');
                    }
                },
            ],
            'retirer_video' => ['nullable', 'boolean'],
            'contenu' => ['nullable', 'string'],
            'statut' => ['nullable', Rule::in([STATUT_TUTORIEL_BROUILLON, STATUT_TUTORIEL_PUBLIE])],
            'image' => ['nullable', 'file', 'image', 'mimes:'.IMAGE_MIMES_AUTORISES, 'max:'.IMAGE_MAX_POIDS_KO],
        ]);
    }

    private function stockerImage(Request $request): ?string
    {
        return $request->hasFile('image')
            ? $request->file('image')->store(TUTORIEL_DOSSIER, IMAGE_PRODUIT_DISQUE)
            : null;
    }
}
