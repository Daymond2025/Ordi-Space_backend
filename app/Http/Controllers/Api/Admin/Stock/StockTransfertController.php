<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Stock\StockTransfert;
use App\Services\Stock\StockConst;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Transferts entre lieux (§4) : départ scanné, réception scannée, écarts déclarés. */
class StockTransfertController extends StockBaseController
{
    public function index(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $f = $request->validate([
            'onglet' => ['nullable', Rule::in(['en_transit', 'a_recevoir', 'recus', 'avec_ecart'])],
            'lieu_id' => ['nullable', 'integer'],
            'date_debut' => ['nullable', 'date'],
            'date_fin' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $limites = $droits->lieuxLimites();
        $monLieu = $droits->lieuId;

        $base = StockTransfert::query()
            ->when($limites !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('lieu_depart_id', $limites)->orWhereIn('lieu_arrivee_id', $limites)))
            ->when($f['lieu_id'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('lieu_depart_id', $v)->orWhere('lieu_arrivee_id', $v)))
            ->when($f['date_debut'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($f['date_fin'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where('numero', 'like', "%{$v}%"));

        $compteurs = [
            'en_transit' => (clone $base)->where('statut', 'en_transit')->count(),
            'a_recevoir' => $monLieu ? (clone $base)->where('statut', 'en_transit')->where('lieu_arrivee_id', $monLieu)->count() : 0,
            'recus' => (clone $base)->where('statut', 'recu')->count(),
            'avec_ecart' => (clone $base)->where('statut', 'recu_avec_ecart')->count(),
        ];

        $onglet = $f['onglet'] ?? 'en_transit';
        $requete = match ($onglet) {
            'a_recevoir' => (clone $base)->where('statut', 'en_transit')->where('lieu_arrivee_id', $monLieu ?? 0),
            'recus' => (clone $base)->where('statut', 'recu'),
            'avec_ecart' => (clone $base)->where('statut', 'recu_avec_ecart'),
            default => (clone $base)->where('statut', 'en_transit'),
        };
        $delai = StockConst::reglage('stock_delai_reception_h');

        $page = $requete->with('lieuDepart', 'lieuArrivee', 'creePar:id,nom,prenom,email')->withCount('lignes')
            ->orderByDesc('id')->paginate(25)
            ->through(fn (StockTransfert $t) => [
                'id' => $t->id,
                'numero' => $t->numero,
                'date_depart' => $t->created_at,
                'de' => self::lieuCourt($t->lieuDepart),
                'vers' => self::lieuCourt($t->lieuArrivee),
                'articles' => $t->lignes_count,
                'cree_par' => self::nomUser($t->creePar),
                'statut' => $t->statut,
                'heures_ecoulees' => (int) $t->created_at->diffInHours($t->recu_le ?? now()),
                'en_retard' => $t->statut === 'en_transit' && $t->created_at->diffInHours(now()) >= $delai,
            ]);

        return $this->success(['compteurs' => $compteurs, 'transferts' => $page]);
    }

    public function show(Request $request, StockTransfert $transfert): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($transfert->lieu_depart_id) || $droits->peutAgirSurLieu($transfert->lieu_arrivee_id));
        $transfert->load('lignes.unite.stockProduit', 'lignes.unite.lieu', 'lieuDepart', 'lieuArrivee', 'creePar:id,nom,prenom,email', 'recuPar:id,nom,prenom,email');

        return $this->success([
            'id' => $transfert->id,
            'numero' => $transfert->numero,
            'statut' => $transfert->statut,
            'de' => self::lieuCourt($transfert->lieuDepart),
            'vers' => self::lieuCourt($transfert->lieuArrivee),
            'motif' => $transfert->motif,
            'transporte_par' => $transfert->transporte_par,
            'cout_transport' => $droits->voitPrixAchat() ? $transfert->cout_transport : null,
            'cree_par' => self::nomUser($transfert->creePar),
            'recu_par' => self::nomUser($transfert->recuPar),
            'date_depart' => $transfert->created_at,
            'recu_le' => $transfert->recu_le,
            'lignes' => $transfert->lignes->map(fn ($l) => self::uniteCourte($l->unite, $droits) + [
                'etat_reception' => $l->etat_reception,
                'motif_ecart' => $l->motif_ecart,
                'photo_ecart' => $l->photo_ecart,
            ]),
            'peut_recevoir' => $transfert->statut === 'en_transit'
                && ($droits->lieuxLimites() === null || $droits->peutAgirSurLieu($transfert->lieu_arrivee_id)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger(! $droits->estDG() ? in_array($droits->role, [StockConst::ROLE_GESTIONNAIRE, StockConst::ROLE_COORDINATEUR, StockConst::ROLE_RESPONSABLE_RELAIS], true) : true);

        $data = $request->validate([
            'lieu_depart_id' => ['required', 'integer', 'exists:stock_lieux,id'],
            'lieu_arrivee_id' => ['required', 'integer', 'different:lieu_depart_id', Rule::exists('stock_lieux', 'id')->where('statut', 'actif')],
            'motif' => ['required', Rule::in(StockConst::MOTIFS_TRANSFERT)],
            'transporte_par' => ['required', 'string', 'max:120'],
            'cout_transport' => ['nullable', 'numeric', 'min:0'],
            'unites' => ['array'],
            'unites.*' => ['integer'],
            'quantites' => ['array'],
            'quantites.*' => ['integer', 'min:0'],
            'codes' => ['array'],
            'codes.*' => ['string', 'max:100'],
        ], ['lieu_arrivee_id.different' => 'Le lieu d’arrivée doit être différent du lieu de départ.']);
        $droits->exiger($droits->peutAgirSurLieu((int) $data['lieu_depart_id']), 'Vous ne pouvez transférer que depuis votre lieu.');

        $t = StockService::creerTransfert($data, $data['unites'] ?? [], $data['quantites'] ?? [], $data['codes'] ?? [], $request->user());

        return $this->success(['id' => $t->id, 'numero' => $t->numero], [], 201);
    }

    public function recevoir(Request $request, StockTransfert $transfert): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->lieuxLimites() === null || $droits->peutAgirSurLieu($transfert->lieu_arrivee_id), 'Seul le lieu d’arrivée réceptionne ce transfert.');

        $data = $request->validate([
            'codes' => ['array'],
            'codes.*' => ['string', 'max:100'],
            'quantites' => ['array'],
            'quantites.*' => ['integer', 'min:0'],
            'ecarts' => ['array'],
            'ecarts.*.etat' => ['required', Rule::in(['manquant', 'abime'])],
            'ecarts.*.motif' => ['required', 'string', 'min:5', 'max:500'],
            'photos_ecart' => ['array'],
            'photos_ecart.*' => ['image', 'max:10240'],
        ], ['ecarts.*.motif.required' => 'Le motif de l’écart est obligatoire.']);

        $ecarts = [];
        foreach ($data['ecarts'] ?? [] as $uniteId => $e) {
            $photo = $request->file("photos_ecart.{$uniteId}");
            if (! $photo) {
                throw \Illuminate\Validation\ValidationException::withMessages(['photos_ecart' => ['La photo de l’écart est obligatoire.']]);
            }
            $ecarts[(int) $uniteId] = $e + ['photo' => $this->stockerPrive($photo, 'ecarts')];
        }

        StockService::recevoirTransfert($transfert, $data['codes'] ?? [], $data['quantites'] ?? [], $ecarts, $request->user());

        return $this->success(['statut' => $transfert->fresh()->statut]);
    }
}
