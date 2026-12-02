<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\GenererLotQrJob;
use App\Models\Commerce;
use App\Models\NotificationOrdispace;
use App\Models\QrBatch;
use App\Models\QrCode;
use App\Models\QrTemplate;
use App\Models\RecruteurWallet;
use App\Models\RecruteurWeeklyProgress;
use App\Models\RecruteurWithdrawalRequest;
use App\Models\User;
use App\Services\Qr\QrAfficheService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Espace Admin « Recruteurs & QR Commerces » (repris de l'espace
 * qr-commerces de l'admin Daymond) : modèles d'affiches, lots, QR codes,
 * recruteurs, commerces recrutés et retraits des recruteurs.
 * Même forme de réponses que Daymond (agent = recruteur, seller = commerçant).
 */
class QrCommercesController extends Controller
{
    public function __construct(private readonly QrAfficheService $affiches) {}

    // ── Modèles d'affiches ───────────────────────────────────────────────────

    public function templates(Request $request): JsonResponse
    {
        $page = QrTemplate::withCount('batches')
            ->when($request->filled('search'), fn ($q) => $q->where('name', 'like', '%'.$request->string('search').'%'))
            ->latest()->latest('id')
            ->paginate(paginate_per_page($request));

        return $this->paginee($page, fn (QrTemplate $t) => $t->toApi());
    }

    public function template(int $id): JsonResponse
    {
        return $this->success($this->trouver(QrTemplate::class, $id, 'Template non trouvé')->toApi());
    }

    public function creerTemplate(Request $request): JsonResponse
    {
        $avecPreset = $request->filled('default_format');
        $data = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'image' => [$avecPreset ? 'nullable' : 'required', 'image', 'mimes:png,jpg,jpeg', 'max:40960'],
            'default_format' => ['nullable', 'string', Rule::in(array_keys(QrAfficheService::FORMATS_PREDEFINIS))],
            'qr_x' => ['required', 'integer', 'min:0'],
            'qr_y' => ['required', 'integer', 'min:0'],
            'qr_width' => ['required', 'integer', 'min:50'],
            'qr_height' => ['required', 'integer', 'min:50'],
            'text_x' => ['nullable', 'integer', 'min:0'],
            'text_y' => ['nullable', 'integer', 'min:0'],
            'font_size' => ['required', 'integer', 'min:8', 'max:200'],
            'text_color' => ['required', 'string', 'max:10'],
        ]);

        try {
            $chemin = $request->hasFile('image')
                ? $request->file('image')->store('qr_templates', QR_STOCKAGE_DISQUE)
                : $this->affiches->genererFondPredefini($data['default_format'], $data['qr_x'], $data['qr_y'], $data['qr_width'], $data['qr_height']);
        } catch (RuntimeException $e) {
            $this->echec(422, $e->getMessage());
        }

        $template = QrTemplate::create([
            'name' => $data['name'],
            'file_path' => $chemin,
            'qr_x' => $data['qr_x'],
            'qr_y' => $data['qr_y'],
            'qr_width' => $data['qr_width'],
            'qr_height' => $data['qr_height'],
            'text_x' => $data['text_x'] ?? (int) round($data['qr_x'] + $data['qr_width'] / 2),
            'text_y' => $data['text_y'] ?? ($data['qr_y'] + $data['qr_height'] + $data['font_size'] + 2),
            'font_size' => $data['font_size'],
            'text_color' => $data['text_color'],
            'is_active' => true,
        ]);

        return $this->success($template->toApi(), status: 201);
    }

    public function modifierTemplate(Request $request, int $id): JsonResponse
    {
        $template = $this->trouver(QrTemplate::class, $id, 'Template non trouvé');

        $data = $request->validate([
            'name' => ['sometimes', 'string', 'max:255'],
            'image' => ['sometimes', 'image', 'mimes:png,jpg,jpeg', 'max:40960'],
            'qr_x' => ['sometimes', 'integer', 'min:0'],
            'qr_y' => ['sometimes', 'integer', 'min:0'],
            'qr_width' => ['sometimes', 'integer', 'min:50'],
            'qr_height' => ['sometimes', 'integer', 'min:50'],
            'font_size' => ['sometimes', 'integer', 'min:8', 'max:200'],
            'text_color' => ['sometimes', 'string', 'max:10'],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        unset($data['image']);

        // Texte recalculé depuis les coordonnées QR (comme Daymond).
        $qrX = $data['qr_x'] ?? $template->qr_x;
        $qrY = $data['qr_y'] ?? $template->qr_y;
        $data['text_x'] = (int) round($qrX + ($data['qr_width'] ?? $template->qr_width) / 2);
        $data['text_y'] = $qrY + ($data['qr_height'] ?? $template->qr_height) + ($data['font_size'] ?? $template->font_size) + 2;

        if ($request->hasFile('image')) {
            Storage::disk(QR_STOCKAGE_DISQUE)->delete($template->file_path);
            $data['file_path'] = $request->file('image')->store('qr_templates', QR_STOCKAGE_DISQUE);
        }

        $template->update($data);

        return $this->success($template->fresh()->toApi());
    }

    public function supprimerTemplate(int $id): JsonResponse
    {
        $template = $this->trouver(QrTemplate::class, $id, 'Template non trouvé');

        if ($template->batches()->exists()) {
            $this->echec(400, 'Impossible de supprimer un template utilisé dans des lots');
        }

        Storage::disk(QR_STOCKAGE_DISQUE)->delete($template->file_path);
        $template->delete();

        return $this->success([]);
    }

    // ── Lots ─────────────────────────────────────────────────────────────────

    public function lots(Request $request): JsonResponse
    {
        $page = QrBatch::with('template')
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest()->latest('id')
            ->paginate(paginate_per_page($request));

        return $this->paginee($page, fn (QrBatch $b) => $b->toApi());
    }

    public function creerLot(Request $request): JsonResponse
    {
        $data = $request->validate([
            'template_id' => ['required', 'exists:qr_templates,id'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'prefix' => ['sometimes', 'nullable', 'string', 'max:10', 'regex:/^[A-Za-z0-9]+$/'],
        ]);

        $template = QrTemplate::find($data['template_id']);
        if (! $template->is_active) {
            $this->echec(400, 'Ce template est inactif');
        }
        if (! QrAfficheService::gdDisponible()) {
            $this->echec(503, "Génération impossible : l'extension PHP GD n'est pas activée sur le serveur.");
        }

        $batch = QrBatch::create([
            'template_id' => $template->id,
            'quantity' => $data['quantity'],
            'prefix' => strtoupper($data['prefix'] ?? QR_PREFIX_DEFAULT),
            'status' => 'pending',
            'generated_count' => 0,
        ]);

        // Hébergement mutualisé sans worker de file d'attente : la génération tourne dans ce
        // même processus PHP, juste après l'envoi de la réponse (l'écran suit /status).
        GenererLotQrJob::dispatchAfterResponse($batch->id);

        return $this->success($batch->fresh('template')->toApi(), status: 201);
    }

    public function lot(int $id): JsonResponse
    {
        return $this->success($this->trouver(QrBatch::class, $id, 'Lot non trouvé')->load('template')->toApi());
    }

    public function statutLot(int $id): JsonResponse
    {
        $batch = $this->trouver(QrBatch::class, $id, 'Lot non trouvé');

        return $this->success([
            'id' => $batch->id,
            'status' => $batch->status,
            'generated_count' => $batch->generated_count,
            'quantity' => $batch->quantity,
            'progress_pct' => $batch->progressPercent(),
            'zip_url' => $batch->zipUrl(),
            'error_message' => $batch->error_message,
        ]);
    }

    // ── QR codes ─────────────────────────────────────────────────────────────

    public function codes(Request $request): JsonResponse
    {
        $page = QrCode::with(['recruteur', 'client.client', 'commerce', 'poster'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('batch_id'), fn ($q) => $q->where('batch_id', $request->integer('batch_id')))
            ->when($request->filled('search'), fn ($q) => $q->where('qr_identifier', 'like', '%'.$request->string('search').'%'))
            ->latest()->latest('id')
            ->paginate(paginate_per_page($request));

        return $this->paginee($page, fn (QrCode $c) => $c->toApi());
    }

    public function statsCodes(): JsonResponse
    {
        return $this->success([
            'total' => QrCode::count(),
            'non_configure' => QrCode::where('status', QR_STATUS_NON_CONFIGURE)->count(),
            'configure' => QrCode::where('status', QR_STATUS_CONFIGURE)->count(),
            'actif' => QrCode::where('status', QR_STATUS_ACTIF)->count(),
            'desactive' => QrCode::where('status', QR_STATUS_DESACTIVE)->count(),
            'total_scans' => (int) QrCode::sum('scan_count'),
        ]);
    }

    public function code(int $id): JsonResponse
    {
        return $this->success($this->trouver(QrCode::class, $id, 'QR code non trouvé')->load(['recruteur', 'client.client', 'commerce', 'poster'])->toApi());
    }

    public function basculerCode(int $id): JsonResponse
    {
        $code = $this->trouver(QrCode::class, $id, 'QR code non trouvé');

        if ($code->status === QR_STATUS_NON_CONFIGURE) {
            $this->echec(400, "Ce QR code n'est pas encore configuré");
        }

        $code->update(['status' => $code->status === QR_STATUS_DESACTIVE ? QR_STATUS_ACTIF : QR_STATUS_DESACTIVE]);

        return $this->success($code->toApi());
    }

    // ── Recruteurs ───────────────────────────────────────────────────────────

    public function recruteurs(Request $request): JsonResponse
    {
        $page = User::where('type_utilisateur', ROLE_RECRUTEUR)
            ->where('statut_compte', '!=', STATUT_COMPTE_SUPPRIME)
            ->with('profilRecruteur')
            ->withCount(['commercesRecrutes as commerces_count'])
            ->when($request->filled('status'), fn ($q) => $q->where('statut_compte', $request->string('status') === 'active' ? STATUT_COMPTE_ACTIF : STATUT_COMPTE_SUSPENDU))
            ->when($request->filled('search'), function ($q) use ($request) {
                $terme = '%'.$request->string('search').'%';
                $q->where(fn ($q2) => $q2->where('nom', 'like', $terme)->orWhere('prenom', 'like', $terme)
                    ->orWhere('telephone', 'like', $terme)->orWhere('email', 'like', $terme));
            })
            ->latest()->latest('id')
            ->paginate(paginate_per_page($request));

        return $this->paginee($page, fn (User $u) => $this->recruteurApi($u));
    }

    public function statsRecruteurs(): JsonResponse
    {
        $base = fn () => User::where('type_utilisateur', ROLE_RECRUTEUR)->where('statut_compte', '!=', STATUT_COMPTE_SUPPRIME);

        return $this->success([
            'total' => $base()->count(),
            'active' => $base()->where('statut_compte', STATUT_COMPTE_ACTIF)->count(),
            'suspended' => $base()->where('statut_compte', '!=', STATUT_COMPTE_ACTIF)->count(),
            'total_commerces' => Commerce::count(),
            'total_paid' => (int) RecruteurWallet::sum('total_earned'),
        ]);
    }

    public function recruteur(int $id): JsonResponse
    {
        $user = User::where('type_utilisateur', ROLE_RECRUTEUR)->with('profilRecruteur')
            ->withCount(['commercesRecrutes as commerces_count'])->find($id);
        if (! $user) {
            $this->echec(404, 'Recruteur non trouvé');
        }

        $commerces = Commerce::with(['qrCode', 'photos'])->where('recruteur_id', $user->id)->latest()->get();

        return $this->success($this->recruteurApi($user) + [
            'commerces' => $commerces->map(fn (Commerce $c) => $c->toApi())->values(),
        ]);
    }

    public function basculerRecruteur(int $id): JsonResponse
    {
        $user = User::where('type_utilisateur', ROLE_RECRUTEUR)->find($id);
        if (! $user) {
            $this->echec(404, 'Recruteur non trouvé');
        }

        $suspendre = $user->statut_compte === STATUT_COMPTE_ACTIF;
        $user->update(['statut_compte' => $suspendre ? STATUT_COMPTE_SUSPENDU : STATUT_COMPTE_ACTIF]);
        if ($suspendre) {
            $user->tokens()->delete();
        }

        return $this->success($this->recruteurApi($user->fresh('profilRecruteur')));
    }

    // ── Commerces ────────────────────────────────────────────────────────────

    public function commerces(Request $request): JsonResponse
    {
        $page = Commerce::with(['recruteur', 'qrCode', 'photos', 'client.client'])
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('agent_id'), fn ($q) => $q->where('recruteur_id', $request->integer('agent_id')))
            ->when($request->filled('activity'), fn ($q) => $q->where('activity', $request->string('activity')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $terme = '%'.$request->string('search').'%';
                $q->where(fn ($q2) => $q2->where('name', 'like', $terme)->orWhere('phone', 'like', $terme)->orWhere('manager_name', 'like', $terme));
            })
            ->latest()->latest('id')
            ->paginate(paginate_per_page($request));

        return $this->paginee($page, fn (Commerce $c) => $c->toApi());
    }

    public function statsCommerces(): JsonResponse
    {
        return $this->success([
            'total' => Commerce::count(),
            'actif' => Commerce::where('status', 'actif')->count(),
            'inactif' => Commerce::where('status', 'inactif')->count(),
            'suspendu' => Commerce::where('status', 'suspendu')->count(),
            'total_scans' => (int) Commerce::sum('scan_count'),
        ]);
    }

    public function commerce(int $id): JsonResponse
    {
        return $this->success($this->trouver(Commerce::class, $id, 'Commerce non trouvé')
            ->load(['recruteur', 'qrCode', 'photos', 'client.client'])->toApi());
    }

    public function basculerCommerce(int $id): JsonResponse
    {
        $commerce = $this->trouver(Commerce::class, $id, 'Commerce non trouvé')->load('qrCode');
        $actif = $commerce->status !== 'actif';

        $commerce->update(['status' => $actif ? 'actif' : 'suspendu']);
        $commerce->qrCode?->update(['status' => $actif ? QR_STATUS_ACTIF : QR_STATUS_DESACTIVE]);

        return $this->success($commerce->toApi());
    }

    // ── Retraits des recruteurs ──────────────────────────────────────────────

    public function retraits(Request $request): JsonResponse
    {
        $page = RecruteurWithdrawalRequest::with(['recruteur.profilRecruteur', 'admin'])
            ->when($request->filled('agent_id'), fn ($q) => $q->where('recruteur_id', $request->integer('agent_id')))
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->latest()->latest('id')
            ->paginate(10);

        return $this->paginee($page, fn (RecruteurWithdrawalRequest $r) => $r->toApi(true));
    }

    public function validerRetrait(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'reference' => ['required', 'string', 'max:100', Rule::unique('recruteur_withdrawal_requests', 'reference')->ignore($id)],
        ]);

        $retrait = $this->trouver(RecruteurWithdrawalRequest::class, $id, 'Demande introuvable');
        if ($retrait->status !== 'enattente') {
            $this->echec(409, 'Cette demande a déjà été traitée');
        }

        DB::transaction(function () use ($retrait, $data, $request) {
            $wallet = RecruteurWallet::pour($retrait->recruteur_id);
            if (! $wallet->debitInstant($retrait->amount, "Retrait #{$retrait->id} validé — {$retrait->method}: {$retrait->details}")) {
                $this->echec(400, "Solde insuffisant (disponible : {$wallet->instant_balance} FCFA)");
            }

            $retrait->update(['reference' => $data['reference'], 'admin_id' => $request->user()->id, 'status' => 'valide']);
        });

        NotificationOrdispace::create([
            'user_id' => $retrait->recruteur_id,
            'type_notification' => 'retrait_valide',
            'lu' => false,
            'date_envoi' => now(),
            'titre' => 'Retrait validé',
            'contenu' => "Votre retrait de {$retrait->amount} FCFA a été envoyé (réf. {$data['reference']}).",
        ]);

        return $this->success($retrait->fresh(['recruteur.profilRecruteur', 'admin'])->toApi(true));
    }

    public function refuserRetrait(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['remarque' => ['required', 'string', 'max:1000']]);

        $retrait = $this->trouver(RecruteurWithdrawalRequest::class, $id, 'Demande introuvable');
        if ($retrait->status !== 'enattente') {
            $this->echec(409, 'Cette demande a déjà été traitée');
        }

        $retrait->update(['remarque' => $data['remarque'], 'admin_id' => $request->user()->id, 'status' => 'refuse']);

        NotificationOrdispace::create([
            'user_id' => $retrait->recruteur_id,
            'type_notification' => 'retrait_refuse',
            'lu' => false,
            'date_envoi' => now(),
            'titre' => 'Retrait refusé',
            'contenu' => "Votre demande de retrait de {$retrait->amount} FCFA a été refusée : {$data['remarque']}",
        ]);

        return $this->success($retrait->fresh(['recruteur.profilRecruteur', 'admin'])->toApi(true));
    }

    // ── Utilitaires ──────────────────────────────────────────────────────────

    private function recruteurApi(User $user): array
    {
        $wallet = RecruteurWallet::pour($user->id);
        $progress = RecruteurWeeklyProgress::getOrCreateCurrent($user->id);

        return [
            'id' => $user->id,
            'name' => $user->nomComplet(),
            'phone' => $user->telephone,
            'email' => $user->email,
            'city' => $user->profilRecruteur?->ville,
            'status' => $user->statut_compte === STATUT_COMPTE_ACTIF ? 'active' : 'suspended',
            'wallet' => [
                'instant_balance' => $wallet->instant_balance,
                'weekly_balance' => $wallet->weekly_balance,
                'total_earned' => $wallet->total_earned,
            ],
            'commerces_count' => $user->commerces_count ?? Commerce::where('recruteur_id', $user->id)->count(),
            'current_week' => [
                'total_commerces' => $progress->total_commerces,
                'payment_amount' => $progress->calculatePayment(),
                'status' => $progress->status,
            ],
            'created_at' => $user->created_at?->format('d/m/Y H:i'),
            'created_at_fr' => $user->created_at?->locale('fr')->isoFormat('D MMMM YYYY'),
        ];
    }

    /** Réponse paginée au format Daymond : data = éléments, meta = pagination. */
    private function paginee(LengthAwarePaginator $page, callable $versApi): JsonResponse
    {
        return $this->success($page->getCollection()->map($versApi)->values(), [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
        ]);
    }

    /**
     * @template T of \Illuminate\Database\Eloquent\Model
     *
     * @param  class-string<T>  $classe
     * @return T
     */
    private function trouver(string $classe, int $id, string $message)
    {
        return $classe::find($id) ?? $this->echec(404, $message);
    }

    private function echec(int $statut, string $message): never
    {
        throw new HttpException($statut, $message);
    }
}
