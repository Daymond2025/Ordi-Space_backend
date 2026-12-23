<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Stock\StockEntree;
use App\Models\Stock\StockProduit;
use App\Services\Stock\StockConst;
use App\Services\Stock\StockEntreeProduitService;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Entrées fournisseur (§3 du cahier des écrans) : seule la gestionnaire saisit,
 * le DG valide. Une entrée validée ne se modifie plus.
 */
class StockEntreeController extends StockBaseController
{
    public function index(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('entrees'));
        $f = $request->validate([
            'onglet' => ['nullable', Rule::in(['brouillon', 'a_valider', 'validee', 'refusee'])],
            'fournisseur_id' => ['nullable', 'integer'],
            'type_transaction' => ['nullable', Rule::in(StockConst::TYPES_TRANSACTION)],
            'lieu_id' => ['nullable', 'integer'],
            'date_debut' => ['nullable', 'date'],
            'date_fin' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);

        $base = StockEntree::query()
            ->when($f['fournisseur_id'] ?? null, fn ($q, $v) => $q->where('fournisseur_id', $v))
            ->when($f['type_transaction'] ?? null, fn ($q, $v) => $q->where('type_transaction', $v))
            ->when($f['lieu_id'] ?? null, fn ($q, $v) => $q->where('lieu_id', $v))
            ->when($f['date_debut'] ?? null, fn ($q, $v) => $q->whereDate('date_reception', '>=', $v))
            ->when($f['date_fin'] ?? null, fn ($q, $v) => $q->whereDate('date_reception', '<=', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('numero', 'like', "%{$v}%")->orWhere('reference_bon', 'like', "%{$v}%")));

        $compteurs = (clone $base)->selectRaw('statut, COUNT(*) as n')->groupBy('statut')->pluck('n', 'statut');
        $onglet = $f['onglet'] ?? 'a_valider';

        $page = (clone $base)->where('statut', $onglet)
            ->when($onglet === 'brouillon' && ! $droits->estDG(), fn ($q) => $q->where(fn ($w) => $w->where('saisi_par', $request->user()->id)->orWhereNull('saisi_par')))
            ->with('fournisseur:user_id,nom_entreprise', 'lieu', 'saisiPar:id,nom,prenom,email', 'lignes:id,entree_id,quantite,prix_achat')
            ->orderByDesc('id')->paginate(25)
            ->through(fn (StockEntree $e) => [
                'id' => $e->id,
                'numero' => $e->numero,
                'date' => $e->date_reception,
                'fournisseur' => $e->fournisseur?->nom_entreprise,
                'type_transaction' => $e->type_transaction,
                'lieu' => self::lieuCourt($e->lieu),
                'articles' => (int) $e->lignes->sum('quantite'),
                'total_achat' => $droits->voitPrixAchat() ? (float) $e->lignes->sum(fn ($l) => $l->prix_achat * $l->quantite) : null,
                'saisi_par' => self::nomUser($e->saisiPar),
                'statut' => $e->statut,
            ]);

        return $this->success(['compteurs' => $compteurs, 'entrees' => $page]);
    }

    public function show(Request $request, StockEntree $entree): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('entrees'));
        $entree->load('lignes.stockProduit', 'fournisseur:user_id,nom_entreprise', 'lieu', 'saisiPar:id,nom,prenom,email', 'validePar:id,nom,prenom,email');

        return $this->success([
            'id' => $entree->id,
            'numero' => $entree->numero,
            'statut' => $entree->statut,
            'fournisseur_id' => $entree->fournisseur_id,
            'fournisseur' => $entree->fournisseur?->nom_entreprise,
            'type_transaction' => $entree->type_transaction,
            'lieu_id' => $entree->lieu_id,
            'lieu' => self::lieuCourt($entree->lieu),
            'date_reception' => $entree->date_reception?->toDateString(),
            'bon_livraison' => $entree->bon_livraison,
            'reference_bon' => $entree->reference_bon,
            'motif_refus' => $entree->motif_refus,
            'saisi_par' => self::nomUser($entree->saisiPar),
            'valide_par' => self::nomUser($entree->validePar),
            'envoyee_le' => $entree->envoyee_le,
            'validee_le' => $entree->validee_le,
            'created_at' => $entree->created_at,
            'lignes' => $entree->lignes->map(fn ($l) => [
                'id' => $l->id,
                'stock_produit_id' => $l->stock_produit_id,
                'produit' => self::produitCourt($l->stockProduit),
                'numero_serie_fabricant' => $l->numero_serie_fabricant,
                'numero_revendeur' => $l->numero_revendeur,
                'photo_etiquette' => $l->photo_etiquette,
                'quantite' => $l->quantite,
                'prix_achat' => $droits->voitPrixAchat() ? $l->prix_achat : null,
                'prix_vente' => $l->prix_vente,
                'frais_approche' => $droits->voitPrixAchat() ? $l->frais_approche : null,
            ]),
            'peut_valider' => $droits->estDG() && $entree->statut === 'a_valider',
            'peut_modifier' => in_array($entree->statut, ['brouillon', 'refusee'], true)
                && ($droits->estDG() || $entree->saisi_par === $request->user()->id || ($entree->saisi_par === null && $droits->estGestionnaire())),
            // Préparée depuis le produit (dépôt-vente déclaré par le fournisseur ou création admin).
            'produit_catalogue_id' => $entree->produit_catalogue_id,
        ]);
    }

    /** Création (brouillon ou envoi direct pour validation). */
    public function store(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->estGestionnaire() || $droits->estDG(), 'Seule la gestionnaire de stock saisit les entrées.');

        return $this->enregistrer($request, new StockEntree(['saisi_par' => $request->user()->id, 'statut' => 'brouillon']));
    }

    /** Modification d'un brouillon (ou d'une entrée refusée, renvoyée ensuite). */
    public function update(Request $request, StockEntree $entree): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger(in_array($entree->statut, ['brouillon', 'refusee'], true), 'Une entrée envoyée ou validée ne peut plus être modifiée.');
        // Brouillon préparé automatiquement (dépôt-vente fournisseur) : la gestionnaire le reprend.
        $droits->exiger($droits->estDG() || $entree->saisi_par === $request->user()->id || ($entree->saisi_par === null && $droits->estGestionnaire()));
        $entree->saisi_par ??= $request->user()->id;

        return $this->enregistrer($request, $entree);
    }

    private function enregistrer(Request $request, StockEntree $entree): JsonResponse
    {
        $envoyer = $request->boolean('envoyer');
        // Les lignes arrivent en JSON (formulaire multipart avec fichiers).
        if (is_string($request->input('lignes'))) {
            $request->merge(['lignes' => json_decode($request->input('lignes'), true) ?: []]);
        }
        $estSousTraitance = $request->input('type_transaction') === StockConst::SOUS_TRAITANCE;

        $data = $request->validate([
            'fournisseur_id' => ['required', 'integer', 'exists:fournisseurs,user_id'],
            'type_transaction' => ['required', Rule::in(StockConst::TYPES_TRANSACTION)],
            'lieu_id' => [$estSousTraitance ? 'nullable' : 'required', 'nullable', 'integer', Rule::exists('stock_lieux', 'id')->where('statut', 'actif')],
            'date_reception' => ['required', 'date', 'before_or_equal:today'],
            'reference_bon' => ['nullable', 'string', 'max:80'],
            'bon_livraison' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
            'lignes' => ['required', 'array', 'min:1', 'max:500'],
            'lignes.*.stock_produit_id' => ['required', 'integer', 'exists:stock_produits,id'],
            'lignes.*.numero_serie_fabricant' => ['nullable', 'string', 'max:100'],
            'lignes.*.numero_revendeur' => ['nullable', 'string', 'max:100'],
            'lignes.*.photo_etiquette' => ['nullable', 'string', 'max:255'],
            'lignes.*.saisie_manuelle' => ['nullable', 'boolean'],
            'lignes.*.quantite' => ['required', 'integer', 'min:1', 'max:10000'],
            'lignes.*.prix_achat' => ['required', 'numeric', 'gt:0'],
            'lignes.*.prix_vente' => ['required', 'numeric', 'gt:0'],
            'lignes.*.frais_approche' => ['nullable', 'numeric', 'min:0'],
            'photos_etiquette' => ['nullable', 'array'],
            'photos_etiquette.*' => ['nullable', 'image', 'max:10240'],
        ], [
            'fournisseur_id.required' => 'Le fournisseur est obligatoire.',
            'lieu_id.required' => 'Le lieu d’arrivée est obligatoire.',
            'date_reception.before_or_equal' => 'La date de réception ne peut pas être dans le futur.',
            'lignes.required' => 'Ajoutez au moins un article.',
            'lignes.*.prix_achat.gt' => 'Le prix d’achat doit être supérieur à 0.',
            'lignes.*.prix_achat.required' => 'Le prix d’achat est obligatoire.',
            'lignes.*.prix_vente.required' => 'Le prix de vente est obligatoire.',
        ]);

        $bon = $request->hasFile('bon_livraison') ? $this->stockerPrive($request->file('bon_livraison'), 'bons') : $entree->bon_livraison;
        if ($envoyer && ! $bon) {
            throw ValidationException::withMessages(['bon_livraison' => ['Le bon de livraison est obligatoire.']]);
        }

        $produits = StockProduit::whereIn('id', collect($data['lignes'])->pluck('stock_produit_id'))->get()->keyBy('id');
        $photos = $request->file('photos_etiquette', []);

        return DB::transaction(function () use ($entree, $data, $bon, $envoyer, $produits, $photos, $estSousTraitance, $request) {
            $entree->fill([
                'fournisseur_id' => $data['fournisseur_id'],
                'type_transaction' => $data['type_transaction'],
                'lieu_id' => $estSousTraitance ? null : $data['lieu_id'],
                'date_reception' => $data['date_reception'],
                'reference_bon' => $data['reference_bon'] ?? null,
                'bon_livraison' => $bon,
                'statut' => 'brouillon',
                'motif_refus' => $entree->statut === 'refusee' ? $entree->motif_refus : null,
            ])->save();

            $entree->lignes()->delete();
            foreach ($data['lignes'] as $i => $l) {
                $p = $produits[$l['stock_produit_id']];
                $photo = isset($photos[$i]) ? $this->stockerPrive($photos[$i], 'etiquettes') : ($l['photo_etiquette'] ?? null);
                if (! $estSousTraitance && $p->suivi_serie && ! empty($l['saisie_manuelle']) && ! $photo && $envoyer) {
                    throw ValidationException::withMessages(["lignes.{$i}" => ['Article '.($i + 1).' : la photo de l’étiquette est obligatoire en saisie à la main.']]);
                }
                $entree->lignes()->create([
                    'stock_produit_id' => $p->id,
                    'numero_serie_fabricant' => $p->suivi_serie ? (StockConst::normaliserCode($l['numero_serie_fabricant'] ?? '') ?: null) : null,
                    'numero_revendeur' => $p->suivi_serie ? (StockConst::normaliserCode($l['numero_revendeur'] ?? '') ?: null) : null,
                    'photo_etiquette' => $photo,
                    'quantite' => $p->suivi_serie ? 1 : (int) $l['quantite'],
                    'prix_achat' => $l['prix_achat'],
                    'prix_vente' => $l['prix_vente'],
                    'frais_approche' => $l['frais_approche'] ?? 0,
                ]);
            }

            if ($envoyer) {
                $entree->load('lignes.stockProduit');
                StockService::verifierNumeros($entree);
                $entree->update([
                    'statut' => 'a_valider',
                    'numero' => $entree->numero ?? StockService::numero('ENT', StockEntree::class),
                    'envoyee_le' => now(),
                ]);
            }

            return $this->success(['id' => $entree->id, 'numero' => $entree->numero, 'statut' => $entree->statut], [], 201);
        });
    }

    public function valider(Request $request, StockEntree $entree): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->estDG(), 'Seul le DG valide les entrées.');
        $entree->load('lignes');
        // Prix de vente sous le prix d'achat : la validation DG vaut accord explicite.
        if ($entree->lignes->contains(fn ($l) => $l->prix_vente < $l->prix_achat) && ! $request->boolean('accepter_vente_a_perte')) {
            throw ValidationException::withMessages(['prix_vente' => ['Prix de vente inférieur au prix d’achat : confirmez la validation du DG.']]);
        }
        StockService::validerEntree($entree, $request->user());
        // Entrée saisie à la création d'un produit d'Ordi'Space : publiée aussitôt sur ce produit.
        StockEntreeProduitService::publierApresValidation($entree->refresh(), $request->user());

        return $this->success(['statut' => 'validee']);
    }

    public function refuser(Request $request, StockEntree $entree): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->estDG(), 'Seul le DG refuse les entrées.');
        $data = $request->validate(['motif' => ['required', 'string', 'min:5', 'max:1000']], ['motif.required' => 'Le motif du refus est obligatoire.']);
        abort_unless($entree->statut === 'a_valider', 422, 'Cette entrée n’est pas en attente de validation.');
        $entree->update(['statut' => 'refusee', 'motif_refus' => $data['motif'], 'valide_par' => $request->user()->id, 'validee_le' => now()]);

        return $this->success(['statut' => 'refusee']);
    }
}
