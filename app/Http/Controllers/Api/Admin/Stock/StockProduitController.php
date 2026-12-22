<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Categorie;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockTransfertUnite;
use App\Models\Stock\StockUnite;
use App\Services\Stock\StockCommandeService;
use App\Services\Stock\StockConst;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Produits (modèles de catalogue), fiche produit, fiche unité et « Distribuer ». */
class StockProduitController extends StockBaseController
{
    public function index(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'categorie_id' => ['nullable', 'integer'],
            'marque' => ['nullable', 'string', 'max:60'],
            'etat' => ['nullable', 'string', 'max:20'],
            'lieu_id' => ['nullable', 'integer'],
            'fournisseur_id' => ['nullable', 'integer'],
            'type_transaction' => ['nullable', Rule::in(StockConst::TYPES_TRANSACTION)],
            'disponibilite' => ['nullable', Rule::in(['tous', 'disponibles', 'rupture'])],
        ]);
        $lieux = $droits->lieuxLimites() ?? (! empty($f['lieu_id']) ? [(int) $f['lieu_id']] : null);
        $terme = trim($f['q'] ?? '');

        $produits = StockProduit::with('categorie:id,nom_categorie', 'produit:id,fournisseur_id,prix,prix_vente,quantite_stock', 'produit.fournisseur:user_id,nom_entreprise')
            ->when($terme !== '', fn ($q) => $q->where(function ($q) use ($terme) {
                $q->where(function ($q) use ($terme) {
                    foreach (preg_split('/\s+/', $terme) as $mot) {
                        $q->where(fn ($w) => $w->where('marque', 'like', "%{$mot}%")->orWhere('modele', 'like', "%{$mot}%")
                            ->orWhere('processeur', 'like', "%{$mot}%"));
                    }
                })->orWhereHas('unites', fn ($u) => $u->where('numero_serie_fabricant', 'like', "%{$terme}%")->orWhere('numero_revendeur', 'like', "%{$terme}%"));
            }))
            ->when($f['categorie_id'] ?? null, fn ($q, $v) => $q->where('categorie_id', $v))
            ->when($f['marque'] ?? null, fn ($q, $v) => $q->where('marque', $v))
            ->when($f['etat'] ?? null, fn ($q, $v) => $q->where('etat', $v))
            ->when($f['fournisseur_id'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w
                ->whereIn('id', \App\Models\Stock\StockLigneEntree::whereHas('entree', fn ($e) => $e->where('fournisseur_id', $v)->where('statut', 'validee'))->select('stock_produit_id'))
                ->orWhereIn('produit_id', \App\Models\Produit::withTrashed()->where('fournisseur_id', $v)->select('id'))))
            ->when($f['type_transaction'] ?? null, fn ($q, $v) => $v === StockConst::SOUS_TRAITANCE
                ? $q->whereIn('id', \App\Models\Stock\StockLigneEntree::whereHas('entree', fn ($e) => $e->where('type_transaction', $v)->where('statut', 'validee'))->select('stock_produit_id'))
                : $q->whereHas('unites', fn ($u) => $u->where('type_transaction', $v)))
            ->when($lieux !== null, fn ($q) => $q->whereHas('unites', fn ($u) => $u->whereIn('lieu_id', $lieux)->whereIn('statut', StockConst::U_PHYSIQUES)))
            ->orderBy('marque')->orderBy('modele')->get();

        $quantites = StockService::quantitesParProduitEtLieu($produits->pluck('id')->all(), $lieux);
        $derniers = StockUnite::query()->selectRaw('stock_produit_id, MAX(id) as id')->whereIn('stock_produit_id', $produits->pluck('id'))
            ->groupBy('stock_produit_id')->pluck('id', 'stock_produit_id');
        $refs = StockUnite::with('fournisseur:user_id,nom_entreprise')->whereIn('id', $derniers->values())->get()->keyBy('stock_produit_id');

        $lignes = $produits->map(function (StockProduit $p) use ($quantites, $refs, $droits) {
            $parLieu = collect($quantites[$p->id] ?? []);
            $ref = $refs[$p->id] ?? null;
            $offre = $ref ? null : StockCommandeService::offreSousTraitance($p->id);
            $cat = ($ref || $offre) ? null : self::referenceCatalogue($p);
            $prixAchat = $ref?->prix_achat ?? $offre?->prix_achat ?? $cat['prix_achat'] ?? null;
            $prixVente = $ref?->prix_vente ?? $offre?->prix_vente ?? $cat['prix_vente'] ?? null;
            $disponible = (int) $parLieu->sum('disponible');

            return [
                'id' => $p->id,
                'nom' => $p->nom,
                'photo_url' => $p->photo_url,
                'categorie' => $p->categorie?->nom_categorie,
                'etat' => $p->etat,
                'type_transaction' => $ref?->type_transaction ?? ($offre ? StockConst::SOUS_TRAITANCE : ($cat['type_transaction'] ?? null)),
                'fournisseur' => $ref?->fournisseur?->nom_entreprise ?? $offre?->entree?->fournisseur?->nom_entreprise ?? $cat['fournisseur'] ?? null,
                'source_reference' => $cat ? 'catalogue' : ($ref || $offre ? 'stock' : null),
                'disponible' => $disponible,
                'catalogue_non_identifie' => self::catalogueNonIdentifie($p, (int) $parLieu->sum('publie')),
                'reserve' => (int) $parLieu->sum('reserve'),
                'non_publie' => $disponible - (int) $parLieu->sum('publie'),
                'seuil_alerte' => $p->seuil_alerte,
                'prix_achat' => $droits->voitPrixAchat() ? $prixAchat : null,
                'prix_vente' => $prixVente,
                'marge_entree' => $droits->voitPrixAchat() && $prixAchat !== null && $prixVente !== null ? $prixVente - $prixAchat : null,
                'suivi_serie' => $p->suivi_serie,
                'produit_id' => $p->produit_id,
            ];
        });

        $dispo = $f['disponibilite'] ?? 'tous';
        if ($dispo !== 'tous') {
            $lignes = $lignes->filter(fn ($l) => $dispo === 'rupture' ? $l['disponible'] === 0 : $l['disponible'] > 0)->values();
        }

        return $this->success($lignes->values());
    }

    public function store(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger(! $droits->estResponsableRelais());
        $data = $this->valider($request, true);
        $data['cree_par'] = $request->user()->id;
        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo')->store('stock/produits', 'public');
        }

        return $this->success(StockProduit::create($data), [], 201);
    }

    /** « Modifier » : DG seulement (le prix d'achat, porté par les entrées, n'est jamais modifiable ici). */
    public function update(Request $request, StockProduit $produit): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'Seul le DG peut modifier une fiche produit.');
        $data = $this->valider($request, false);
        if ($request->hasFile('photo')) {
            $data['photo'] = $request->file('photo')->store('stock/produits', 'public');
        }
        $produit->update($data);

        return $this->success($produit->fresh());
    }

    private function valider(Request $request, bool $creation): array
    {
        $data = $request->validate([
            'categorie_id' => ['required', 'integer', 'exists:categories,id'],
            'marque' => ['required', 'string', 'max:60'],
            'modele' => ['required', 'string', 'max:150'],
            'processeur' => ['nullable', 'string', 'max:120'],
            'memoire_ram' => ['nullable', 'string', 'max:40'],
            'stockage' => ['nullable', 'string', 'max:60'],
            'ecran' => ['nullable', 'string', 'max:40'],
            'etat' => ['required', Rule::in(['neuf', 'reconditionne', 'occasion'])],
            'suivi_serie' => ['required', 'boolean'],
            'garantie_mois' => ['required', 'integer', Rule::in([0, 3, 6, 12])],
            'seuil_alerte' => ['required', 'integer', 'min:0', 'max:100000'],
            'photo' => [$creation ? 'required' : 'nullable', 'image', 'mimes:jpg,jpeg,png', 'max:5120'],
            'produit_id' => ['nullable', 'integer', 'exists:produits,id'],
        ], [
            'photo.required' => 'La photo du produit est obligatoire.',
            'photo.max' => 'La photo ne doit pas dépasser 5 Mo.',
        ]);

        $categorie = Categorie::find($data['categorie_id']);
        $estOrdinateur = StockConst::categorieImposeSerie($categorie?->nom_categorie) && ! preg_match('/imprimante/i', (string) $categorie?->nom_categorie);
        if ($estOrdinateur) {
            $data['suivi_serie'] = true; // imposé pour ordinateurs et tablettes
            foreach (['processeur' => 'Le processeur', 'memoire_ram' => 'La mémoire vive', 'stockage' => 'Le stockage'] as $champ => $libelle) {
                if (blank($data[$champ] ?? null)) {
                    throw \Illuminate\Validation\ValidationException::withMessages([$champ => ["{$libelle} est obligatoire pour un ordinateur."]]);
                }
            }
        }
        unset($data['photo']);

        return $data;
    }

    public function show(Request $request, StockProduit $produit): JsonResponse
    {
        $droits = $this->droits($request);
        $limites = $droits->lieuxLimites();
        $produit->load('categorie:id,nom_categorie', 'produit:id,nom_produit,quantite_stock,fournisseur_id,prix,prix_vente', 'produit.fournisseur:user_id,nom_entreprise');

        $quantites = StockService::quantitesParProduitEtLieu([$produit->id], $limites)[$produit->id] ?? [];
        $lieux = StockService::lieuxActifs()->when($limites !== null, fn ($c) => $c->whereIn('id', $limites));
        $parLieu = $lieux->map(fn ($l) => self::lieuCourt($l) + ($quantites[$l->id] ?? ['physique' => 0, 'reserve' => 0, 'disponible' => 0, 'publie' => 0, 'valeur' => 0]))
            ->map(function ($l) use ($droits) {
                $l['publie_oui'] = $l['publie'] > 0;
                if (! $droits->voitPrixAchat()) {
                    unset($l['valeur']);
                }

                return $l;
            })->values();

        $unites = StockUnite::with('lieu')->where('stock_produit_id', $produit->id)
            ->when($limites !== null, fn ($q) => $q->whereIn('lieu_id', $limites))
            ->orderByRaw("CASE WHEN statut IN ('en_stock','reserve') THEN 0 ELSE 1 END")->orderByDesc('id')->limit(500)->get();

        $mouvements = StockMouvement::with(self::RELATIONS_MOUVEMENT)->where('stock_produit_id', $produit->id)
            ->when($limites !== null, fn ($q) => $q->where(fn ($w) => $w->whereIn('lieu_depart_id', $limites)->orWhereIn('lieu_arrivee_id', $limites)))
            ->orderByDesc('id')->limit(200)->get();

        $ref = StockUnite::with('fournisseur:user_id,nom_entreprise')->where('stock_produit_id', $produit->id)->orderByDesc('id')->first();
        $offre = StockCommandeService::offreSousTraitance($produit->id);
        $cat = ($ref || $offre) ? null : self::referenceCatalogue($produit);

        return $this->success([
            'produit' => $produit->toArray() + ['nom' => $produit->nom, 'photo_url' => $produit->photo_url, 'categorie_nom' => $produit->categorie?->nom_categorie],
            'reference' => [
                'type_transaction' => $ref?->type_transaction ?? ($offre ? StockConst::SOUS_TRAITANCE : ($cat['type_transaction'] ?? null)),
                'fournisseur' => $ref?->fournisseur?->nom_entreprise ?? $offre?->entree?->fournisseur?->nom_entreprise ?? $cat['fournisseur'] ?? null,
                'prix_achat' => $droits->voitPrixAchat() ? ($ref?->prix_achat ?? $offre?->prix_achat ?? $cat['prix_achat'] ?? null) : null,
                'prix_vente' => $ref?->prix_vente ?? $offre?->prix_vente ?? $cat['prix_vente'] ?? null,
                'source' => $cat ? 'catalogue' : ($ref || $offre ? 'stock' : null),
            ],
            'catalogue_non_identifie' => self::catalogueNonIdentifie($produit, (int) collect($quantites)->sum('publie')),
            'catalogue_vente' => $produit->produit ? ['id' => $produit->produit->id, 'nom' => $produit->produit->nom_produit, 'quantite_stock' => (int) $produit->produit->quantite_stock] : null,
            'par_lieu' => $parLieu,
            'unites' => $unites->map(fn ($u) => self::uniteCourte($u, $droits)),
            'mouvements' => $mouvements->map(fn ($m) => self::mouvementLigne($m, $droits)),
            'peut_distribuer' => $droits->estDG() || $droits->estGestionnaire(),
            'peut_modifier' => $droits->estDG(),
        ]);
    }

    /**
     * « Distribuer » : publier sur les catalogues choisis et/ou transférer des
     * unités vers un point relais (scan de chaque unité cochée).
     */
    public function distribuer(Request $request, StockProduit $produit): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->estDG() || $droits->estGestionnaire(), 'La distribution est réservée au gestionnaire et au DG.');

        $data = $request->validate([
            'publier' => ['boolean'],
            'catalogues' => ['array', 'required_if:publier,true'],
            'catalogues.*' => [Rule::in(['commerciaux', 'livreurs', 'client', 'site'])],
            'transferer' => ['boolean'],
            'lieu_depart_id' => ['nullable', 'required_if:transferer,true', 'integer', 'exists:stock_lieux,id'],
            'lieu_arrivee_id' => ['nullable', 'required_if:transferer,true', 'integer', 'exists:stock_lieux,id'],
            'unites' => ['array'],
            'unites.*' => ['integer'],
            'quantite' => ['nullable', 'integer', 'min:0'],
            'codes' => ['array'],
            'codes.*' => ['string', 'max:100'],
            'transporte_par' => ['nullable', 'required_if:transferer,true', 'string', 'max:120'],
        ], ['catalogues.required_if' => 'Choisissez au moins un catalogue.', 'transporte_par.required_if' => 'Indiquez qui transporte les articles.']);

        if (empty($data['publier']) && empty($data['transferer'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['action' => ['Choisissez Publier, Transférer, ou les deux.']]);
        }

        return DB::transaction(function () use ($data, $produit, $request) {
            $resultat = ['publiees' => 0, 'transfert' => null];
            if (! empty($data['transferer'])) {
                $t = StockService::creerTransfert([
                    'lieu_depart_id' => $data['lieu_depart_id'],
                    'lieu_arrivee_id' => $data['lieu_arrivee_id'],
                    'motif' => 'reapprovisionnement',
                    'transporte_par' => $data['transporte_par'],
                ], $data['unites'] ?? [], $produit->suivi_serie ? [] : [$produit->id => (int) ($data['quantite'] ?? 0)], $data['codes'] ?? [], $request->user());
                $resultat['transfert'] = ['id' => $t->id, 'numero' => $t->numero];
            }
            if (! empty($data['publier'])) {
                $resultat['publiees'] = StockService::publier($produit, $data['catalogues'], $request->user());
            }

            return $this->success($resultat);
        });
    }

    /** Fiche unité : identifiants, statut, frise de vie, vente et garantie. */
    public function unite(Request $request, StockUnite $unite): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->lieuxLimites() === null || $droits->peutAgirSurLieu($unite->lieu_id) || $unite->lieu_id === null);
        $unite->load('stockProduit', 'lieu', 'fournisseur:user_id,nom_entreprise', 'entree:id,numero');

        $frise = StockMouvement::with(self::RELATIONS_MOUVEMENT)->where('stock_unite_id', $unite->id)->orderBy('id')->get();
        $colis = StockColis::where('stock_unite_id', $unite->id)->latest('id')->first();
        $vente = null;
        if ($unite->statut === StockConst::U_VENDU && $unite->commande_id) {
            $cmd = \App\Models\Commande::with('client.user:id,nom,prenom')->find($unite->commande_id);
            $vente = [
                'commande_id' => $unite->commande_id,
                'client' => self::nomUser($cmd?->client?->user),
                'date_livraison' => $unite->date_vente,
                'fin_garantie' => $unite->fin_garantie,
                'colis_id' => $droits->voitMarges() ? $colis?->id : null,
            ];
        }
        $transfertEnCours = StockTransfertUnite::with('transfert:id,numero,statut')->where('stock_unite_id', $unite->id)
            ->whereHas('transfert', fn ($t) => $t->where('statut', 'en_transit'))->first();

        return $this->success(self::uniteCourte($unite, $droits) + [
            'photo_etiquette' => $unite->photo_etiquette,
            'fournisseur' => $unite->fournisseur?->nom_entreprise,
            'entree' => $unite->entree ? ['id' => $unite->entree->id, 'numero' => $unite->entree->numero] : null,
            'fin_garantie' => $unite->fin_garantie,
            'frise' => $frise->map(fn ($m) => self::mouvementLigne($m, $droits)),
            'vente' => $vente,
            'transfert_en_cours' => $transfertEnCours?->transfert ? ['id' => $transfertEnCours->transfert->id, 'numero' => $transfertEnCours->transfert->numero] : null,
        ]);
    }

    /**
     * Produit repris du catalogue sans entrée de stock : fournisseur et prix connus
     * par le catalogue (prix fournisseur = `prix` seulement quand un prix de vente
     * Ordi'Space distinct est fixé ; sinon inconnu).
     */
    private static function referenceCatalogue(StockProduit $p): ?array
    {
        $c = $p->produit;
        if (! $c) {
            return null;
        }

        return [
            'type_transaction' => $c->fournisseur_id ? StockConst::DEPOT_VENTE : StockConst::ACHAT_VENTE,
            'fournisseur' => $c->fournisseur?->nom_entreprise,
            'prix_vente' => (float) ($c->prix_vente ?? $c->prix),
            'prix_achat' => $c->prix_vente !== null ? (float) $c->prix : null,
        ];
    }

    /** Quantité vendable au catalogue qui ne correspond à aucune unité identifiée (publiée) du stock. */
    private static function catalogueNonIdentifie(StockProduit $p, int $unitesPubliees): int
    {
        return $p->produit ? max(0, (int) $p->produit->quantite_stock - $unitesPubliees) : 0;
    }

    /** Recherche d'une unité par code scanné (n° fabricant ou revendeur). */
    public function rechercherCode(Request $request): JsonResponse
    {
        $code = (string) $request->validate(['code' => ['required', 'string', 'max:100']])['code'];
        $unite = StockService::trouverUnite($code);
        abort_unless($unite, 404, 'Aucune unité ne porte ce numéro.');
        $unite->load('stockProduit', 'lieu');

        return $this->success(self::uniteCourte($unite, $this->droits($request)));
    }

    /** Unités disponibles d'un lieu (pour transferts, déclarations, distribution). */
    public function unitesDisponibles(Request $request): JsonResponse
    {
        $f = $request->validate([
            'lieu_id' => ['required', 'integer'],
            'stock_produit_id' => ['nullable', 'integer'],
            'statuts' => ['nullable', 'string'],
        ]);
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu((int) $f['lieu_id']));
        $statuts = ! empty($f['statuts']) ? explode(',', $f['statuts']) : [StockConst::U_EN_STOCK];

        $unites = StockUnite::with('stockProduit', 'lieu')->where('lieu_id', $f['lieu_id'])->whereIn('statut', $statuts)
            ->when($f['stock_produit_id'] ?? null, fn ($q, $v) => $q->where('stock_produit_id', $v))
            ->orderBy('stock_produit_id')->orderBy('id')->limit(1000)->get();

        return $this->success($unites->map(fn ($u) => self::uniteCourte($u, $droits)));
    }
}
