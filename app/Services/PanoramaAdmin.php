<?php

namespace App\Services;

use App\Models\Client;
use App\Models\Commande;
use App\Models\CommandePartenaire;
use App\Models\Commercial;
use App\Models\DemandeSav;
use App\Models\Fournisseur;
use App\Models\JournalAudit;
use App\Models\Livraison;
use App\Models\Livreur;
use App\Models\Paiement;
use App\Models\Produit;
use App\Models\Reclamation;
use App\Models\Stock\StockUnite;
use App\Models\User;
use App\Services\Comptabilite\ComptabiliteService as Compta;
use App\Services\Stock\StockConst;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Panorama du tableau de bord général : tout Ordi'Space sur un écran, pour une
 * période (aujourd'hui, 7 jours, 30 jours, ce mois, cette année) comparée à la
 * période précédente de même durée. Chaque bloc n'est renvoyé que si l'admin a
 * accès à l'espace correspondant (un super admin voit tout).
 */
class PanoramaAdmin
{
    public const PERIODES = ['aujourd_hui', '7j', '30j', 'mois', 'annee'];

    private const EN_COURS = [STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_EN_LIVRAISON];

    private const A_RELANCER = [STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_CLIENT_INJOIGNABLE, STATUT_COMMANDE_NUMERO_INCORRECT];

    public static function pour(User $admin, string $periode): array
    {
        [$du, $au, $avantDu, $avantAu, $parMois] = self::bornes($periode);
        $acces = fn (string $espace) => $admin->type_utilisateur !== ROLE_ADMINISTRATEUR
            || ($admin->administrateur?->peutAccederEspace($espace) ?? true);
        $superAdmin = $admin->administrateur?->est_super_admin ?? true;

        return array_filter([
            'periode' => [
                'code' => $periode, 'du' => $du->toDateString(), 'au' => $au->toDateString(),
                'precedente_du' => $avantDu->toDateString(), 'precedente_au' => $avantAu->toDateString(), 'par_mois' => $parMois,
            ],
            'commandes' => $acces('commandes') ? self::commandes($du, $au, $avantDu, $avantAu, $parMois) : null,
            'finance' => $acces('finance') ? self::finance($du, $au, $avantDu, $avantAu) : null,
            'livraisons' => $acces('livreurs') ? self::livraisons($du, $au) : null,
            'commerciaux' => $acces('commerciaux') ? self::commerciaux($du, $au) : null,
            'fournisseurs' => $acces('fournisseurs') ? self::fournisseurs($du, $au) : null,
            'clients' => $acces('clients') ? self::clients($du, $au, $avantDu, $avantAu) : null,
            'maintenance' => $acces('maintenance') ? self::maintenance($du, $au) : null,
            'stock' => $acces('stock') ? self::stock($du, $au) : null,
            'partenaires' => $acces('partenaires') ? self::partenaires($du, $au) : null,
            'activite_recente' => $superAdmin ? self::activiteRecente() : null,
        ], fn ($v) => $v !== null);
    }

    /** @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: Carbon, 4: bool} */
    private static function bornes(string $periode): array
    {
        $au = now()->endOfDay();
        $du = match ($periode) {
            'aujourd_hui' => now()->startOfDay(),
            '7j' => now()->subDays(6)->startOfDay(),
            'mois' => now()->startOfMonth(),
            'annee' => now()->startOfYear(),
            default => now()->subDays(29)->startOfDay(),
        };
        $jours = (int) $du->diffInDays($au) + 1;
        $avantAu = $du->copy()->subDay()->endOfDay();
        $avantDu = $avantAu->copy()->subDays($jours - 1)->startOfDay();

        return [$du, $au, $avantDu, $avantAu, $periode === 'annee'];
    }

    private static function variation(float $maintenant, float $avant): ?float
    {
        return $avant > 0 ? round(($maintenant - $avant) / $avant * 100, 1) : null;
    }

    private static function nom(?User $u): ?string
    {
        return $u ? trim($u->prenom.' '.$u->nom) ?: null : null;
    }

    // ============================================================ commandes

    private static function commandes(Carbon $du, Carbon $au, Carbon $avantDu, Carbon $avantAu, bool $parMois): array
    {
        $chiffres = function (Carbon $d, Carbon $f) {
            $c = Commande::whereBetween('date_commande', [$d, $f])->get(['id', 'statut_commande', 'montant_total']);
            $valides = $c->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE);

            return [
                'total' => $c->count(),
                'livrees' => $c->where('statut_commande', STATUT_COMMANDE_LIVREE)->count(),
                'annulees' => $c->where('statut_commande', STATUT_COMMANDE_ANNULEE)->count(),
                'montant' => round((float) $valides->sum('montant_total'), 2),
                'panier_moyen' => $valides->count() ? round((float) $valides->avg('montant_total'), 0) : 0,
            ];
        };
        $p = $chiffres($du, $au);
        $a = $chiffres($avantDu, $avantAu);

        // Courbe : une barre par jour (par mois sur l'année).
        $lignes = Commande::whereBetween('date_commande', [$du, $au])->get(['date_commande', 'statut_commande', 'montant_total']);
        $cle = fn ($d) => Carbon::parse($d)->format($parMois ? 'Y-m' : 'Y-m-d');
        $groupes = $lignes->groupBy(fn ($c) => $cle($c->date_commande));
        $courbe = [];
        for ($d = $du->copy(); $d->lte($au); $parMois ? $d->addMonth() : $d->addDay()) {
            $g = $groupes[$d->format($parMois ? 'Y-m' : 'Y-m-d')] ?? collect();
            $courbe[] = [
                'date' => $d->format($parMois ? 'Y-m' : 'Y-m-d'),
                'commandes' => $g->count(),
                'livrees' => $g->where('statut_commande', STATUT_COMMANDE_LIVREE)->count(),
                'montant' => round((float) $g->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)->sum('montant_total'), 2),
            ];
        }

        $parStatut = Commande::select('statut_commande', DB::raw('count(*) as n'))->groupBy('statut_commande')->pluck('n', 'statut_commande')->map(fn ($n) => (int) $n);

        $parCanal = Commande::whereBetween('date_commande', [$du, $au])->with('canalVente:id,nom_canal')->get(['id', 'canal_vente_id', 'montant_total', 'statut_commande'])
            ->groupBy(fn ($c) => $c->canalVente?->nom_canal ?? 'Autre')
            ->map(fn ($g, $nom) => ['nom' => $nom, 'commandes' => $g->count(), 'montant' => round((float) $g->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)->sum('montant_total'), 2)])
            ->sortByDesc('commandes')->values();

        $topProduits = DB::table('lignes_commande as l')
            ->join('commandes as c', 'c.id', '=', 'l.commande_id')
            ->leftJoin('produits as p', 'p.id', '=', 'l.produit_id')
            ->whereBetween('c.date_commande', [$du, $au])->where('c.statut_commande', '!=', STATUT_COMMANDE_ANNULEE)
            ->groupBy('l.produit_id', 'p.nom_produit')
            ->selectRaw('l.produit_id as id, p.nom_produit as nom, sum(l.quantite) as quantite, sum(l.quantite * l.prix_unitaire) as montant')
            ->orderByDesc('quantite')->limit(6)->get()
            ->map(fn ($r) => ['id' => $r->id, 'nom' => $r->nom ?? 'Produit supprimé', 'quantite' => (int) $r->quantite, 'montant' => round((float) $r->montant, 2)]);

        $topZones = DB::table('commandes as c')
            ->join('livraisons as v', 'v.commande_id', '=', 'c.id')
            ->join('adresses as a', 'a.id', '=', 'v.adresse_id')
            ->leftJoin('localites as z', 'z.id', '=', 'a.localite_id')
            ->whereBetween('c.date_commande', [$du, $au])->where('c.statut_commande', '!=', STATUT_COMMANDE_ANNULEE)
            ->groupBy('z.nom', 'a.ville')
            ->selectRaw('coalesce(z.nom, a.ville) as nom, count(*) as commandes')
            ->orderByDesc('commandes')->limit(6)->get()
            ->map(fn ($r) => ['nom' => $r->nom ?? 'Non précisé', 'commandes' => (int) $r->commandes]);

        $dernieres = Commande::with('client.user:id,nom,prenom')->latest('date_commande')->limit(6)
            ->get(['id', 'client_id', 'statut_commande', 'montant_total', 'date_commande'])
            ->map(fn ($c) => ['id' => $c->id, 'client' => self::nom($c->client?->user), 'statut' => $c->statut_commande, 'montant' => (float) $c->montant_total, 'date' => Carbon::parse($c->date_commande)->toIso8601String()]);

        $enRetard = Livraison::where('date_livraison_prevue', '<', now())
            ->whereHas('commande', fn ($q) => $q->whereIn('statut_commande', [...self::EN_COURS, ...self::A_RELANCER]))->count();

        return [
            'periode' => $p,
            'precedente' => $a,
            'variations' => [
                'total' => self::variation($p['total'], $a['total']),
                'montant' => self::variation($p['montant'], $a['montant']),
                'livrees' => self::variation($p['livrees'], $a['livrees']),
                'panier_moyen' => self::variation($p['panier_moyen'], $a['panier_moyen']),
            ],
            'taux_livraison' => $p['total'] ? round($p['livrees'] / $p['total'] * 100, 1) : null,
            'taux_annulation' => $p['total'] ? round($p['annulees'] / $p['total'] * 100, 1) : null,
            'courbe' => $courbe,
            'par_statut' => $parStatut,
            'par_canal' => $parCanal,
            'top_produits' => $topProduits,
            'top_zones' => $topZones,
            'dernieres' => $dernieres,
            'alertes' => [
                'en_attente_24h' => Commande::where('statut_commande', STATUT_COMMANDE_EN_ATTENTE)->where('date_commande', '<', now()->subDay())->count(),
                'livraisons_en_retard' => $enRetard,
                'a_relancer' => Commande::whereIn('statut_commande', self::A_RELANCER)->count(),
            ],
        ];
    }

    // ============================================================ finance

    private static function finance(Carbon $du, Carbon $au, Carbon $avantDu, Carbon $avantAu): array
    {
        $chiffres = function (Carbon $d, Carbon $f) {
            $ventes = Compta::ventes($d, $f);

            return Compta::totaux(Compta::ecritures($d, $f, $ventes), $ventes)['chiffres'];
        };
        $p = $chiffres($du, $au);
        $a = $chiffres($avantDu, $avantAu);
        $engagements = Compta::engagements();
        $especes = collect($engagements['a_recevoir'])->firstWhere('cle', 'especes_livreurs');

        $cles = ['chiffre_affaires_net', 'marge_ventes', 'revenus', 'benefice', 'encaissements', 'decaissements', 'flux_net', 'commandes_livrees', 'taux_benefice', 'depenses_entreprise'];

        return [
            'periode' => collect($p)->only($cles),
            'variations' => collect(['chiffre_affaires_net', 'benefice', 'encaissements', 'decaissements'])
                ->mapWithKeys(fn ($k) => [$k => self::variation((float) $p[$k], (float) $a[$k])]),
            'tresorerie' => round(Compta::soldeTresorerieAvant(now()->addDay()->startOfDay()), 2),
            'a_payer' => $engagements['total_a_payer'],
            'a_recevoir' => $engagements['total_a_recevoir'],
            'especes_chez_livreurs' => (float) ($especes['montant'] ?? 0),
            'retraits_en_attente' => $engagements['retraits_en_attente'],
            'paiements_en_ligne_en_attente' => $engagements['paiements_en_ligne_en_attente'],
            'a_payer_detail' => collect($engagements['a_payer'])->map(fn ($b) => ['cle' => $b['cle'], 'libelle' => $b['libelle'], 'montant' => $b['montant']])->where('montant', '>', 0)->values(),
            'evolution' => collect(Compta::evolution(now()))->map(fn ($m) => collect($m)->only(['mois', 'chiffre_affaires_net', 'benefice'])),
        ];
    }

    // ============================================================ livraisons

    private static function livraisons(Carbon $du, Carbon $au): array
    {
        $periode = Livraison::whereBetween('updated_at', [$du, $au]);
        $enCourse = Livraison::whereIn('statut_livraison', [STATUT_LIVRAISON_ASSIGNEE, STATUT_LIVRAISON_EN_COURS])->whereNotNull('livreur_id');

        $top = Livraison::with('livreur.user:id,nom,prenom')->where('statut_livraison', STATUT_LIVRAISON_LIVREE)
            ->whereBetween('date_livraison_effective', [$du, $au])->whereNotNull('livreur_id')->get(['id', 'livreur_id'])
            ->groupBy('livreur_id')->map(fn ($g) => ['id' => $g->first()->livreur_id, 'nom' => self::nom($g->first()->livreur?->user), 'livrees' => $g->count()])
            ->sortByDesc('livrees')->take(5)->values();

        return [
            'livreurs' => Livreur::count(),
            'disponibles' => Livreur::where('disponible', true)->count(),
            'en_course' => (clone $enCourse)->distinct('livreur_id')->count('livreur_id'),
            'en_cours' => (clone $enCourse)->count(),
            'sans_livreur' => Livraison::where('statut_livraison', STATUT_LIVRAISON_EN_ATTENTE_LIVREUR)->count(),
            'prevues_aujourdhui' => Livraison::whereBetween('date_livraison_prevue', [now()->startOfDay(), now()->endOfDay()])
                ->whereNotIn('statut_livraison', [STATUT_LIVRAISON_LIVREE, STATUT_LIVRAISON_ECHOUEE])->count(),
            'livrees' => Livraison::where('statut_livraison', STATUT_LIVRAISON_LIVREE)->whereBetween('date_livraison_effective', [$du, $au])->count(),
            'echouees' => (clone $periode)->where('statut_livraison', STATUT_LIVRAISON_ECHOUEE)->count(),
            'especes_non_deposees' => (float) Paiement::where('mode_paiement', MODE_PAIEMENT_ESPECES)->where('statut_paiement', STATUT_PAIEMENT_CONFIRME)
                ->whereNotNull('livreur_id')->whereNull('date_depot')->sum('montant'),
            'depots_en_retard' => Paiement::where('mode_paiement', MODE_PAIEMENT_ESPECES)->where('statut_paiement', STATUT_PAIEMENT_CONFIRME)
                ->whereNotNull('livreur_id')->whereNull('date_depot')->where('date_limite_depot', '<', now())->count(),
            'top' => $top,
        ];
    }

    // ============================================================ commerciaux

    private static function commerciaux(Carbon $du, Carbon $au): array
    {
        $humains = Commercial::where('type_commercial', TYPE_COMMERCIAL_HUMAIN);
        $ventes = Commande::with('commercial.user:id,nom,prenom')->whereNotNull('commercial_id')
            ->whereBetween('date_commande', [$du, $au])->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)
            ->get(['id', 'commercial_id', 'statut_commande', 'montant_total']);

        return [
            'total' => (clone $humains)->count(),
            'actifs' => $ventes->pluck('commercial_id')->unique()->count(),
            'commandes' => $ventes->count(),
            'montant' => round((float) $ventes->sum('montant_total'), 2),
            'commissions_dues' => round((float) (clone $humains)->sum('solde_portefeuille'), 2),
            'top' => $ventes->groupBy('commercial_id')->map(fn ($g) => [
                'id' => $g->first()->commercial_id,
                'nom' => self::nom($g->first()->commercial?->user),
                'commandes' => $g->count(),
                'livrees' => $g->where('statut_commande', STATUT_COMMANDE_LIVREE)->count(),
                'montant' => round((float) $g->sum('montant_total'), 2),
            ])->sortByDesc('montant')->take(5)->values(),
        ];
    }

    // ============================================================ fournisseurs

    private static function fournisseurs(Carbon $du, Carbon $au): array
    {
        $top = DB::table('lignes_commande as l')
            ->join('commandes as c', 'c.id', '=', 'l.commande_id')
            ->join('produits as p', 'p.id', '=', 'l.produit_id')
            ->join('fournisseurs as f', 'f.user_id', '=', 'p.fournisseur_id')
            ->whereBetween('c.date_commande', [$du, $au])->where('c.statut_commande', '!=', STATUT_COMMANDE_ANNULEE)
            ->groupBy('f.user_id', 'f.nom_entreprise')
            ->selectRaw('f.user_id as id, f.nom_entreprise as nom, sum(l.quantite) as quantite, sum(l.quantite * l.prix_unitaire) as montant')
            ->orderByDesc('montant')->limit(5)->get()
            ->map(fn ($r) => ['id' => (int) $r->id, 'nom' => $r->nom, 'quantite' => (int) $r->quantite, 'montant' => round((float) $r->montant, 2)]);

        return [
            'total' => Fournisseur::count(),
            'actifs' => $top->count() < 5 ? $top->count() : DB::table('lignes_commande as l')
                ->join('commandes as c', 'c.id', '=', 'l.commande_id')->join('produits as p', 'p.id', '=', 'l.produit_id')
                ->whereBetween('c.date_commande', [$du, $au])->where('c.statut_commande', '!=', STATUT_COMMANDE_ANNULEE)
                ->whereNotNull('p.fournisseur_id')->distinct()->count('p.fournisseur_id'),
            'solde_du' => round((float) Fournisseur::where('solde_portefeuille', '>', 0)->sum('solde_portefeuille'), 2),
            'produits_a_valider' => Produit::where('statut_produit', STATUT_PRODUIT_EN_ATTENTE)->count(),
            'nouveaux_produits' => Produit::whereBetween('created_at', [$du, $au])->count(),
            'top' => $top,
        ];
    }

    // ============================================================ clients

    private static function clients(Carbon $du, Carbon $au, Carbon $avantDu, Carbon $avantAu): array
    {
        $nouveaux = Client::whereBetween('created_at', [$du, $au])->count();
        $acheteurs = Commande::whereBetween('date_commande', [$du, $au])->where('statut_commande', '!=', STATUT_COMMANDE_ANNULEE)->distinct()->count('client_id');
        $fideles = Commande::where('statut_commande', STATUT_COMMANDE_LIVREE)->select('client_id')->groupBy('client_id')->havingRaw('count(*) > 1')->get()->count();

        return [
            'total' => Client::count(),
            'nouveaux' => $nouveaux,
            'variation_nouveaux' => self::variation($nouveaux, Client::whereBetween('created_at', [$avantDu, $avantAu])->count()),
            'acheteurs' => $acheteurs,
            'fideles' => $fideles,
            'reclamations_ouvertes' => Reclamation::whereIn('statut', [STATUT_RECLAMATION_NOUVELLE, STATUT_RECLAMATION_EN_COURS])->count(),
            'reclamations_periode' => Reclamation::whereBetween('created_at', [$du, $au])->count(),
        ];
    }

    // ============================================================ maintenance

    private static function maintenance(Carbon $du, Carbon $au): array
    {
        $statuts = DemandeSav::coteOrdispace()->select('statut_demande', DB::raw('count(*) as n'))->groupBy('statut_demande')->pluck('n', 'statut_demande');

        return [
            'en_attente' => (int) ($statuts[STATUT_DEMANDE_SAV_EN_ATTENTE] ?? 0),
            'planifiees' => (int) ($statuts[STATUT_DEMANDE_SAV_PLANIFIEE] ?? 0),
            'en_cours' => (int) ($statuts[STATUT_DEMANDE_SAV_EN_COURS] ?? 0),
            'resolues_periode' => DemandeSav::coteOrdispace()->whereIn('statut_demande', [STATUT_DEMANDE_SAV_RESOLUE, STATUT_DEMANDE_SAV_CLOTUREE])
                ->whereBetween('updated_at', [$du, $au])->count(),
            'nouvelles_periode' => DemandeSav::coteOrdispace()->whereBetween('created_at', [$du, $au])->count(),
        ];
    }

    // ============================================================ stock

    private static function stock(Carbon $du, Carbon $au): array
    {
        $enStock = StockUnite::whereIn('statut', StockConst::U_PHYSIQUES);

        return [
            'unites' => (clone $enStock)->count(),
            'valeur_achat' => round((float) (clone $enStock)->sum('prix_achat'), 2),
            'valeur_vente' => round((float) (clone $enStock)->sum('prix_vente'), 2),
            'reservees' => StockUnite::where('statut', StockConst::U_RESERVE)->count(),
            'chez_livreurs' => StockUnite::whereIn('statut', [StockConst::U_EN_TRANSIT, StockConst::U_CHEZ_LIVREUR])->count(),
            'vendues' => StockUnite::where('statut', StockConst::U_VENDU)->whereBetween('date_vente', [$du, $au])->count(),
            'sav' => StockUnite::where('statut', StockConst::U_SAV)->count(),
            'catalogue_stock_faible' => Produit::where('quantite_stock', '>', 0)->where('quantite_stock', '<=', 5)->count(),
            'catalogue_ruptures' => Produit::where('statut_produit', STATUT_PRODUIT_VALIDE)->where('quantite_stock', '<=', 0)->count(),
        ];
    }

    // ============================================================ partenaires

    private static function partenaires(Carbon $du, Carbon $au): array
    {
        $periode = CommandePartenaire::whereBetween('created_at', [$du, $au]);

        return [
            'commandes' => (clone $periode)->count(),
            'montant' => round((float) (clone $periode)->where('statut', '!=', 'annulee')->sum('montant_total'), 2),
            'en_cours' => CommandePartenaire::whereNotIn('statut', CommandePartenaire::STATUTS_FINAUX)->count(),
        ];
    }

    // ============================================================ journal

    private static function activiteRecente(): Collection
    {
        return JournalAudit::with('user:id,nom,prenom')->latest('date_heure')->limit(8)
            ->get(['id', 'user_id', 'action', 'details', 'date_heure', 'commande_id'])
            ->map(fn ($j) => [
                'id' => $j->id, 'action' => $j->action, 'details' => $j->details, 'auteur' => self::nom($j->user),
                'date' => $j->date_heure ? Carbon::parse($j->date_heure)->toIso8601String() : null, 'commande_id' => $j->commande_id,
            ]);
    }
}
