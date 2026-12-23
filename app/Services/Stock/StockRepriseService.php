<?php

namespace App\Services\Stock;

use App\Models\Commande;
use App\Models\LigneCommande;
use App\Models\Produit;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockProduit;
use App\Models\TransactionPortefeuilleCommercial;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Reprise de l'existant : nourrit le module stock avec ce que la plateforme
 * connaît déjà, sans jamais inventer de donnée.
 *
 * 1. Chaque produit physique validé du catalogue reçoit sa fiche stock (reliée).
 *    Sans unité identifiée, cela ne change rien au circuit des commandes.
 * 2. Les ventes déjà livrées deviennent l'historique des colis (marges,
 *    statistiques). Un coût inconnu reste « Non disponible » (null), jamais 0.
 * 3. La quantité déjà au catalogue est mémorisée comme « non identifiée » : elle
 *    est absorbée à la première publication des unités saisies par une entrée,
 *    pour que le même appareil ne soit pas compté deux fois.
 *
 * Rejouable sans doublon : un produit déjà relié ou une vente déjà reprise est ignoré.
 */
class StockRepriseService
{
    public const ORIGINE_REPRISE = 'reprise';

    public const ORIGINE_CATALOGUE = 'catalogue';

    /** Aperçu de ce que la reprise ferait (rien n'est écrit). */
    public static function analyser(): array
    {
        $candidats = self::produitsACreer();
        $relies = StockProduit::whereNotNull('produit_id')->pluck('produit_id');
        $produitsRelies = $relies->merge($candidats->pluck('id'));
        $ventes = self::lignesLivreesARependre($produitsRelies->all());
        $unitesVendues = (int) $ventes->sum(fn ($l) => max(1, (int) $l->quantite));
        $avecPrix = (int) $ventes->filter(fn ($l) => $l->prix_partenaire_unitaire !== null)->sum(fn ($l) => max(1, (int) $l->quantite));

        $catalogue = Produit::whereIn('id', $produitsRelies)->get(['id', 'fournisseur_id', 'quantite_stock']);
        $enCours = Commande::whereIn('statut_commande', [STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_EN_LIVRAISON])
            ->whereHas('lignes', fn ($q) => $q->whereIn('produit_id', $produitsRelies))->count();

        return [
            'produits' => [
                'a_creer' => $candidats->map(fn (Produit $p) => [
                    'produit_id' => $p->id,
                    'nom' => $p->nom_produit,
                    'categorie' => $p->categorie?->nom_categorie,
                    'fournisseur' => $p->fournisseur?->nom_entreprise,
                    'suivi_serie' => self::suiviSerie($p),
                    'quantite_catalogue' => (int) $p->quantite_stock,
                    'prix_vente' => (float) ($p->prix_vente ?? $p->prix),
                ])->values(),
                'deja_relies' => $relies->count(),
                'exclus_numeriques' => Produit::where('statut_produit', STATUT_PRODUIT_VALIDE)->where('type_livraison', TYPE_LIVRAISON_NUMERIQUE)->count(),
                'exclus_non_valides' => Produit::where('statut_produit', '!=', STATUT_PRODUIT_VALIDE)->count(),
            ],
            'ventes' => [
                'commandes' => $ventes->pluck('commande_id')->unique()->count(),
                'unites' => $unitesVendues,
                'avec_prix_achat' => $avecPrix,
                'sans_prix_achat' => $unitesVendues - $avecPrix,
                'chiffre_affaires' => (float) $ventes->sum(fn ($l) => (float) $l->prix_unitaire * max(1, (int) $l->quantite)),
            ],
            'quantites_catalogue' => [
                'chez_fournisseurs' => (int) $catalogue->whereNotNull('fournisseur_id')->sum('quantite_stock'),
                'ordispace' => (int) $catalogue->whereNull('fournisseur_id')->sum('quantite_stock'),
            ],
            'commandes_en_cours' => $enCours,
            'derniere_reprise' => StockProduit::max('repris_le'),
        ];
    }

    /** Applique la reprise. Retourne ce qui a été créé. */
    public static function appliquer(User $user): array
    {
        return DB::transaction(function () use ($user) {
            $crees = 0;
            foreach (self::produitsACreer() as $p) {
                self::creerFiche($p, $user->id);
                $crees++;
            }

            $parProduit = StockProduit::whereNotNull('produit_id')->get()->keyBy('produit_id');
            $colis = 0;
            $lignes = self::lignesLivreesARependre($parProduit->keys()->all());
            $commandes = Commande::with('commercial', 'livraison', 'lignes')->whereIn('id', $lignes->pluck('commande_id')->unique())->get()->keyBy('id');
            foreach ($lignes as $ligne) {
                $commande = $commandes[$ligne->commande_id] ?? null;
                $sp = $parProduit[$ligne->produit_id] ?? null;
                if ($commande && $sp) {
                    $colis += self::creerColisDepuisLigne($commande, $ligne, $sp, self::ORIGINE_REPRISE);
                }
            }

            return ['produits_crees' => $crees, 'colis_crees' => $colis];
        });
    }

    /**
     * Fiche stock automatique : tout produit physique publié au catalogue
     * (fournisseur, coordinateur, admin) reçoit sa fiche stock reliée, comme à
     * la reprise. Sans unité saisie, le circuit des commandes ne change pas ;
     * sa quantité au catalogue est mémorisée pour être absorbée par la première
     * entrée (le même appareil n'est jamais compté deux fois).
     * Idempotent : rien si le produit n'est pas éligible ou déjà relié.
     */
    public static function ficheAutomatique(int $produitId, ?int $auteurId = null): ?StockProduit
    {
        return DB::transaction(function () use ($produitId, $auteurId) {
            $p = Produit::with('categorie:id,nom_categorie', 'images')->lockForUpdate()->find($produitId);
            if (! $p || ! self::eligible($p) || StockProduit::where('produit_id', $p->id)->exists()) {
                return null;
            }

            return self::creerFiche($p, $auteurId);
        });
    }

    /** Produit physique validé, encore au catalogue. */
    public static function eligible(Produit $p): bool
    {
        return $p->statut_produit === STATUT_PRODUIT_VALIDE
            && $p->type_livraison !== TYPE_LIVRAISON_NUMERIQUE
            && ! $p->trashed();
    }

    private static function creerFiche(Produit $p, ?int $auteurId): StockProduit
    {
        return StockProduit::create([
            'categorie_id' => $p->categorie_id,
            'marque' => mb_substr(self::marque($p), 0, 60),
            'modele' => mb_substr(self::modele($p), 0, 150),
            'processeur' => self::court($p->processeur, 120),
            'memoire_ram' => self::court($p->memoire_ram, 40),
            'stockage' => self::court($p->stockage, 60),
            'ecran' => self::court($p->taille, 40),
            'etat' => self::etat($p->etat_produit),
            'suivi_serie' => self::suiviSerie($p),
            'garantie_mois' => (int) ($p->duree_garantie_mois ?? 0),
            'seuil_alerte' => 1,
            // Les images du catalogue sont sur le disque public : on réutilise la première.
            'photo' => IMAGE_PRODUIT_DISQUE === 'public' ? $p->images->sortBy('ordre_affichage')->first()?->getRawOriginal('url_image') : null,
            'produit_id' => $p->id,
            'catalogues' => ['commerciaux', 'livreurs', 'client', 'site'],
            'quantite_catalogue_reprise' => max(0, (int) $p->quantite_stock),
            'repris_le' => now(),
            'cree_par' => $auteurId,
        ]);
    }

    /**
     * Vente d'un produit relié sans unité identifiée (historique, ou livraison
     * après la reprise tant que le stock n'est pas saisi) → colis « catalogue ».
     * Retourne le nombre de colis créés (un par article).
     */
    public static function creerColisDepuisLigne(Commande $commande, LigneCommande $ligne, StockProduit $sp, string $origine): int
    {
        if (StockColis::where('commande_id', $commande->id)->where('stock_produit_id', $sp->id)->exists()) {
            return 0;
        }
        $catalogue = Produit::withTrashed()->find($ligne->produit_id);
        $quantite = max(1, (int) $ligne->quantite);
        $prixVente = (float) $ligne->prix_unitaire;
        // Prix fournisseur connu seulement pour les lignes du circuit actuel (prix partenaire mémorisé).
        $prixAchat = $ligne->prix_partenaire_unitaire !== null ? (float) $ligne->prix_partenaire_unitaire : null;

        $commercial = $commande->commercial;
        $estCommercial = $commercial && ! $commercial->estAgentIa();
        $commission = $estCommercial ? self::commissionParArticle($commande, $ligne) : 0.0;

        $couts = array_filter([$commission, 0.0], fn ($c) => $c !== null);
        $marge = $prixAchat === null ? null : round($prixVente - $prixAchat - array_sum($couts), 2);
        $date = $commande->livraison?->date_livraison_effective ?? $commande->updated_at ?? now();

        for ($i = 0; $i < $quantite; $i++) {
            StockColis::create([
                'commande_id' => $commande->id,
                'stock_produit_id' => $sp->id,
                'circuit' => ($estCommercial ? 'commercial_' : 'direct_').'entrepot',
                'type_transaction' => $catalogue?->fournisseur_id ? StockConst::DEPOT_VENTE : StockConst::ACHAT_VENTE,
                'fournisseur_id' => $catalogue?->fournisseur_id,
                'commercial_id' => $estCommercial ? $commande->commercial_id : null,
                'lieu_sortie_id' => null,
                'livreur_id' => $commande->livraison?->livreur_id,
                'prix_vente' => $prixVente,
                'prix_achat' => $prixAchat,
                'commission_commercial' => $commission,
                'commission_point_relais' => 0, // aucun point relais dans l'ancien circuit
                'surcout_livraison' => null, // coût réel du livreur inconnu
                'couts_anterieurs' => null,
                'marge_reelle' => $marge,
                'date_livraison' => $date,
                'origine' => $origine,
            ]);
        }

        return $quantite;
    }

    /** Livraison d'une commande : produits reliés vendus sans unité identifiée. */
    public static function colisPourVentesHorsStock(Commande $commande): void
    {
        $commande->loadMissing('lignes', 'commercial', 'livraison');
        $parProduit = StockProduit::whereIn('produit_id', $commande->lignes->pluck('produit_id')->filter())->get()->keyBy('produit_id');
        foreach ($commande->lignes as $ligne) {
            $sp = $parProduit[$ligne->produit_id] ?? null;
            if ($sp) {
                self::creerColisDepuisLigne($commande, $ligne, $sp, self::ORIGINE_CATALOGUE);
            }
        }
    }

    /**
     * Commission réellement créditée au commercial pour la commande, répartie au
     * prorata du montant de chaque ligne. Non créditée → inconnue (null).
     */
    private static function commissionParArticle(Commande $commande, LigneCommande $ligne): ?float
    {
        $credit = (float) TransactionPortefeuilleCommercial::where('commande_id', $commande->id)
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->sum('montant');
        if ($credit <= 0) {
            return null;
        }
        $total = (float) $commande->lignes->sum(fn ($l) => (float) $l->prix_unitaire * max(1, (int) $l->quantite));
        $part = $total > 0 ? ((float) $ligne->prix_unitaire * max(1, (int) $ligne->quantite)) / $total : 1;

        return round($credit * $part / max(1, (int) $ligne->quantite), 2);
    }

    /** @return Collection<int, Produit> */
    private static function produitsACreer(): Collection
    {
        $relies = StockProduit::whereNotNull('produit_id')->pluck('produit_id');

        return Produit::with('categorie:id,nom_categorie', 'fournisseur:user_id,nom_entreprise', 'images')
            ->where('statut_produit', STATUT_PRODUIT_VALIDE)
            ->where(fn ($q) => $q->whereNull('type_livraison')->orWhere('type_livraison', '!=', TYPE_LIVRAISON_NUMERIQUE))
            ->whereNotIn('id', $relies)
            ->orderBy('id')->get();
    }

    /** Lignes de commandes livrées, sur des produits reliés, pas encore reprises en colis. */
    private static function lignesLivreesARependre(array $produitIds): Collection
    {
        if (! $produitIds) {
            return collect();
        }
        $dejaRepris = StockColis::with('stockProduit:id,produit_id')->get(['id', 'commande_id', 'stock_produit_id'])
            ->map(fn ($c) => $c->commande_id.'-'.$c->stockProduit?->produit_id);
        $cles = $dejaRepris->flip();

        return LigneCommande::whereIn('produit_id', $produitIds)
            ->whereHas('commande', fn ($q) => $q->where('statut_commande', STATUT_COMMANDE_LIVREE))
            ->orderBy('commande_id')->get()
            ->reject(fn ($l) => isset($cles[$l->commande_id.'-'.$l->produit_id]))
            ->values();
    }

    public static function suiviSerie(Produit $p): bool
    {
        return StockConst::categorieImposeSerie($p->categorie?->nom_categorie)
            || StockConst::categorieImposeSerie($p->nom_produit) && ! preg_match('/sac|chargeur|souris|clavier|batterie|câble|cable/i', (string) $p->categorie?->nom_categorie);
    }

    private static function marque(Produit $p): string
    {
        $marque = trim((string) $p->marque);

        return $marque !== '' ? $marque : (strtok(trim((string) $p->nom_produit), ' ') ?: 'Sans marque');
    }

    /** Nom du produit sans la marque en tête (« HP EliteBook 840 » → « EliteBook 840 »). */
    private static function modele(Produit $p): string
    {
        $nom = trim((string) $p->nom_produit);
        $marque = self::marque($p);
        $sans = preg_replace('/^'.preg_quote($marque, '/').'\s+/iu', '', $nom);

        return trim($sans) !== '' ? trim($sans) : $nom;
    }

    private static function etat(?string $etat): string
    {
        return match ($etat) {
            'reconditionne' => 'reconditionne',
            'occasion', 'quasi_neuf' => 'occasion',
            default => 'neuf',
        };
    }

    private static function court(?string $v, int $max): ?string
    {
        $v = trim((string) $v);

        return $v === '' ? null : mb_substr($v, 0, $max);
    }
}
