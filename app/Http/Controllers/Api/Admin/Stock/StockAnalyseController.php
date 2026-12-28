<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Commande;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockDeclaration;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockInventaire;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockSortie;
use App\Models\Stock\StockTransfert;
use App\Models\Stock\StockUnite;
use App\Services\Stock\StockCommandeService;
use App\Services\Stock\StockConst;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;

/**
 * Tableau de bord, marge par colis, statistiques et journal du stock.
 * Une donnée absente est renvoyée à null (affichée « Non disponible »), jamais 0.
 */
class StockAnalyseController extends StockBaseController
{
    private const TYPES_PERTE = ['casse', 'perte', 'vol', 'correction_moins'];

    private function periode(Request $request): array
    {
        $f = $request->validate(['date_debut' => ['nullable', 'date'], 'date_fin' => ['nullable', 'date']]);
        $debut = isset($f['date_debut']) ? Carbon::parse($f['date_debut'])->startOfDay() : now()->startOfMonth();
        $fin = isset($f['date_fin']) ? Carbon::parse($f['date_fin'])->endOfDay() : now()->endOfDay();
        if ($fin->lt($debut)) {
            [$debut, $fin] = [$fin->copy()->startOfDay(), $debut->copy()->endOfDay()];
        }

        return [$debut, $fin];
    }

    private static function pct(?float $part, ?float $total): ?float
    {
        return $total && $part !== null ? round($part / $total * 100, 1) : null;
    }

    /** Valeur et unités du stock (statuts encore sous la garde d'Ordi'Space). */
    private function valeurStock(string $type, ?array $lieux, ?int $fournisseurId = null): array
    {
        $q = StockUnite::where('type_transaction', $type)->whereIn('statut', StockConst::U_EN_GARDE)
            ->when($lieux !== null, fn ($r) => $r->whereIn('lieu_id', $lieux))
            ->when($fournisseurId, fn ($r) => $r->where('fournisseur_id', $fournisseurId));

        return ['valeur' => (float) (clone $q)->sum('prix_achat'), 'unites' => (clone $q)->count()];
    }

    // ---------------------------------------------------------- tableau de bord

    public function tableauDeBord(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('tableau_de_bord'));
        [$debut, $fin] = $this->periode($request);
        $lieuId = $request->integer('lieu_id') ?: null;
        $lieux = $lieuId ? [$lieuId] : null;

        $colis = StockColis::whereBetween('date_livraison', [$debut, $fin])->when($lieux, fn ($q) => $q->whereIn('lieu_sortie_id', $lieux));
        $duree = $debut->diffInSeconds($fin);
        $precedent = StockColis::whereBetween('date_livraison', [$debut->copy()->subSeconds($duree + 1), $debut->copy()->subSecond()])
            ->when($lieux, fn ($q) => $q->whereIn('lieu_sortie_id', $lieux));
        $ca = (float) (clone $colis)->sum('prix_vente');
        // Marge : seulement sur les colis dont le prix d'achat est connu.
        $margeConnue = (clone $colis)->whereNotNull('marge_reelle');
        $marge = (float) (clone $margeConnue)->sum('marge_reelle');
        $caConnu = (float) (clone $margeConnue)->sum('prix_vente');
        $avecMarge = (clone $margeConnue)->count();
        $margePrec = (clone $precedent)->whereNotNull('marge_reelle')->count() ? (float) (clone $precedent)->sum('marge_reelle') : null;

        $pertes = StockDeclaration::where('statut', 'validee')->whereIn('type', self::TYPES_PERTE)
            ->whereBetween('validee_le', [$debut, $fin])->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux));

        $ruptures = $this->ruptures($lieux);

        // Stock par lieu
        $parLieu = StockService::lieuxActifs()->map(function (StockLieu $l) use ($droits) {
            $q = StockUnite::where('lieu_id', $l->id)->whereIn('statut', StockConst::U_PHYSIQUES);
            $unites = (clone $q)->count();
            $reservees = (clone $q)->where('statut', StockConst::U_RESERVE)->count();

            return self::lieuCourt($l) + [
                'unites' => $unites, 'reservees' => $reservees, 'disponibles' => $unites - $reservees,
                'valeur' => $droits->voitPrixAchat() ? (float) (clone $q)->sum('prix_achat') : null,
            ];
        })->values();

        // À traiter
        $delaiTransfert = StockConst::reglage('stock_delai_reception_h');
        $aTraiter = array_values(array_filter([
            $droits->estDG() ? ['cle' => 'entrees', 'libelle' => 'Entrées à valider', 'nombre' => StockEntree::where('statut', 'a_valider')->count(), 'lien' => '/stock/entrees?onglet=a_valider'] : null,
            ['cle' => 'transferts', 'libelle' => 'Transferts non réceptionnés depuis plus de '.(int) $delaiTransfert.' h',
                'nombre' => StockTransfert::where('statut', 'en_transit')->where('created_at', '<=', now()->subHours((int) $delaiTransfert))->count(), 'lien' => '/stock/transferts?onglet=en_transit'],
            ['cle' => 'preparation', 'libelle' => 'Commandes reçues non préparées depuis plus de 1 h',
                'nombre' => StockSortie::where('statut', 'a_preparer')->where('reservee_le', '<=', now()->subHour())->count(), 'lien' => '/stock/sorties?onglet=a_preparer'],
            ['cle' => 'declarations', 'libelle' => 'Déclarations de casse ou perte à valider',
                'nombre' => StockDeclaration::where('statut', 'a_valider')->count(), 'lien' => '/stock/declarations?onglet=a_valider'],
            ['cle' => 'inventaire', 'libelle' => 'Lieux sans inventaire ce mois-ci',
                'nombre' => StockLieu::where('statut', 'actif')->whereDoesntHave('inventaires', fn ($q) => $q->where('created_at', '>=', now()->startOfMonth()))->count(),
                'lien' => '/stock/declarations?vue=inventaire'],
        ]));

        $derniers = StockMouvement::with(self::RELATIONS_MOUVEMENT)
            ->when($lieux, fn ($q) => $q->where(fn ($w) => $w->whereIn('lieu_depart_id', $lieux)->orWhereIn('lieu_arrivee_id', $lieux)))
            ->orderByDesc('id')->limit(10)->get();

        $enrichi = $this->blocsTableauDeBord($droits, $debut, $fin, $lieux, $colis, $precedent);

        return $this->success([
            'cartes' => [
                'stock_propre' => $droits->voitPrixAchat() ? $this->valeurStock(StockConst::ACHAT_VENTE, $lieux) : ['valeur' => null, 'unites' => $this->valeurStock(StockConst::ACHAT_VENTE, $lieux)['unites']],
                'stock_depot' => $droits->voitPrixAchat() ? $this->valeurStock(StockConst::DEPOT_VENTE, $lieux) : ['valeur' => null, 'unites' => $this->valeurStock(StockConst::DEPOT_VENTE, $lieux)['unites']],
                'ventes' => ['colis' => (clone $colis)->count(), 'chiffre_affaires' => $ca],
                'marge' => $droits->voitMarges() ? [
                    'valeur' => $avecMarge ? $marge : null,
                    'pct' => $avecMarge ? self::pct($marge, $caConnu) : null,
                    'variation_pct' => $margePrec ? round(($marge - $margePrec) / abs($margePrec) * 100, 1) : null,
                ] : null,
                'ruptures' => ['nombre' => $ruptures->count()],
                'pertes' => ['valeur' => $droits->voitPrixAchat() ? (float) (clone $pertes)->sum('valeur') : null, 'declarations' => (clone $pertes)->count()],
            ],
            'par_lieu' => $parLieu,
            'a_traiter' => $aTraiter,
            'derniers_mouvements' => $derniers->map(fn ($m) => self::mouvementLigne($m, $droits)),
        ] + $enrichi);
    }

    /**
     * Blocs complémentaires du tableau de bord : tendance des ventes, flux de la
     * période, préparation en cours, alertes de stock, meilleurs produits,
     * répartition par catégorie, stock dormant, valeur de vente et dettes.
     */
    private function blocsTableauDeBord(\App\Services\Stock\StockDroits $droits, Carbon $debut, Carbon $fin, ?array $lieux, $colis, $precedent): array
    {
        $prix = $droits->voitPrixAchat();
        $listeColis = (clone $colis)->with('stockProduit')->get(['id', 'stock_produit_id', 'prix_vente', 'marge_reelle', 'date_livraison']);

        // Tendance : par jour, ou par semaine au-delà de 62 jours (comme les statistiques).
        $parSemaine = $debut->diffInDays($fin) > 62;
        $groupes = $listeColis->groupBy(fn ($c) => $parSemaine ? $c->date_livraison->copy()->startOfWeek()->toDateString() : $c->date_livraison->toDateString());
        $points = [];
        $curseur = $parSemaine ? $debut->copy()->startOfWeek() : $debut->copy()->startOfDay();
        for ($i = 0; $curseur->lte($fin) && $i < 400; $i++) {
            $cle = $curseur->toDateString();
            $g = $groupes->get($cle, collect());
            $points[] = ['date' => $cle, 'colis' => $g->count(), 'chiffre_affaires' => (float) $g->sum('prix_vente')];
            $parSemaine ? $curseur->addWeek() : $curseur->addDay();
        }
        $caPrecedent = (float) (clone $precedent)->sum('prix_vente');
        $ca = (float) $listeColis->sum('prix_vente');

        // Flux de la période (quantités par type de mouvement).
        $mouvements = StockMouvement::whereBetween('created_at', [$debut, $fin])
            ->when($lieux, fn ($q) => $q->where(fn ($w) => $w->whereIn('lieu_depart_id', $lieux)->orWhereIn('lieu_arrivee_id', $lieux)))
            ->selectRaw('type, SUM(quantite) as total')->groupBy('type')->pluck('total', 'type');
        $somme = fn (array $types) => (int) collect($types)->sum(fn ($t) => (int) ($mouvements[$t] ?? 0));

        // Disponibilités par produit → ruptures et stock faible.
        $dispos = StockUnite::where('statut', StockConst::U_EN_STOCK)->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))
            ->selectRaw('stock_produit_id, COUNT(*) as n')->groupBy('stock_produit_id')->pluck('n', 'stock_produit_id');
        $produitCarte = fn (StockProduit $p) => ['id' => $p->id, 'nom' => $p->nom, 'photo_url' => $p->photo_url, 'disponible' => (int) ($dispos[$p->id] ?? 0), 'seuil_alerte' => (int) $p->seuil_alerte];
        $faibles = StockProduit::where('seuil_alerte', '>', 0)->whereIn('id', $dispos->keys())->get()
            ->filter(fn ($p) => ($dispos[$p->id] ?? 0) > 0 && ($dispos[$p->id] ?? 0) <= $p->seuil_alerte)
            ->sortBy(fn ($p) => $dispos[$p->id] ?? 0)->values();
        $ruptures = $this->ruptures($lieux);

        // Meilleurs produits de la période (chiffre d'affaires).
        $top = $listeColis->groupBy('stock_produit_id')->map(function ($g) use ($droits) {
            $p = $g->first()->stockProduit;
            $connus = $g->whereNotNull('marge_reelle');

            return [
                'id' => $p?->id, 'nom' => $p?->nom, 'photo_url' => $p?->photo_url, 'unites' => $g->count(),
                'chiffre_affaires' => (float) $g->sum('prix_vente'),
                'marge' => $droits->voitMarges() && $connus->isNotEmpty() ? (float) $connus->sum('marge_reelle') : null,
            ];
        })->sortByDesc('chiffre_affaires')->take(5)->values();

        // Stock sous la garde d'Ordi'Space : valeur de vente, répartition par catégorie.
        $enGarde = StockUnite::with('stockProduit.categorie')->whereIn('statut', StockConst::U_EN_GARDE)
            ->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))
            ->get(['id', 'stock_produit_id', 'prix_achat', 'prix_vente', 'statut', 'date_entree']);
        $valeurVente = (float) $enGarde->sum('prix_vente');
        $valeurAchat = (float) $enGarde->whereNotNull('prix_achat')->sum('prix_achat');
        $avecAchat = $enGarde->whereNotNull('prix_achat');
        $categories = $enGarde->groupBy(fn ($u) => $u->stockProduit?->categorie?->nom_categorie ?? 'Sans catégorie')
            ->map(fn ($g, $nom) => ['categorie' => $nom, 'unites' => $g->count(), 'valeur' => $prix ? (float) $g->sum('prix_achat') : null])
            ->sortByDesc('unites')->take(6)->values();

        // Dormants : en stock depuis plus de N jours, sans vente récente du modèle.
        $jours = (int) StockConst::reglage('stock_duree_dormant_j');
        $vendusRecemment = StockColis::where('date_livraison', '>=', now()->subDays($jours))->distinct()->pluck('stock_produit_id')->flip();
        $dormants = $enGarde->filter(fn ($u) => in_array($u->statut, StockConst::U_PHYSIQUES, true)
            && $u->date_entree && $u->date_entree->lte(now()->subDays($jours)) && ! $vendusRecemment->has($u->stock_produit_id));

        return [
            'tendance' => [
                'granularite' => $parSemaine ? 'semaine' : 'jour',
                'points' => $points,
                'variation_ca_pct' => $caPrecedent > 0 ? round(($ca - $caPrecedent) / $caPrecedent * 100, 1) : null,
                'panier_moyen' => $listeColis->count() ? round($ca / $listeColis->count()) : null,
            ],
            'flux' => [
                'entrees' => $somme([StockConst::M_ENTREE]),
                'transferts' => $somme([StockConst::M_TRANSFERT_DEPART]),
                'livraisons' => $somme([StockConst::M_LIVRAISON]),
                'retours_clients' => $somme([StockConst::M_RETOUR_CLIENT]),
                'echecs_livraison' => $somme([StockConst::M_ECHEC_LIVRAISON]),
                'pertes' => $somme([StockConst::M_CASSE, StockConst::M_PERTE, StockConst::M_VOL, StockConst::M_CORRECTION_MOINS]),
            ],
            'preparation' => [
                'a_preparer' => StockSortie::where('statut', 'a_preparer')->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))->count(),
                'prete' => StockSortie::where('statut', 'prete')->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))->count(),
                'chez_livreur' => StockSortie::where('statut', 'chez_livreur')->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))->count(),
                'retours_a_confirmer' => StockSortie::where('statut', 'echouee')->where('retour_confirme', false)->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))->count(),
                'transferts_en_transit' => StockTransfert::where('statut', 'en_transit')
                    ->when($lieux, fn ($q) => $q->where(fn ($w) => $w->whereIn('lieu_depart_id', $lieux)->orWhereIn('lieu_arrivee_id', $lieux)))->count(),
            ],
            'alertes' => [
                'ruptures' => $ruptures->take(6)->map($produitCarte)->values(),
                'ruptures_total' => $ruptures->count(),
                'stock_faible' => $faibles->take(6)->map($produitCarte)->values(),
                'stock_faible_total' => $faibles->count(),
            ],
            'top_produits' => $top,
            'categories' => $categories,
            'valeur' => [
                'unites_en_garde' => $enGarde->count(),
                'vente' => $valeurVente,
                // Marge attendue : uniquement sur les unités dont le prix d'achat est connu.
                'marge_attendue' => $droits->voitMarges() && $avecAchat->isNotEmpty() ? (float) $avecAchat->sum('prix_vente') - $valeurAchat : null,
            ],
            'dormants' => [
                'seuil_jours' => $jours,
                'unites' => $dormants->count(),
                'valeur' => $prix ? (float) $dormants->sum('prix_achat') : null,
            ],
            'dettes_fournisseurs' => $droits->voitMarges() ? (float) StockDetteFournisseur::where('statut', 'due')->sum('montant') : null,
        ];
    }

    /** Produits en rupture (disponible = 0), hors produits uniquement en sous-traitance. */
    private function ruptures(?array $lieux): Collection
    {
        $dispos = StockUnite::where('statut', StockConst::U_EN_STOCK)->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))
            ->selectRaw('stock_produit_id, COUNT(*) as n')->groupBy('stock_produit_id')->pluck('n', 'stock_produit_id');
        $avecUnites = StockUnite::query()->distinct()->pluck('stock_produit_id')->flip();

        return StockProduit::orderBy('marque')->get()
            ->filter(fn ($p) => ($dispos[$p->id] ?? 0) === 0 && ($avecUnites->has($p->id) || ! StockCommandeService::offreSousTraitance($p->id)))
            ->values();
    }

    // ---------------------------------------------------------- marge par colis

    public function colis(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->voitMarges(), 'La marge par colis est réservée au DG.');
        [$debut, $fin] = $this->periode($request);
        $f = $request->validate([
            'circuit' => ['nullable', Rule::in(StockConst::CIRCUITS)],
            'type_transaction' => ['nullable', Rule::in(StockConst::TYPES_TRANSACTION)],
            'lieu_id' => ['nullable', 'integer'],
            'commercial_id' => ['nullable', 'integer'],
            'fournisseur_id' => ['nullable', 'integer'],
            'marge_faible' => ['nullable', 'boolean'],
        ]);
        $seuil = StockConst::reglage('stock_marge_faible_pct');

        $base = StockColis::whereBetween('date_livraison', [$debut, $fin])
            ->when($f['circuit'] ?? null, fn ($q, $v) => $q->where('circuit', $v))
            ->when($f['type_transaction'] ?? null, fn ($q, $v) => $q->where('type_transaction', $v))
            ->when($f['lieu_id'] ?? null, fn ($q, $v) => $q->where('lieu_sortie_id', $v))
            ->when($f['commercial_id'] ?? null, fn ($q, $v) => $q->where('commercial_id', $v))
            ->when($f['fournisseur_id'] ?? null, fn ($q, $v) => $q->where('fournisseur_id', $v))
            ->when($request->boolean('marge_faible'), fn ($q) => $q->whereRaw('marge_reelle < prix_vente * ? / 100', [$seuil]));

        // Marge et achats : seulement sur les colis dont le prix d'achat est connu (le reste est « Non disponible »).
        $totaux = (clone $base)->selectRaw('COUNT(*) as colis, SUM(prix_vente) as ca, SUM(prix_achat) as achats, SUM(marge_reelle) as marge,
            SUM(CASE WHEN marge_reelle IS NOT NULL THEN prix_vente ELSE 0 END) as ca_connu, SUM(CASE WHEN marge_reelle IS NULL THEN 1 ELSE 0 END) as sans_marge,
            SUM(COALESCE(commission_commercial,0) + COALESCE(commission_point_relais,0) + COALESCE(surcout_livraison,0) + COALESCE(couts_anterieurs,0)) as couts')->first();

        $page = (clone $base)->with('stockProduit')->orderByDesc('date_livraison')->paginate(25)
            ->through(fn (StockColis $c) => $this->ligneColis($c, $seuil));

        return $this->success([
            'totaux' => [
                'colis' => (int) $totaux->colis,
                'chiffre_affaires' => (float) $totaux->ca,
                'achats' => (float) $totaux->achats,
                'couts' => (float) $totaux->couts,
                'marge' => (int) $totaux->colis > (int) $totaux->sans_marge ? (float) $totaux->marge : null,
                'marge_pct' => (int) $totaux->colis > (int) $totaux->sans_marge ? self::pct((float) $totaux->marge, (float) $totaux->ca_connu) : null,
                'colis_sans_marge' => (int) $totaux->sans_marge,
            ],
            'seuil_marge_faible' => $seuil,
            'colis' => $page,
        ]);
    }

    private function ligneColis(StockColis $c, float $seuil): array
    {
        $couts = collect([$c->commission_commercial, $c->commission_point_relais, $c->surcout_livraison, $c->couts_anterieurs])->filter(fn ($v) => $v !== null)->sum();
        $pct = self::pct($c->marge_reelle, $c->prix_vente);

        return [
            'id' => $c->id,
            'commande_id' => $c->commande_id,
            'date_livraison' => $c->date_livraison,
            'produit' => $c->stockProduit?->nom,
            'circuit' => $c->circuit,
            'type_transaction' => $c->type_transaction,
            'prix_vente' => $c->prix_vente,
            'prix_achat' => $c->prix_achat,
            'total_couts' => $couts,
            'marge_reelle' => $c->marge_reelle,
            'marge_pct' => $pct,
            'origine' => $c->origine,
            'alerte' => $c->marge_reelle === null ? null : ($c->marge_reelle < 0 ? 'negative' : ($pct !== null && $pct < $seuil ? 'faible' : null)),
        ];
    }

    public function ficheColis(Request $request, StockColis $colis): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->voitMarges(), 'La marge par colis est réservée au DG.');
        $colis->load('stockProduit', 'unite', 'lieuSortie', 'fournisseur:user_id,nom_entreprise', 'commercial:id,nom,prenom', 'livreur:id,nom,prenom');

        return $this->success($this->ligneColis($colis, StockConst::reglage('stock_marge_faible_pct')) + [
            'marge_entree' => $colis->prix_achat !== null ? $colis->prix_vente - $colis->prix_achat : null,
            'origine' => $colis->origine,
            'commission_commercial' => $colis->commission_commercial,
            'commission_point_relais' => $colis->commission_point_relais,
            'surcout_livraison' => $colis->surcout_livraison,
            'couts_anterieurs' => $colis->couts_anterieurs,
            'commercial' => self::nomUser($colis->commercial),
            'lieu_sortie' => self::lieuCourt($colis->lieuSortie),
            'livreur' => self::nomUser($colis->livreur),
            'fournisseur' => $colis->fournisseur?->nom_entreprise,
            'unite' => $colis->unite ? ['id' => $colis->unite->id, 'identifiant' => $colis->unite->identifiant] : null,
        ]);
    }

    // ------------------------------------------------------------ statistiques

    public function statistiques(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('statistiques'));
        [$debut, $fin] = $this->periode($request);
        $f = $request->validate([
            'lieu_id' => ['nullable', 'integer'],
            'fournisseur_id' => ['nullable', 'integer'],
            'type_transaction' => ['nullable', Rule::in(StockConst::TYPES_TRANSACTION)],
        ]);
        $lieux = ! empty($f['lieu_id']) ? [(int) $f['lieu_id']] : null;
        $fournisseurId = $f['fournisseur_id'] ?? null;
        $type = $f['type_transaction'] ?? null;
        $prix = $droits->voitPrixAchat();

        $colis = StockColis::with('stockProduit')->whereBetween('date_livraison', [$debut, $fin])
            ->when($lieux, fn ($q) => $q->whereIn('lieu_sortie_id', $lieux))
            ->when($fournisseurId, fn ($q, $v) => $q->where('fournisseur_id', $v))
            ->when($type, fn ($q, $v) => $q->where('type_transaction', $v))->get();

        // 1. Valeur du stock + courbe du stock propre (reconstituée jour par jour, 92 jours max)
        $courbe = [];
        if ($prix) {
            $unitesPropres = StockUnite::where('type_transaction', StockConst::ACHAT_VENTE)
                ->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))
                ->when($fournisseurId, fn ($q, $v) => $q->where('fournisseur_id', $v))
                ->where('date_entree', '<=', $fin)->get(['prix_achat', 'date_entree', 'date_vente', 'statut', 'updated_at']);
            $jourDebut = $debut->copy()->max($fin->copy()->subDays(91)->startOfDay());
            for ($d = $jourDebut->copy(); $d->lte($fin); $d->addDay()) {
                $finJour = $d->copy()->endOfDay();
                $courbe[] = ['date' => $d->toDateString(), 'valeur' => (float) $unitesPropres->filter(function ($u) use ($finJour) {
                    if ($u->date_entree > $finJour) {
                        return false;
                    }
                    $sortie = in_array($u->statut, StockConst::U_EN_GARDE, true) ? null : ($u->date_vente ?? $u->updated_at);

                    return $sortie === null || $sortie > $finJour;
                })->sum('prix_achat')];
            }
        }

        // 2. Stock par lieu
        $parLieu = StockService::lieuxActifs()->when($lieux, fn ($c) => $c->whereIn('id', $lieux))->map(function ($l) use ($prix, $fournisseurId, $type) {
            $q = StockUnite::where('lieu_id', $l->id)->whereIn('statut', StockConst::U_PHYSIQUES)
                ->when($fournisseurId, fn ($r, $v) => $r->where('fournisseur_id', $v))->when($type, fn ($r, $v) => $r->where('type_transaction', $v));

            return self::lieuCourt($l) + ['unites' => (clone $q)->count(), 'valeur' => $prix ? (float) (clone $q)->sum('prix_achat') : null];
        })->values();

        // 3. Ventes par jour (ou par semaine au-delà de 62 jours)
        $parSemaine = $debut->diffInDays($fin) > 62;
        $ventes = $colis->groupBy(fn ($c) => $parSemaine ? $c->date_livraison->copy()->startOfWeek()->toDateString() : $c->date_livraison->toDateString())
            ->map(fn ($g, $date) => ['date' => $date, 'colis' => $g->count(), 'chiffre_affaires' => (float) $g->sum('prix_vente')])
            ->sortKeys()->values();

        $blocMarges = null;
        if ($droits->voitMarges()) {
            $parCircuit = collect(StockConst::CIRCUITS)->map(function ($circuit) use ($colis) {
                $g = $colis->where('circuit', $circuit);

                $connus = $g->whereNotNull('marge_reelle');

                return ['circuit' => $circuit, 'colis' => $g->count(), 'marge' => $connus->count() ? (float) $connus->sum('marge_reelle') : null,
                    'marge_pct' => $connus->count() ? self::pct((float) $connus->sum('marge_reelle'), (float) $connus->sum('prix_vente')) : null];
            })->values();
            $ouPart = [
                'commissions_commerciaux' => (float) $colis->sum('commission_commercial'),
                'commissions_points_relais' => (float) $colis->sum('commission_point_relais'),
                'surcouts_livraison' => (float) $colis->sum('surcout_livraison'),
                'livraisons_echouees' => (float) StockSortie::whereBetween('updated_at', [$debut, $fin])->sum('cout_course_echec'),
                'autres_couts_unites' => (float) $colis->sum('couts_anterieurs'),
            ];
            $parType = collect(StockConst::TYPES_TRANSACTION)->map(function ($t) use ($colis) {
                $g = $colis->where('type_transaction', $t);

                $connus = $g->whereNotNull('marge_reelle');

                return ['type_transaction' => $t, 'colis' => $g->count(), 'chiffre_affaires' => (float) $g->sum('prix_vente'),
                    'marge' => $connus->count() ? (float) $connus->sum('marge_reelle') : null,
                    'marge_pct' => $connus->count() ? self::pct((float) $connus->sum('marge_reelle'), (float) $connus->sum('prix_vente')) : null];
            })->values();
            $dettes = StockDetteFournisseur::with('fournisseur:user_id,nom_entreprise')->where('statut', 'due')
                ->when($fournisseurId, fn ($q, $v) => $q->where('fournisseur_id', $v))->get()
                ->groupBy('fournisseur_id')->map(fn ($g) => [
                    'fournisseur_id' => $g->first()->fournisseur_id,
                    'fournisseur' => $g->first()->fournisseur?->nom_entreprise,
                    'achat' => (float) $g->where('origine', 'achat')->sum('montant'),
                    'vente_depot' => (float) $g->where('origine', 'vente_depot')->sum('montant'),
                    'vente_sous_traitance' => (float) $g->where('origine', 'vente_sous_traitance')->sum('montant'),
                    'total' => (float) $g->sum('montant'),
                ])->sortByDesc('total')->values();
            $commissionsRelais = $colis->whereNotNull('lieu_sortie_id')->where('commission_point_relais', '>', 0)->groupBy('lieu_sortie_id')
                ->map(fn ($g) => ['lieu' => StockLieu::find($g->first()->lieu_sortie_id)?->nom, 'colis' => $g->count(), 'montant' => (float) $g->sum('commission_point_relais')])->values();
            $blocMarges = compact('parCircuit', 'ouPart', 'parType', 'dettes', 'commissionsRelais');
        }

        // 7. Top 10 produits (par marge réelle totale ; par unités vendues sans accès aux marges)
        $top = $colis->groupBy('stock_produit_id')->map(fn ($g) => [
            'produit' => $g->first()->stockProduit?->nom,
            'unites' => $g->count(),
            'chiffre_affaires' => (float) $g->sum('prix_vente'),
            'marge' => $droits->voitMarges() && $g->whereNotNull('marge_reelle')->isNotEmpty() ? (float) $g->sum('marge_reelle') : null,
        ])->sortByDesc($droits->voitMarges() ? 'marge' : 'unites')->take(10)->values();

        // 8. Ruptures, par lieu, depuis combien de jours
        $ruptures = $this->ruptures($lieux)->map(function ($p) {
            $derniere = StockMouvement::where('stock_produit_id', $p->id)->max('created_at');

            return ['id' => $p->id, 'produit' => $p->nom, 'depuis_jours' => $derniere ? (int) Carbon::parse($derniere)->diffInDays(now()) : null];
        })->values();

        // 9. Produits dormants : en stock depuis plus de N jours sans vente
        $jours = (int) StockConst::reglage('stock_duree_dormant_j');
        $vendusRecemment = StockColis::where('date_livraison', '>=', now()->subDays($jours))->distinct()->pluck('stock_produit_id');
        $dormants = StockUnite::with('stockProduit')->whereIn('statut', StockConst::U_PHYSIQUES)->where('date_entree', '<=', now()->subDays($jours))
            ->whereNotIn('stock_produit_id', $vendusRecemment)
            ->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))
            ->when($fournisseurId, fn ($q, $v) => $q->where('fournisseur_id', $v))
            ->when($type, fn ($q, $v) => $q->where('type_transaction', $v))->get()
            ->groupBy('stock_produit_id')->map(fn ($g) => [
                'id' => $g->first()->stock_produit_id, 'produit' => $g->first()->stockProduit->nom, 'unites' => $g->count(),
                'plus_ancien_jours' => (int) $g->min('date_entree')->diffInDays(now()),
                'valeur' => $prix ? (float) $g->sum('prix_achat') : null,
            ])->sortByDesc('plus_ancien_jours')->values();

        // 10. Pertes et écarts par lieu
        $pertes = StockDeclaration::with('lieu')->where('statut', 'validee')->whereBetween('validee_le', [$debut, $fin])
            ->when($lieux, fn ($q) => $q->whereIn('lieu_id', $lieux))->get()
            ->groupBy('lieu_id')->map(function ($g) use ($prix) {
                $ligne = ['lieu' => $g->first()->lieu?->nom];
                foreach (['casse', 'perte', 'vol', 'correction_plus', 'correction_moins', 'restitution'] as $t) {
                    $gt = $g->where('type', $t);
                    $ligne[$t] = ['nombre' => $gt->count(), 'valeur' => $prix ? (float) $gt->sum('valeur') : null];
                }

                return $ligne;
            })->values();

        return $this->success([
            'valeur_stock' => [
                'propre' => $prix ? $this->valeurStock(StockConst::ACHAT_VENTE, $lieux, $fournisseurId) : null,
                'depot' => $prix ? $this->valeurStock(StockConst::DEPOT_VENTE, $lieux, $fournisseurId) : null,
                'courbe' => $courbe,
            ],
            'par_lieu' => $parLieu,
            'ventes' => ['granularite' => $parSemaine ? 'semaine' : 'jour', 'points' => $ventes,
                'colis' => $colis->count(), 'chiffre_affaires' => (float) $colis->sum('prix_vente'),
                'marge_entree_moyenne_pct' => $prix ? $this->margeEntreeMoyenne($debut, $fin, $fournisseurId, $type) : null],
            'marges' => $blocMarges,
            'top_produits' => $top,
            'ruptures' => $ruptures,
            'dormants' => ['seuil_jours' => $jours, 'lignes' => $dormants],
            'pertes' => $pertes,
        ]);
    }

    /** Marge brute d'entrée moyenne : moyenne des marges prévues sur les entrées validées de la période. */
    private function margeEntreeMoyenne(Carbon $debut, Carbon $fin, ?int $fournisseurId, ?string $type): ?float
    {
        $lignes = \App\Models\Stock\StockLigneEntree::whereHas('entree', fn ($q) => $q->where('statut', 'validee')
            ->whereBetween('validee_le', [$debut, $fin])
            ->when($fournisseurId, fn ($r, $v) => $r->where('fournisseur_id', $v))
            ->when($type, fn ($r, $v) => $r->where('type_transaction', $v)))->get(['prix_achat', 'prix_vente', 'quantite']);
        $ventes = $lignes->sum(fn ($l) => $l->prix_vente * $l->quantite);

        return $ventes > 0 ? round(($ventes - $lignes->sum(fn ($l) => $l->prix_achat * $l->quantite)) / $ventes * 100, 1) : null;
    }

    // ----------------------------------------------------------------- journal

    public function journal(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('journal'), 'Le journal est réservé au DG.');
        [$debut, $fin] = $this->periode($request);
        $f = $request->validate([
            'type' => ['nullable', 'string', 'max:30'],
            'lieu_id' => ['nullable', 'integer'],
            'user_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:100'],
            'tout' => ['nullable', 'boolean'],
        ]);
        $terme = trim($f['q'] ?? '');

        $page = StockMouvement::with(self::RELATIONS_MOUVEMENT)
            ->when(! $request->boolean('tout'), fn ($q) => $q->whereBetween('created_at', [$debut, $fin]))
            ->when($f['type'] ?? null, fn ($q, $v) => $q->where('type', $v))
            ->when($f['lieu_id'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('lieu_depart_id', $v)->orWhere('lieu_arrivee_id', $v)))
            ->when($f['user_id'] ?? null, fn ($q, $v) => $q->where(fn ($w) => $w->where('fait_par', $v)->orWhere('valide_par', $v)))
            ->when($terme !== '', function ($q) use ($terme) {
                $q->where(function ($w) use ($terme) {
                    $numero = ltrim($terme, '#nN°o ');
                    if ($numero !== '' && ctype_digit($numero)) {
                        $w->orWhere('commande_id', (int) $numero);
                    }
                    $w->orWhere('reference', 'like', "%{$terme}%")
                        ->orWhereHas('unite', fn ($u) => $u->where('numero_serie_fabricant', 'like', "%{$terme}%")->orWhere('numero_revendeur', 'like', "%{$terme}%"));
                });
            })
            ->orderByDesc('id')->paginate(25)
            ->through(fn ($m) => self::mouvementLigne($m, $droits));

        $utilisateurs = StockMouvement::query()->whereNotNull('fait_par')->distinct()->pluck('fait_par');

        return $this->success([
            'mouvements' => $page,
            'types' => StockMouvement::query()->distinct()->orderBy('type')->pluck('type'),
            'utilisateurs' => \App\Models\User::whereIn('id', $utilisateurs)->get(['id', 'nom', 'prenom', 'email'])->map(fn ($u) => ['id' => $u->id, 'nom' => self::nomUser($u)]),
        ]);
    }
}
