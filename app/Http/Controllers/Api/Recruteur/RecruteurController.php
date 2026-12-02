<?php

namespace App\Http\Controllers\Api\Recruteur;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Commerce;
use App\Models\CommercePhoto;
use App\Models\QrCode;
use App\Models\RecruteurWallet;
use App\Models\RecruteurWeeklyProgress;
use App\Models\RecruteurWithdrawalRequest;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Espace Recruteur (ex-« agent terrain » Daymond) — tableau de bord, scan et
 * association des affiches QR, enregistrement des commerces, portefeuille.
 * Logique métier reprise telle quelle ; seul le « seller » Daymond devient
 * le compte client Ordi'Space du commerçant (identifié par son code de
 * parrainage, ex. ACHAT-KO-2026).
 */
class RecruteurController extends Controller
{
    // ── Tableau de bord ──────────────────────────────────────────────────────

    public function dashboard(Request $request): JsonResponse
    {
        $user = $request->user();
        $wallet = RecruteurWallet::pour($user->id);
        $progress = RecruteurWeeklyProgress::getOrCreateCurrent($user->id);

        return $this->success([
            'agent' => [
                'id' => $user->id,
                'name' => $user->nomComplet(),
                'phone' => $user->telephone,
                'email' => $user->email,
                'city' => $user->profilRecruteur?->ville,
                'status' => $user->statut_compte === STATUT_COMPTE_ACTIF ? 'active' : 'suspended',
            ],
            'wallet' => [
                'instant_balance' => $wallet->instant_balance,
                'weekly_balance' => $wallet->weekly_balance,
                'total_earned' => $wallet->total_earned,
            ],
            'weekly_progress' => $this->progressionApi($progress),
            'total_commerces_all_time' => Commerce::where('recruteur_id', $user->id)->count(),
            'streak_days' => $this->calculerSerie($user->id),
            'badge' => $this->calculerBadge($progress->total_commerces),
        ]);
    }

    // ── QR : scan de l'affiche (N°1), du commerçant (N°2), association ─────

    public function verifierQr(string $qrIdentifier): JsonResponse
    {
        $qrCode = QrCode::where('qr_identifier', $qrIdentifier)->first();

        if (! $qrCode) {
            $this->echec(404, 'QR code non reconnu');
        }
        if ($qrCode->status === QR_STATUS_DESACTIVE) {
            $this->echec(403, 'Ce QR code est désactivé');
        }
        if ($qrCode->status !== QR_STATUS_NON_CONFIGURE) {
            $this->echec(409, 'Ce QR code est déjà configuré');
        }

        return $this->success([
            'qr_code' => [
                'id' => $qrCode->id,
                'qr_identifier' => $qrCode->qr_identifier,
                'status' => $qrCode->status,
                'public_url' => $qrCode->getPublicUrl(),
            ],
        ]);
    }

    /**
     * Scan N°2 : le code de parrainage du commerçant (ou un lien qui le
     * contient). Le commerçant doit avoir créé son compte client Ordi'Space.
     */
    public function verifierCommercant(Request $request): JsonResponse
    {
        $data = $request->validate(['affiliate_link' => ['required', 'string', 'max:500']]);

        $client = $this->trouverCommercant($data['affiliate_link']);

        if (! $client) {
            $this->echec(404, "Code de parrainage non reconnu. Vérifiez que le commerçant a bien créé son compte client Ordi'Space.");
        }

        return $this->success([
            'seller' => [
                'id' => $client->user->id,
                'first_name' => $client->user->prenom ?? '',
                'last_name' => $client->user->nom,
                'nom_boutique' => $client->code_parrainage,
                'affiliate_link' => $data['affiliate_link'],
                'referral_code' => $client->code_parrainage,
            ],
        ]);
    }

    public function associer(Request $request): JsonResponse
    {
        $data = $request->validate([
            'qr_identifier' => ['required', 'string'],
            'affiliate_link' => ['required', 'string', 'max:500'],
            'seller_id' => ['required', 'integer', Rule::exists('users', 'id')->where('type_utilisateur', ROLE_CLIENT)],
        ]);

        $qrCode = QrCode::where('qr_identifier', $data['qr_identifier'])->first();

        if (! $qrCode || $qrCode->status !== QR_STATUS_NON_CONFIGURE) {
            $this->echec(409, "Ce QR code n'est plus disponible");
        }
        if (QrCode::where('client_id', $data['seller_id'])->whereIn('status', [QR_STATUS_CONFIGURE, QR_STATUS_ACTIF])->exists()) {
            $this->echec(409, 'Ce commerçant a déjà un QR code actif');
        }
        if (Commerce::where('client_id', $data['seller_id'])->exists()) {
            $this->echec(409, 'Ce commerçant est déjà enregistré dans le système');
        }

        $qrCode->update([
            'status' => QR_STATUS_CONFIGURE,
            'client_id' => $data['seller_id'],
            'recruteur_id' => $request->user()->id,
            'affiliate_link' => $data['affiliate_link'],
        ]);

        return $this->success([
            'qr_id' => $qrCode->id,
            'qr_identifier' => $qrCode->qr_identifier,
            'status' => $qrCode->status,
        ]);
    }

    // ── Commerces ────────────────────────────────────────────────────────────

    public function commerces(Request $request): JsonResponse
    {
        $commerces = Commerce::with(['qrCode', 'photos', 'client.client'])
            ->where('recruteur_id', $request->user()->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->string('status')))
            ->when($request->filled('search'), function ($q) use ($request) {
                $terme = '%'.$request->string('search').'%';
                $q->where(fn ($q2) => $q2->where('name', 'like', $terme)->orWhere('phone', 'like', $terme));
            })
            ->latest()
            ->paginate(paginate_per_page($request));

        return $this->success(
            $commerces->getCollection()->map(fn (Commerce $c) => $c->toApi())->values(),
            $this->metaPagination($commerces)
        );
    }

    public function enregistrerCommerce(Request $request): JsonResponse
    {
        $data = $request->validate([
            'qr_code_id' => ['required', 'integer', 'exists:qr_codes,id'],
            'seller_id' => ['required', 'integer', Rule::exists('users', 'id')->where('type_utilisateur', ROLE_CLIENT)],
            'name' => ['required', 'string', 'max:255'],
            'manager_name' => ['required', 'string', 'max:255'],
            'phone' => ['required', 'string', 'max:20', 'unique:commerces,phone'],
            'activity' => ['required', Rule::in(COMMERCE_ACTIVITES)],
            'photo_facade' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'photo_interior' => ['required', 'image', 'mimes:png,jpg,jpeg,webp', 'max:5120'],
            'latitude' => ['sometimes', 'nullable', 'numeric', 'between:-90,90'],
            'longitude' => ['sometimes', 'nullable', 'numeric', 'between:-180,180'],
        ]);

        $recruteur = $request->user();
        $qrCode = QrCode::find($data['qr_code_id']);

        if ($qrCode->status !== QR_STATUS_CONFIGURE) {
            $this->echec(409, 'Ce QR code n\'est pas dans l\'état "configuré"');
        }
        if ($qrCode->recruteur_id !== $recruteur->id) {
            $this->echec(403, "Ce QR code n'est pas assigné à votre compte");
        }
        if (Commerce::where('client_id', $data['seller_id'])->exists()) {
            $this->echec(409, 'Ce commerçant est déjà enregistré dans le système');
        }

        $commerce = DB::transaction(function () use ($data, $request, $recruteur, $qrCode) {
            $commerce = Commerce::create([
                'recruteur_id' => $recruteur->id,
                'qr_code_id' => $qrCode->id,
                'client_id' => $data['seller_id'],
                'name' => $data['name'],
                'manager_name' => $data['manager_name'],
                'phone' => $data['phone'],
                'activity' => $data['activity'],
                'status' => 'actif',
                'latitude' => $data['latitude'] ?? null,
                'longitude' => $data['longitude'] ?? null,
            ]);

            foreach (['facade' => 'photo_facade', 'interior' => 'photo_interior'] as $type => $champ) {
                CommercePhoto::create([
                    'commerce_id' => $commerce->id,
                    'type' => $type,
                    'file_path' => $request->file($champ)->store('commerce_photos/'.$commerce->id, QR_STOCKAGE_DISQUE),
                ]);
            }

            $qrCode->update(['status' => QR_STATUS_ACTIF]);

            RecruteurWallet::pour($recruteur->id)->creditInstant(RECRUTEUR_INSTANT_COMMISSION, "Commerce validé: {$commerce->name}");
            RecruteurWeeklyProgress::getOrCreateCurrent($recruteur->id)->addCommerce();

            return $commerce;
        });

        return $this->success($commerce->load(['qrCode', 'photos', 'client.client'])->toApi(), status: 201);
    }

    public function commerce(Request $request, int $id): JsonResponse
    {
        $commerce = Commerce::with(['qrCode', 'photos', 'client.client'])
            ->where('recruteur_id', $request->user()->id)
            ->find($id);

        if (! $commerce) {
            $this->echec(404, 'Commerce non trouvé');
        }

        return $this->success($commerce->toApi());
    }

    // ── Portefeuille ─────────────────────────────────────────────────────────

    public function portefeuille(Request $request): JsonResponse
    {
        $user = $request->user();
        $wallet = RecruteurWallet::pour($user->id);
        $progress = RecruteurWeeklyProgress::getOrCreateCurrent($user->id);

        $transactions = $wallet->transactions()->latest()->latest('id')->paginate(paginate_per_page($request));
        $retraits = RecruteurWithdrawalRequest::where('recruteur_id', $user->id)->latest()->latest('id')->take(10)->get();

        return $this->success([
            'instant_balance' => $wallet->instant_balance,
            'weekly_balance' => $wallet->weekly_balance,
            'total_earned' => $wallet->total_earned,
            'weekly_progress' => $this->progressionApi($progress),
            'transactions' => $transactions->getCollection()->map(fn ($t) => [
                'id' => $t->id,
                'type' => $t->type,
                'amount' => $t->amount,
                'description' => $t->description,
                'week_ref' => $t->week_ref,
                'status' => $t->status,
                'date' => $t->created_at->format('d/m/Y H:i'),
            ])->values(),
            'pagination' => [
                'current_page' => $transactions->currentPage(),
                'last_page' => $transactions->lastPage(),
                'total' => $transactions->total(),
            ],
            'withdrawal_requests' => $retraits->map(fn ($r) => $r->toApi())->values(),
        ]);
    }

    public function retraits(Request $request): JsonResponse
    {
        $retraits = RecruteurWithdrawalRequest::where('recruteur_id', $request->user()->id)
            ->latest()->latest('id')
            ->paginate(paginate_per_page($request));

        return $this->success([
            'data' => $retraits->getCollection()->map(fn ($r) => $r->toApi())->values(),
            'pagination' => [
                'current_page' => $retraits->currentPage(),
                'last_page' => $retraits->lastPage(),
                'total' => $retraits->total(),
            ],
        ]);
    }

    public function demanderRetrait(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'integer', 'min:'.RECRUTEUR_RETRAIT_MINIMUM],
            'method' => ['required', 'string', 'max:50'],
            'details' => ['required', 'string', 'max:255'],
        ]);

        $user = $request->user();
        $wallet = RecruteurWallet::pour($user->id);

        if ($wallet->instant_balance < $data['amount']) {
            $this->echec(400, 'Solde insuffisant');
        }
        if (RecruteurWithdrawalRequest::where('recruteur_id', $user->id)->where('status', 'enattente')->exists()) {
            $this->echec(409, 'Vous avez déjà une demande de retrait en attente');
        }

        $retrait = RecruteurWithdrawalRequest::create([
            'recruteur_id' => $user->id,
            'amount' => $data['amount'],
            'method' => $data['method'],
            'details' => $data['details'],
            'status' => 'enattente',
        ]);

        return $this->success($retrait->toApi(), status: 201);
    }

    public function annulerRetrait(Request $request, int $id): JsonResponse
    {
        $retrait = RecruteurWithdrawalRequest::where('id', $id)->where('recruteur_id', $request->user()->id)->first();

        if (! $retrait) {
            $this->echec(404, 'Demande introuvable');
        }
        if ($retrait->status !== 'enattente') {
            $this->echec(400, "Impossible d'annuler une demande déjà traitée");
        }

        $retrait->update(['status' => 'annule']);

        return $this->success([]);
    }

    // ── Utilitaires ──────────────────────────────────────────────────────────

    /**
     * Retrouve le commerçant depuis ce que le Recruteur a scanné/saisi : le
     * code de parrainage seul, ou un texte (lien) qui le contient.
     */
    private function trouverCommercant(string $saisie): ?Client
    {
        // Jetons possibles : la saisie entière, puis chaque morceau d'un lien
        // (ex. https://…/?parrain=ACHAT-KO-2026 → « ACHAT-KO-2026 »).
        $saisie = strtoupper(trim($saisie));
        $jetons = array_values(array_unique(array_filter([
            $saisie,
            ...preg_split('/[^A-Z0-9-]+/', $saisie) ?: [],
        ])));

        $client = Client::with('user')->whereIn('code_parrainage', $jetons)->first();

        return $client?->user?->type_utilisateur === ROLE_CLIENT ? $client : null;
    }

    private function progressionApi(RecruteurWeeklyProgress $progress): array
    {
        return [
            'week_start' => $progress->week_start->format('d/m/Y'),
            'week_end' => $progress->week_end->format('d/m/Y'),
            'total_commerces' => $progress->total_commerces,
            'weekly_quota' => RECRUTEUR_WEEKLY_QUOTA,
            'remaining' => $progress->getRemainingCommerces(),
            'progress_percent' => $progress->getProgressPercentage(),
            'estimated_payment' => $progress->calculatePayment(),
            'daily_counts' => (object) ($progress->daily_counts ?? []),
        ];
    }

    private function calculerSerie(int $recruteurId): int
    {
        $jours = Commerce::where('recruteur_id', $recruteurId)
            ->pluck('created_at')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        if ($jours === []) {
            return 0;
        }

        $aujourdhui = now()->toDateString();
        $hier = now()->subDay()->toDateString();

        if (! in_array($aujourdhui, $jours, true) && ! in_array($hier, $jours, true)) {
            return 0;
        }

        $attendu = in_array($aujourdhui, $jours, true) ? $aujourdhui : $hier;
        $serie = 0;
        foreach ($jours as $jour) {
            if ($jour !== $attendu) {
                break;
            }
            $serie++;
            $attendu = Carbon::parse($attendu)->subDay()->toDateString();
        }

        return $serie;
    }

    private function calculerBadge(int $commercesSemaine): ?string
    {
        return match (true) {
            $commercesSemaine >= RECRUTEUR_WEEKLY_QUOTA => 'gold',
            $commercesSemaine >= 45 => 'silver',
            $commercesSemaine >= 15 => 'bronze',
            default => null,
        };
    }

    private function metaPagination($paginator): array
    {
        return [
            'current_page' => $paginator->currentPage(),
            'last_page' => $paginator->lastPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
        ];
    }

    /** Erreur métier avec son message (abort(404) le remplacerait par « Ressource introuvable »). */
    private function echec(int $statut, string $message): never
    {
        throw new HttpException($statut, $message);
    }
}
