<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Stock\StockDetteFournisseur;
use App\Services\Comptabilite\ComptabiliteService as Compta;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Gestionnaire de comptabilité (espace « Finance » de l'Admin). Lecture
 * seule : tout est calculé par ComptabiliteService à partir des données de
 * la plateforme. Période : date_debut / date_fin (par défaut le mois en cours).
 */
class ComptabiliteController extends Controller
{
    /** Tableau de bord : résultat, trésorerie, comparaison avec la période précédente, 12 derniers mois, engagements. */
    public function synthese(Request $request): JsonResponse
    {
        [$debut, $fin] = $this->periode($request);
        $ventes = Compta::ventes($debut, $fin);
        $totaux = Compta::totaux(Compta::ecritures($debut, $fin, $ventes), $ventes);

        $jours = (int) $debut->diffInDays($fin) + 1;
        $avantFin = $debut->copy()->subDay()->endOfDay();
        $avantDebut = $avantFin->copy()->subDays($jours - 1)->startOfDay();
        $ventesAvant = Compta::ventes($avantDebut, $avantFin);
        $avant = Compta::totaux(Compta::ecritures($avantDebut, $avantFin, $ventesAvant), $ventesAvant)['chiffres'];

        $engagements = Compta::engagements();

        return $this->success([
            'periode' => ['du' => $debut->toDateString(), 'au' => $fin->toDateString()],
            ...$totaux,
            'precedente' => [
                'du' => $avantDebut->toDateString(), 'au' => $avantFin->toDateString(),
                'chiffre_affaires_net' => $avant['chiffre_affaires_net'], 'revenus' => $avant['revenus'], 'benefice' => $avant['benefice'],
                'encaissements' => $avant['encaissements'], 'decaissements' => $avant['decaissements'], 'commandes_livrees' => $avant['commandes_livrees'],
            ],
            'evolution' => Compta::evolution($fin),
            'engagements' => [
                'total_a_payer' => $engagements['total_a_payer'],
                'total_a_recevoir' => $engagements['total_a_recevoir'],
                'retraits_en_attente' => $engagements['retraits_en_attente'],
                'a_payer' => collect($engagements['a_payer'])->map(fn ($b) => collect($b)->except('lignes')),
                'a_recevoir' => collect($engagements['a_recevoir'])->map(fn ($b) => collect($b)->except('lignes')),
            ],
        ]);
    }

    /** Bénéfice par vente livrée (une ligne par commande). */
    public function ventes(Request $request): JsonResponse
    {
        [$debut, $fin] = $this->periode($request);
        $f = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'filtre' => ['nullable', Rule::in(['non_encaissees', 'sans_cout', 'perte'])],
            'tri' => ['nullable', Rule::in(['date', 'benefice', 'benefice_asc', 'ventes'])],
        ]);
        $toutes = Compta::ventes($debut, $fin);
        $lignes = $toutes
            ->when($f['q'] ?? null, fn ($c, $q) => $c->filter(fn ($v) => self::contient($q, ['#'.$v['commande_id'], (string) $v['commande_id'], $v['client'], $v['commercial'], ...$v['produits']])))
            ->when(($f['filtre'] ?? null) === 'non_encaissees', fn ($c) => $c->where('reste_a_encaisser', '>', 0))
            ->when(($f['filtre'] ?? null) === 'sans_cout', fn ($c) => $c->where('cout_inconnu', true))
            ->when(($f['filtre'] ?? null) === 'perte', fn ($c) => $c->where('benefice', '<', 0));
        $lignes = match ($f['tri'] ?? 'date') {
            'benefice' => $lignes->sortByDesc('benefice'),
            'benefice_asc' => $lignes->sortBy('benefice'),
            'ventes' => $lignes->sortByDesc('ventes'),
            default => $lignes,
        };

        $somme = fn (string $c) => round($lignes->sum($c), 2);

        return $this->success([
            'periode' => ['du' => $debut->toDateString(), 'au' => $fin->toDateString()],
            'totaux' => [
                'commandes' => $lignes->count(),
                'ventes' => $somme('ventes'), 'remise' => $somme('remise'), 'frais_livraison' => $somme('frais_livraison'),
                'part_fournisseurs' => $somme('part_fournisseurs'), 'cout_achat' => $somme('cout_achat'),
                'commission_commercial' => $somme('commission_commercial'), 'commission_livreur' => $somme('commission_livreur'),
                'parrainage' => $somme('parrainage'), 'cout_livraison' => $somme('cout_livraison'),
                'commission_point_relais' => $somme('commission_point_relais'), 'frais_stock' => $somme('frais_stock'),
                'benefice' => $somme('benefice'), 'reste_a_encaisser' => $somme('reste_a_encaisser'),
            ],
            'liste' => $this->paginer($lignes->values(), $request),
        ]);
    }

    /** Journal de toutes les opérations de la période (résultat et trésorerie). */
    public function journal(Request $request): JsonResponse
    {
        [$debut, $fin] = $this->periode($request);
        $f = $request->validate([
            'nature' => ['nullable', Rule::in([Compta::PRODUIT, Compta::CHARGE, Compta::ENCAISSEMENT, Compta::DECAISSEMENT])],
            'categorie' => ['nullable', 'string', 'max:50'],
            'q' => ['nullable', 'string', 'max:100'],
        ]);
        // Soldes courants calculés sur toutes les écritures de la période, avant filtres :
        // trésorerie (argent disponible après chaque entrée/sortie, depuis le début de l'activité)
        // et résultat cumulé de la période (bénéfice après chaque produit/charge).
        $ouverture = Compta::soldeTresorerieAvant($debut);
        $lignes = Compta::avecSoldesCourants(Compta::ecritures($debut, $fin), $ouverture)
            ->when($f['nature'] ?? null, fn ($c, $n) => $c->where('nature', $n))
            ->when($f['categorie'] ?? null, fn ($c, $k) => $c->where('categorie', $k))
            ->when($f['q'] ?? null, fn ($c, $q) => $c->filter(fn ($e) => self::contient($q, [$e['libelle'], $e['tiers'], $e['reference'], $e['commande_id'] ? '#'.$e['commande_id'] : null])))
            ->values();

        $somme = fn (string $n) => round($lignes->where('nature', $n)->sum('montant'), 2);

        return $this->success([
            'periode' => ['du' => $debut->toDateString(), 'au' => $fin->toDateString()],
            'categories' => collect(Compta::RESULTAT + Compta::TRESORERIE)->map(fn ($d, $cle) => ['cle' => $cle, 'libelle' => $d[0], 'nature' => $d[1]])->values(),
            'totaux' => [
                'produits' => $somme(Compta::PRODUIT), 'charges' => $somme(Compta::CHARGE),
                'encaissements' => $somme(Compta::ENCAISSEMENT), 'decaissements' => $somme(Compta::DECAISSEMENT),
            ],
            'soldes' => [
                'tresorerie_ouverture' => $ouverture,
                'tresorerie_cloture' => round($ouverture + $somme(Compta::ENCAISSEMENT) - $somme(Compta::DECAISSEMENT), 2),
            ],
            'liste' => $this->paginer($lignes, $request),
        ]);
    }

    /** Trésorerie : entrées et sorties d'argent par nature et jour par jour, argent en attente. */
    public function tresorerie(Request $request): JsonResponse
    {
        [$debut, $fin] = $this->periode($request);
        $ecritures = Compta::ecritures($debut, $fin, collect())
            ->whereIn('nature', [Compta::ENCAISSEMENT, Compta::DECAISSEMENT]);
        $totaux = Compta::totaux($ecritures, collect());

        // Courbe : par jour si la période fait au plus 62 jours, sinon par mois.
        $parJour = $debut->diffInDays($fin) <= 62;
        $cle = fn ($e) => substr($e['date'], 0, $parJour ? 10 : 7);
        $groupes = $ecritures->groupBy($cle);
        $points = [];
        for ($d = $debut->copy(); $d->lte($fin); $parJour ? $d->addDay() : $d->addMonth()) {
            $k = $d->format($parJour ? 'Y-m-d' : 'Y-m');
            $g = $groupes[$k] ?? collect();
            $points[] = [
                'date' => $k,
                'encaissements' => round($g->where('nature', Compta::ENCAISSEMENT)->sum('montant'), 2),
                'decaissements' => round($g->where('nature', Compta::DECAISSEMENT)->sum('montant'), 2),
            ];
            if (! $parJour) {
                $d->startOfMonth();
            }
        }

        // Sur une longue période (« depuis le début »), la courbe commence au premier mouvement.
        while (! $parJour && count($points) > 1 && $points[0]['encaissements'] == 0 && $points[0]['decaissements'] == 0) {
            array_shift($points);
        }

        // Solde de trésorerie jour après jour, à partir de ce qui restait avant la période.
        $ouverture = Compta::soldeTresorerieAvant($debut);
        $courant = $ouverture;
        foreach ($points as &$p) {
            $courant = round($courant + $p['encaissements'] - $p['decaissements'], 2);
            $p['solde'] = $courant;
        }
        unset($p);

        $engagements = Compta::engagements();
        $bloc = fn (string $c) => collect($engagements['a_recevoir'])->firstWhere('cle', $c);

        return $this->success([
            'periode' => ['du' => $debut->toDateString(), 'au' => $fin->toDateString()],
            'lignes' => $totaux['tresorerie'],
            'encaissements' => $totaux['chiffres']['encaissements'],
            'decaissements' => $totaux['chiffres']['decaissements'],
            'flux_net' => $totaux['chiffres']['flux_net'],
            'solde_ouverture' => $ouverture,
            'solde_cloture' => round($ouverture + $totaux['chiffres']['flux_net'], 2),
            'granularite' => $parJour ? 'jour' : 'mois',
            'points' => $points,
            'en_attente' => [
                'especes_livreurs' => $bloc('especes_livreurs'),
                'ventes_non_soldees' => $bloc('ventes_non_soldees'),
                'paiements_en_ligne' => $engagements['paiements_en_ligne_en_attente'],
            ],
        ]);
    }

    /** Ce qu'Ordi'Space doit et ce qu'on lui doit, à la date du jour. */
    public function engagements(): JsonResponse
    {
        return $this->success(Compta::engagements());
    }

    /** Commissions et retraits par bénéficiaire sur la période. */
    public function commissions(Request $request): JsonResponse
    {
        [$debut, $fin] = $this->periode($request);
        $f = $request->validate([
            'statut' => ['nullable', Rule::in([STATUT_RETRAIT_EN_ATTENTE, STATUT_RETRAIT_VALIDE, STATUT_RETRAIT_REFUSE, STATUT_RETRAIT_ANNULE])],
            'role' => ['nullable', Rule::in([ROLE_COMMERCIAL, 'apporteur', ROLE_RECRUTEUR])],
        ]);
        $c = Compta::commissions($debut, $fin);
        $retraits = collect($c['retraits'])
            ->when($f['statut'] ?? null, fn ($x, $s) => $x->where('statut', $s))
            ->when(($f['role'] ?? null) === 'apporteur', fn ($x) => $x->whereIn('role', roles_apporteurs_affaire()))
            ->when(in_array($f['role'] ?? null, [ROLE_COMMERCIAL, ROLE_RECRUTEUR], true), fn ($x) => $x->where('role', $f['role']))
            ->values();

        return $this->success([
            'periode' => ['du' => $debut->toDateString(), 'au' => $fin->toDateString()],
            'beneficiaires' => $c['beneficiaires'],
            'retraits' => $this->paginer($retraits, $request),
        ]);
    }

    // ------------------------------------------------------------- outils

    /**
     * Dettes fournisseurs du module stock (achats, dépôt-vente, sous-traitance)
     * hors portefeuille fournisseur : à régler, ou déjà réglées.
     */
    public function dettesStock(Request $request): JsonResponse
    {
        $f = $request->validate(['statut' => ['nullable', Rule::in(['due', 'payee'])]]);
        $statut = $f['statut'] ?? 'due';

        $dettes = StockDetteFournisseur::with('fournisseur:user_id,nom_entreprise', 'entree:id,numero')
            ->horsPortefeuille()->where('statut', $statut)
            ->orderBy($statut === 'payee' ? 'payee_le' : 'created_at', $statut === 'payee' ? 'desc' : 'asc')
            ->get();

        $libelles = ['achat' => 'Achat de stock', 'vente_depot' => 'Vente en dépôt-vente', 'vente_sous_traitance' => 'Vente en sous-traitance'];

        return $this->success([
            'total' => round($dettes->sum('montant'), 2),
            'fournisseurs' => $dettes->groupBy('fournisseur_id')->map(fn ($g) => [
                'fournisseur_id' => $g->first()->fournisseur_id,
                'nom' => $g->first()->fournisseur?->nom_entreprise ?? 'Fournisseur',
                'total' => round($g->sum('montant'), 2),
                'dettes' => $g->map(fn (StockDetteFournisseur $d) => [
                    'id' => $d->id,
                    'origine' => $d->origine,
                    'libelle' => ($libelles[$d->origine] ?? $d->origine)
                        .($d->entree?->numero ? " {$d->entree->numero}" : '')
                        .($d->commande_id ? " — commande #{$d->commande_id}" : ''),
                    'commande_id' => $d->commande_id,
                    'montant' => (float) $d->montant,
                    'date' => $d->created_at?->toIso8601String(),
                    'payee_le' => $d->payee_le?->toIso8601String(),
                    'mode_paiement' => $d->mode_paiement,
                    'reference_paiement' => $d->reference_paiement,
                ])->values(),
            ])->sortByDesc('total')->values(),
        ]);
    }

    /** Règle des dettes fournisseurs du stock : elles sortent des dettes et entrent en trésorerie. */
    public function reglerDettesStock(Request $request): JsonResponse
    {
        $data = $request->validate([
            'dette_ids' => ['required', 'array', 'min:1'],
            'dette_ids.*' => ['integer', 'distinct'],
            'mode_paiement' => ['required', 'string', 'max:30'],
            'reference_paiement' => ['nullable', 'string', 'max:100'],
            'date_paiement' => ['nullable', 'date', 'before_or_equal:now'],
        ]);

        $reglees = DB::transaction(function () use ($data, $request) {
            $dettes = StockDetteFournisseur::whereIn('id', $data['dette_ids'])->lockForUpdate()->get();
            if ($dettes->count() !== count($data['dette_ids'])) {
                throw ValidationException::withMessages(['dette_ids' => 'Une des dettes est introuvable.']);
            }
            if ($dettes->contains(fn ($d) => $d->statut !== 'due')) {
                throw ValidationException::withMessages(['dette_ids' => 'Une des dettes est déjà réglée.']);
            }
            $horsPortefeuille = StockDetteFournisseur::whereIn('id', $data['dette_ids'])->horsPortefeuille()->count();
            if ($horsPortefeuille !== $dettes->count()) {
                throw ValidationException::withMessages(['dette_ids' => 'Une de ces ventes est déjà dans le portefeuille du fournisseur : réglez-la depuis sa fiche fournisseur.']);
            }

            $quand = isset($data['date_paiement']) ? Carbon::parse($data['date_paiement']) : now();
            StockDetteFournisseur::whereIn('id', $data['dette_ids'])->update([
                'statut' => 'payee', 'payee_le' => $quand, 'mode_paiement' => $data['mode_paiement'],
                'reference_paiement' => $data['reference_paiement'] ?? null, 'payee_par' => $request->user()->id,
            ]);

            return $dettes;
        });

        return $this->success(['dettes_reglees' => $reglees->count(), 'montant' => round($reglees->sum('montant'), 2)]);
    }

    /** @return array{0: Carbon, 1: Carbon} */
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

    /** Page de 50 lignes ; `tout=1` renvoie tout (export), plafonné à 10 000 lignes. */
    private function paginer(Collection $lignes, Request $request): array
    {
        if ($request->boolean('tout')) {
            return ['data' => $lignes->take(10000)->values(), 'current_page' => 1, 'last_page' => 1, 'total' => $lignes->count()];
        }
        $parPage = 50;
        $page = max(1, (int) $request->query('page', 1));

        return [
            'data' => $lignes->forPage($page, $parPage)->values(),
            'current_page' => $page,
            'last_page' => max(1, (int) ceil($lignes->count() / $parPage)),
            'total' => $lignes->count(),
        ];
    }

    private static function contient(string $q, array $champs): bool
    {
        $q = Str::lower(Str::ascii(trim($q)));

        return collect($champs)->filter()->contains(fn ($v) => str_contains(Str::lower(Str::ascii((string) $v)), $q));
    }
}
