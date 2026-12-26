<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Stock\StockColis;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockUnite;
use App\Services\Stock\StockConst;
use App\Services\Stock\StockDroits;
use App\Services\Stock\StockGestionService;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gestionnaire de stock (fiche technique du 24/12/2026) : Accueil (stock général),
 * Notre stock et la fiche produit à quatre onglets. Prix fournisseur, bénéfice,
 * noms et téléphones des clients : réservés au DG et au gestionnaire.
 */
class StockGestionController extends StockBaseController
{
    private function droitsLecture(Request $request): StockDroits
    {
        $d = $this->droits($request);
        $d->exiger(! $d->estResponsableRelais(), 'Le stock général est réservé au DG, au gestionnaire et au coordinateur.');

        return $d;
    }

    /** Retire l'argent des compteurs pour les rôles qui ne voient pas les prix d'achat. */
    private static function filtrer(array $c, StockDroits $d): array
    {
        if (! $d->voitPrixAchat()) {
            foreach (StockGestionService::CLES_ARGENT as $k) {
                $c[$k] = null;
            }
        }

        return $c;
    }

    private static function produitsTous()
    {
        return StockProduit::with('categorie:id,nom_categorie')->orderBy('marque')->orderBy('modele')->get();
    }

    public function accueil(Request $request): JsonResponse
    {
        $d = $this->droitsLecture($request);
        $produits = self::produitsTous();
        $compteurs = StockGestionService::compteurs($produits);
        $general = self::filtrer(StockGestionService::cumul($compteurs), $d);
        $general['modeles'] = $produits->count();

        $ligne = fn (StockProduit $p) => ['id' => $p->id, 'nom' => $p->nom, 'photo_url' => $p->photo_url] + self::filtrer($compteurs[$p->id], $d);

        $rentables = $d->voitPrixAchat()
            ? $produits->filter(fn ($p) => $compteurs[$p->id]['benefice'] > 0)->sortByDesc(fn ($p) => $compteurs[$p->id]['benefice'])->take(5)->map($ligne)->values()
            : collect();
        $reappro = $produits->filter(fn ($p) => $compteurs[$p->id]['statut'] !== 'ok' && $compteurs[$p->id]['chez_fournisseur'] === 0)
            ->sortBy(fn ($p) => $compteurs[$p->id]['disponibles'])->take(6)->map($ligne)->values();

        return $this->success([
            'general' => $general,
            'rentables' => $rentables,
            'a_reapprovisionner' => $reappro,
            'historique' => StockGestionService::historique(null, 40, $d->voitPrixAchat()),
            'droits' => self::droitsEcran($d),
        ]);
    }

    public function produits(Request $request): JsonResponse
    {
        $d = $this->droitsLecture($request);
        $produits = self::produitsTous();
        $compteurs = StockGestionService::compteurs($produits);

        return $this->success([
            'produits' => $produits->map(fn (StockProduit $p) => [
                'id' => $p->id,
                'nom' => $p->nom,
                'photo_url' => $p->photo_url,
                'categorie' => $p->categorie?->nom_categorie,
                'marque' => $p->marque,
                'modele' => $p->modele,
            ] + self::filtrer($compteurs[$p->id], $d))->values(),
            'droits' => self::droitsEcran($d),
        ]);
    }

    public function fiche(Request $request, StockProduit $produit): JsonResponse
    {
        $d = $this->droitsLecture($request);
        $produit->load('categorie:id,nom_categorie', 'produit.images', 'produit.fournisseur:user_id,nom_entreprise');
        $c = StockGestionService::compteurs(collect([$produit]))[$produit->id];
        $cat = $produit->produit;

        $photos = collect([$produit->photo_url])->concat($cat?->images?->pluck('url_image') ?? [])->filter()->unique()->values();

        $relais = StockUnite::query()->join('stock_lieux as l', 'l.id', '=', 'stock_unites.lieu_id')
            ->where('stock_unites.stock_produit_id', $produit->id)->where('l.type', StockConst::LIEU_POINT_RELAIS)
            ->where('stock_unites.statut', StockConst::U_EN_STOCK)
            ->selectRaw('l.id, l.nom, COUNT(*) as n')->groupBy('l.id', 'l.nom')->get()->keyBy('id');
        $vendusRelais = StockColis::query()->join('stock_lieux as l', 'l.id', '=', 'stock_colis.lieu_sortie_id')
            ->where('stock_colis.stock_produit_id', $produit->id)->where('l.type', StockConst::LIEU_POINT_RELAIS)
            ->selectRaw('l.id, l.nom, COUNT(*) as n')->groupBy('l.id', 'l.nom')->get()->keyBy('id');
        $points = $relais->keys()->merge($vendusRelais->keys())->unique()->map(fn ($id) => [
            'id' => $id,
            'nom' => $relais[$id]->nom ?? $vendusRelais[$id]->nom,
            'chez_eux' => (int) ($relais[$id]->n ?? 0),
            'vendus' => (int) ($vendusRelais[$id]->n ?? 0),
        ])->values();

        return $this->success([
            'produit' => [
                'id' => $produit->id,
                'nom' => $produit->nom,
                'photos' => $photos,
                'categorie' => $produit->categorie?->nom_categorie,
                'marque' => $produit->marque,
                'modele' => $produit->modele,
                'processeur' => $produit->processeur,
                'memoire_ram' => $produit->memoire_ram,
                'stockage' => $produit->stockage,
                'ecran' => $produit->ecran,
                'etat' => $produit->etat,
                'garantie_mois' => $produit->garantie_mois,
                'seuil_alerte' => $produit->seuil_alerte,
                'suivi_serie' => $produit->suivi_serie,
                'cree_le' => $produit->created_at,
                'fournisseur' => $cat?->fournisseur?->nom_entreprise,
            ],
            'compteurs' => self::filtrer($c, $d),
            'catalogue' => $cat ? [
                'id' => $cat->id,
                'nom' => $cat->nom_produit,
                'prix_vente' => (float) ($cat->prix_vente ?? $cat->prix),
                'quantite' => (int) $cat->quantite_stock,
                'actif' => ! $cat->trashed() && $cat->statut_produit === STATUT_PRODUIT_VALIDE,
                'garantie_mois' => $cat->duree_garantie_mois,
                'catalogues' => $produit->catalogues ?? [],
            ] : null,
            'points_relais' => $points,
            'unites' => StockGestionService::unites($produit, $d->voitPrixAchat()),
            'historique' => StockGestionService::historique($produit->id, 150, $d->voitPrixAchat()),
            'droits' => self::droitsEcran($d),
        ]);
    }

    private static function droitsEcran(StockDroits $d): array
    {
        return [
            'role' => $d->role,
            'voit_argent' => $d->voitPrixAchat(),
            'voit_clients' => $d->voitPrixAchat(),
            'peut_numeros' => $d->estDG() || $d->estGestionnaire(),
            'peut_distribuer' => $d->estDG() || $d->estGestionnaire(),
            'peut_entree' => $d->estDG() || $d->estGestionnaire(),
            // Défectueux, échange et perte changent la valeur du stock : le DG valide en les faisant.
            'peut_actions' => $d->estDG(),
            'peut_modifier' => $d->estDG(),
        ];
    }

    // ---------------------------------------------------------------- actions

    public function ajouterNumeros(Request $request, StockProduit $produit): JsonResponse
    {
        $d = $this->droits($request);
        $d->exiger($d->estDG() || $d->estGestionnaire(), 'Réservé au DG et au gestionnaire.');
        $data = $request->validate([
            'numeros' => ['required', 'array', 'min:1', 'max:500'],
            'numeros.*' => ['string', 'max:100'],
            'prix_fournisseur' => ['nullable', 'numeric', 'gt:0'],
        ]);
        $n = StockGestionService::ajouterNumeros($produit, $data['numeros'], isset($data['prix_fournisseur']) ? (float) $data['prix_fournisseur'] : null, $request->user());

        return $this->success(['enregistres' => $n]);
    }

    public function modifierNumero(Request $request, StockUnite $unite): JsonResponse
    {
        $d = $this->droits($request);
        $d->exiger($d->estDG() || $d->estGestionnaire(), 'Réservé au DG et au gestionnaire.');
        $data = $request->validate(['numero' => ['required', 'string', 'max:100']]);
        StockGestionService::modifierNumero($unite, $data['numero'], $request->user());

        return $this->success(['id' => $unite->id]);
    }

    private function validerAction(Request $request, bool $avecMotif = true): array
    {
        $d = $this->droits($request);
        $d->exiger($d->estDG(), 'Seul le DG peut déclarer un défaut, un échange ou une perte. Le gestionnaire passe par « Déclarations ».');

        return $request->validate([
            'unites' => ['array'],
            'unites.*' => ['integer'],
            'quantite' => ['nullable', 'integer', 'min:1', 'max:10000'],
            'motif' => [$avecMotif ? 'required' : 'nullable', 'string', 'min:3', 'max:500'],
            'source' => ['nullable', Rule::in(['depot', 'defectueux'])],
        ], ['motif.required' => 'Indiquez la raison.']);
    }

    public function defectueux(Request $request, StockProduit $produit): JsonResponse
    {
        $data = $this->validerAction($request);
        $n = StockGestionService::declarerDefectueux($produit, $data['unites'] ?? [], (int) ($data['quantite'] ?? 1), $data['motif'], $request->user());

        return $this->success(['unites' => $n]);
    }

    public function remettre(Request $request, StockProduit $produit): JsonResponse
    {
        $data = $this->validerAction($request, false);
        $n = StockGestionService::remettreEnStock($produit, $data['unites'] ?? [], (int) ($data['quantite'] ?? 1), $request->user());

        return $this->success(['unites' => $n]);
    }

    public function perte(Request $request, StockProduit $produit): JsonResponse
    {
        $data = $this->validerAction($request);
        $n = StockGestionService::declarerPerte($produit, $data['source'] ?? 'depot', $data['unites'] ?? [], (int) ($data['quantite'] ?? 1), $data['motif'], $request->user());

        return $this->success(['unites' => $n]);
    }

    /** Échange : unité rendue (vendue) et unité donnée (en stock), par numéro scanné ou par identifiant. */
    public function echange(Request $request): JsonResponse
    {
        $d = $this->droits($request);
        $d->exiger($d->estDG(), 'Seul le DG peut enregistrer un échange.');
        $data = $request->validate([
            'rendue' => ['required', 'string', 'max:100'],
            'donnee' => ['required', 'string', 'max:100'],
            'motif' => ['required', 'string', 'min:3', 'max:500'],
        ], ['motif.required' => 'Indiquez le problème constaté.']);

        $trouver = function (string $valeur, string $champ, string $statut): StockUnite {
            $u = ctype_digit($valeur) ? StockUnite::find((int) $valeur) : null;
            $u ??= StockService::trouverUnite($valeur);
            if (! $u) {
                throw ValidationException::withMessages([$champ => ["Aucune unité ne correspond à « {$valeur} »."]]);
            }

            return $u;
        };
        StockGestionService::echanger(
            $trouver($data['rendue'], 'rendue', StockConst::U_VENDU),
            $trouver($data['donnee'], 'donnee', StockConst::U_EN_STOCK),
            $data['motif'],
            $request->user(),
        );

        return $this->success(['ok' => true]);
    }
}
