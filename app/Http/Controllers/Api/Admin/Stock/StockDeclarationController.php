<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Stock\StockDeclaration;
use App\Models\Stock\StockInventaire;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockUnite;
use App\Services\Stock\StockConst;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Déclarations (casse, perte, vol, corrections, restitution) et inventaires (§7). */
class StockDeclarationController extends StockBaseController
{
    public function index(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $f = $request->validate([
            'onglet' => ['nullable', Rule::in(['a_valider', 'validee', 'refusee'])],
            'lieu_id' => ['nullable', 'integer'],
            'type' => ['nullable', Rule::in(StockConst::TYPES_DECLARATION)],
            'date_debut' => ['nullable', 'date'],
            'date_fin' => ['nullable', 'date'],
        ]);
        $limites = $droits->lieuxLimites();
        $base = StockDeclaration::query()
            ->when($limites !== null, fn ($q) => $q->whereIn('lieu_id', $limites))
            ->when($f['lieu_id'] ?? null, fn ($q, $v) => $q->where('lieu_id', $v))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['date_debut'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '>=', $v))
            ->when($f['date_fin'] ?? null, fn ($q, $v) => $q->whereDate('created_at', '<=', $v));
        $compteurs = (clone $base)->selectRaw('statut, COUNT(*) as n')->groupBy('statut')->pluck('n', 'statut');

        $page = (clone $base)->where('statut', $f['onglet'] ?? 'a_valider')
            ->with('lieu', 'stockProduit', 'declarePar:id,nom,prenom,email', 'validePar:id,nom,prenom,email')
            ->orderByDesc('id')->paginate(25)
            ->through(fn (StockDeclaration $d) => [
                'id' => $d->id,
                'numero' => $d->numero,
                'date' => $d->created_at,
                'type' => $d->type,
                'lieu' => self::lieuCourt($d->lieu),
                'article' => $d->stockProduit?->nom,
                'quantite' => $d->quantite,
                'unites' => ! empty($d->unites) ? StockUnite::whereIn('id', $d->unites)->get()->map(fn ($u) => ['id' => $u->id, 'identifiant' => $u->identifiant]) : [],
                'numero_serie' => $d->numero_serie,
                'motif' => $d->motif,
                'photo' => $d->photo,
                'valeur' => $droits->estDG() ? ($d->valeur ?? ($d->statut === 'a_valider' ? (float) StockService::unitesPourDeclaration($d)->sum('prix_achat') : null)) : null,
                'declare_par' => self::nomUser($d->declarePar),
                'valide_par' => self::nomUser($d->validePar),
                'motif_refus' => $d->motif_refus,
                'statut' => $d->statut,
                'transfert_id' => $d->transfert_id,
                'inventaire_id' => $d->inventaire_id,
            ]);

        return $this->success(['compteurs' => $compteurs, 'declarations' => $page, 'peut_valider' => $droits->estDG()]);
    }

    public function store(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $estCorrection = str_starts_with((string) $request->input('type'), 'correction');
        $data = $request->validate([
            'type' => ['required', Rule::in(StockConst::TYPES_DECLARATION)],
            'lieu_id' => ['required', 'integer', 'exists:stock_lieux,id'],
            'stock_produit_id' => ['required', 'integer', 'exists:stock_produits,id'],
            'unites' => ['array'],
            'unites.*' => ['integer'],
            'codes' => ['array'],
            'codes.*' => ['string', 'max:100'],
            'quantite' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'numero_serie' => ['nullable', 'string', 'max:100'],
            'prix_achat' => ['nullable', 'numeric', 'gt:0'],
            'motif' => ['required', 'string', 'min:20', 'max:2000'],
            'photo' => [$estCorrection ? 'nullable' : 'required', 'image', 'max:10240'],
        ], [
            'motif.min' => 'Le motif détaillé doit faire au moins 20 caractères.',
            'photo.required' => 'La photo ou le justificatif est obligatoire.',
        ]);
        $droits->exiger($droits->peutAgirSurLieu((int) $data['lieu_id']), 'Vous ne pouvez déclarer que pour votre lieu.');
        $produit = StockProduit::findOrFail($data['stock_produit_id']);

        // Produit suivi : on désigne les unités (cochées ou scannées).
        $uniteIds = $data['unites'] ?? [];
        if ($produit->suivi_serie && $data['type'] !== 'correction_plus') {
            $candidates = StockUnite::where('stock_produit_id', $produit->id)->where('lieu_id', $data['lieu_id'])->where('statut', StockConst::U_EN_STOCK)->get();
            foreach ($data['codes'] ?? [] as $code) {
                $u = StockService::trouverUnite($code, $candidates);
                if (! $u) {
                    throw ValidationException::withMessages(['codes' => ["Le numéro {$code} n’est pas disponible dans ce lieu pour ce produit."]]);
                }
                $uniteIds[] = $u->id;
            }
            $uniteIds = array_values(array_unique(array_map('intval', $uniteIds)));
            if (! $uniteIds) {
                throw ValidationException::withMessages(['unites' => ['Scannez ou cochez au moins une unité.']]);
            }
            if ($candidates->whereIn('id', $uniteIds)->count() !== count($uniteIds)) {
                throw ValidationException::withMessages(['unites' => ['Une unité choisie n’est pas disponible dans ce lieu.']]);
            }
        }
        if ($data['type'] === 'correction_plus') {
            if ($produit->suivi_serie && blank($data['numero_serie'] ?? null)) {
                throw ValidationException::withMessages(['numero_serie' => ['Le numéro de série de l’unité trouvée est obligatoire.']]);
            }
            if ($produit->suivi_serie && StockUnite::whereRaw('UPPER(numero_serie_fabricant) = ?', [StockConst::normaliserCode($data['numero_serie'])])->exists()) {
                throw ValidationException::withMessages(['numero_serie' => ['Ce numéro existe déjà dans le système.']]);
            }
        }

        $quantite = $uniteIds ? count($uniteIds) : max(1, (int) ($data['quantite'] ?? 1));
        $d = StockDeclaration::create([
            'numero' => StockService::numero('DEC', StockDeclaration::class),
            'type' => $data['type'],
            'lieu_id' => $data['lieu_id'],
            'stock_produit_id' => $produit->id,
            'unites' => $uniteIds ?: null,
            'quantite' => $quantite,
            'numero_serie' => $data['numero_serie'] ?? null,
            'prix_achat' => $data['prix_achat'] ?? null,
            'motif' => $data['motif'],
            'photo' => $this->stockerPrive($request->file('photo'), 'declarations'),
            'declare_par' => $request->user()->id,
        ]);

        return $this->success(['id' => $d->id, 'numero' => $d->numero], [], 201);
    }

    public function valider(Request $request, StockDeclaration $declaration): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'Seul le DG valide les déclarations.');
        StockService::validerDeclaration($declaration, $request->user());

        return $this->success(['statut' => 'validee']);
    }

    public function refuser(Request $request, StockDeclaration $declaration): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'Seul le DG refuse les déclarations.');
        $data = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:1000']], ['motif.required' => 'Le motif du refus est obligatoire.']);
        StockService::refuserDeclaration($declaration, $request->user(), $data['motif']);

        return $this->success(['statut' => 'refusee']);
    }

    // ------------------------------------------------------------- inventaires

    public function inventaires(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $limites = $droits->lieuxLimites();
        $liste = StockInventaire::with('lieu', 'commencePar:id,nom,prenom,email')
            ->when($limites !== null, fn ($q) => $q->whereIn('lieu_id', $limites))
            ->orderByDesc('id')->limit(50)->get()
            ->map(fn (StockInventaire $i) => [
                'id' => $i->id, 'lieu' => self::lieuCourt($i->lieu), 'statut' => $i->statut,
                'commence_le' => $i->created_at, 'termine_le' => $i->termine_le, 'envoye_le' => $i->envoye_le,
                'commence_par' => self::nomUser($i->commencePar),
                'ecarts' => collect($i->resultat['lignes'] ?? [])->where('ecart', '!=', 0)->count(),
            ]);

        return $this->success($liste);
    }

    /** « Commencer » (gestionnaire) : le stock du lieu est figé pendant le comptage. */
    public function commencerInventaire(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->estGestionnaire() || $droits->estDG(), 'Seule la gestionnaire lance un inventaire.');
        $data = $request->validate(['lieu_id' => ['required', 'integer', Rule::exists('stock_lieux', 'id')->where('statut', 'actif')]]);
        abort_if(StockInventaire::where('lieu_id', $data['lieu_id'])->where('statut', 'en_cours')->exists(), 422, 'Un inventaire est déjà en cours dans ce lieu.');

        $i = StockInventaire::create([
            'lieu_id' => $data['lieu_id'], 'statut' => 'en_cours',
            'comptage' => ['codes' => [], 'quantites' => (object) []], 'commence_par' => $request->user()->id,
        ]);

        return $this->success(['id' => $i->id], [], 201);
    }

    /** Écran de comptage : la quantité théorique n'est jamais renvoyée pendant le comptage. */
    public function inventaire(Request $request, StockInventaire $inventaire): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($inventaire->lieu_id));
        $inventaire->load('lieu');
        $comptage = $inventaire->comptage ?? [];
        $codes = $comptage['codes'] ?? [];
        $unitesScannees = $codes ? StockUnite::with('stockProduit')->whereIn('id', array_column($codes, 'unite_id'))->get()->keyBy('id') : collect();

        $accessoires = StockProduit::where('suivi_serie', false)->orderBy('marque')->orderBy('modele')->get()
            ->map(fn ($p) => ['id' => $p->id, 'nom' => $p->nom, 'compte' => (int) (($comptage['quantites'] ?? [])[$p->id] ?? 0)]);

        $resultat = $inventaire->statut !== 'en_cours' ? $inventaire->resultat : null;
        if ($resultat && ! $droits->voitPrixAchat()) {
            $resultat['lignes'] = collect($resultat['lignes'] ?? [])->map(fn ($l) => array_merge($l, ['ecart_valeur' => null]))->all();
            $resultat['total_valeur'] = null;
        }

        return $this->success([
            'id' => $inventaire->id,
            'lieu' => self::lieuCourt($inventaire->lieu),
            'statut' => $inventaire->statut,
            'scannes' => collect($codes)->map(fn ($c) => [
                'code' => $c['code'], 'unite_id' => $c['unite_id'],
                'produit' => $c['unite_id'] ? $unitesScannees[$c['unite_id']]?->stockProduit?->nom : null,
                'inconnu' => ! $c['unite_id'],
            ])->values(),
            'accessoires' => $accessoires,
            'resultat' => $resultat,
            'peut_envoyer' => $inventaire->statut === 'termine' && ($droits->estGestionnaire() || $droits->estDG()),
        ]);
    }

    /** Ajout d'un scan, ou mise à jour des quantités d'accessoires comptées. */
    public function compter(Request $request, StockInventaire $inventaire): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($inventaire->lieu_id));
        abort_unless($inventaire->statut === 'en_cours', 422, 'Le comptage est terminé.');
        $data = $request->validate([
            'code' => ['nullable', 'string', 'max:100'],
            'retirer_code' => ['nullable', 'string', 'max:100'],
            'quantites' => ['nullable', 'array'],
            'quantites.*' => ['integer', 'min:0', 'max:100000'],
        ]);

        return DB::transaction(function () use ($inventaire, $data) {
            $inv = StockInventaire::whereKey($inventaire->id)->lockForUpdate()->first();
            $comptage = $inv->comptage ?? ['codes' => [], 'quantites' => []];
            $comptage['codes'] ??= [];
            $comptage['quantites'] = (array) ($comptage['quantites'] ?? []);
            $message = null;

            if (! empty($data['code'])) {
                $code = StockConst::normaliserCode($data['code']);
                if (collect($comptage['codes'])->contains('code', $code)) {
                    $message = 'Déjà scanné.';
                } else {
                    $u = StockService::trouverUnite($code);
                    $comptage['codes'][] = ['code' => $code, 'unite_id' => $u?->id];
                    $message = $u ? $u->stockProduit->nom : 'Numéro inconnu du système : à vérifier.';
                }
            }
            if (! empty($data['retirer_code'])) {
                $code = StockConst::normaliserCode($data['retirer_code']);
                $comptage['codes'] = array_values(array_filter($comptage['codes'], fn ($c) => $c['code'] !== $code));
            }
            foreach ($data['quantites'] ?? [] as $produitId => $q) {
                $comptage['quantites'][(string) $produitId] = (int) $q;
            }
            $inv->update(['comptage' => $comptage]);

            return $this->success(['message' => $message, 'nombre_scannes' => count($comptage['codes'])]);
        });
    }

    /** « Terminer le comptage » : résultat Théorique / Compté / Écart (unités et FCFA). */
    public function terminerInventaire(Request $request, StockInventaire $inventaire): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($inventaire->lieu_id));
        abort_unless($inventaire->statut === 'en_cours', 422, 'Le comptage est déjà terminé.');

        $comptage = $inventaire->comptage ?? [];
        $scannees = collect($comptage['codes'] ?? [])->pluck('unite_id')->filter()->all();
        $quantites = (array) ($comptage['quantites'] ?? []);
        $theoriques = StockUnite::with('stockProduit')->where('lieu_id', $inventaire->lieu_id)->whereIn('statut', StockConst::U_PHYSIQUES)->get();

        $lignes = [];
        foreach ($theoriques->groupBy('stock_produit_id') as $produitId => $unites) {
            $p = $unites->first()->stockProduit;
            $prixMoyen = (float) $unites->avg('prix_achat');
            if ($p->suivi_serie) {
                $manquantes = $unites->whereNotIn('id', $scannees);
                $compte = $unites->count() - $manquantes->count();
                $lignes[] = [
                    'stock_produit_id' => $p->id, 'produit' => $p->nom, 'theorique' => $unites->count(), 'compte' => $compte,
                    'ecart' => $compte - $unites->count(), 'ecart_valeur' => -round((float) $manquantes->sum('prix_achat'), 2),
                    'unites_manquantes' => $manquantes->pluck('id')->values()->all(),
                    'identifiants_manquants' => $manquantes->map(fn ($u) => $u->identifiant)->values()->all(),
                ];
            } else {
                $compte = (int) ($quantites[(string) $p->id] ?? 0);
                $ecart = $compte - $unites->count();
                $lignes[] = [
                    'stock_produit_id' => $p->id, 'produit' => $p->nom, 'theorique' => $unites->count(), 'compte' => $compte,
                    'ecart' => $ecart, 'ecart_valeur' => round($ecart * $prixMoyen, 2), 'prix_moyen' => $prixMoyen,
                ];
            }
        }
        // Accessoires comptés mais absents en théorie : excédent.
        foreach ($quantites as $produitId => $q) {
            if ((int) $q > 0 && ! $theoriques->contains('stock_produit_id', (int) $produitId)) {
                $p = StockProduit::find($produitId);
                $prix = (float) StockUnite::where('stock_produit_id', $produitId)->avg('prix_achat');
                $lignes[] = ['stock_produit_id' => (int) $produitId, 'produit' => $p?->nom, 'theorique' => 0, 'compte' => (int) $q,
                    'ecart' => (int) $q, 'ecart_valeur' => round((int) $q * $prix, 2), 'prix_moyen' => $prix];
            }
        }
        // Unités scannées appartenant à un autre lieu ou à un autre statut.
        $horsLieu = StockUnite::with('stockProduit', 'lieu')->whereIn('id', $scannees)->whereNotIn('id', $theoriques->pluck('id'))->get()
            ->map(fn ($u) => ['identifiant' => $u->identifiant, 'produit' => $u->stockProduit->nom, 'statut' => $u->statut, 'lieu' => $u->lieu?->nom]);
        $inconnus = collect($comptage['codes'] ?? [])->whereNull('unite_id')->pluck('code')->values();

        usort($lignes, fn ($a, $b) => ($b['ecart'] !== 0) <=> ($a['ecart'] !== 0) ?: abs($b['ecart_valeur']) <=> abs($a['ecart_valeur']));
        $inventaire->update([
            'statut' => 'termine',
            'termine_le' => now(),
            'resultat' => [
                'lignes' => $lignes,
                'total_unites' => array_sum(array_column($lignes, 'ecart')),
                'total_valeur' => round(array_sum(array_column($lignes, 'ecart_valeur')), 2),
                'hors_lieu' => $horsLieu,
                'inconnus' => $inconnus,
            ],
        ]);

        return $this->success(['statut' => 'termine']);
    }

    /** « Envoyer au DG » : chaque écart devient une correction à valider. */
    public function envoyerInventaire(Request $request, StockInventaire $inventaire): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->estGestionnaire() || $droits->estDG());
        abort_unless($inventaire->statut === 'termine', 422, 'Terminez le comptage avant de l’envoyer au DG.');

        DB::transaction(function () use ($inventaire, $request) {
            foreach ($inventaire->resultat['lignes'] ?? [] as $l) {
                if ((int) $l['ecart'] === 0) {
                    continue;
                }
                $moins = $l['ecart'] < 0;
                StockDeclaration::create([
                    'numero' => StockService::numero('DEC', StockDeclaration::class),
                    'type' => $moins ? 'correction_moins' : 'correction_plus',
                    'lieu_id' => $inventaire->lieu_id,
                    'stock_produit_id' => $l['stock_produit_id'],
                    'unites' => $moins && ! empty($l['unites_manquantes']) ? $l['unites_manquantes'] : null,
                    'quantite' => abs((int) $l['ecart']),
                    'prix_achat' => ! $moins ? ($l['prix_moyen'] ?? null) : null,
                    'motif' => 'Écart constaté à l’inventaire du '.$inventaire->created_at->timezone('Africa/Abidjan')->format('d/m/Y').' : théorique '.$l['theorique'].', compté '.$l['compte'].'.',
                    'inventaire_id' => $inventaire->id,
                    'declare_par' => $request->user()->id,
                ]);
            }
            $inventaire->update(['statut' => 'envoye', 'envoye_le' => now()]);
        });

        return $this->success(['statut' => 'envoye']);
    }
}
