<?php

namespace App\Services;

use App\Models\AchatExterne;
use App\Models\Commande;
use App\Models\CommandePartenaire;
use App\Models\Fournisseur;
use App\Models\JournalAudit;
use App\Models\Produit;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockLigneEntree;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockRetourClient;
use App\Models\Stock\StockSortie;
use App\Models\Stock\StockSousTraitance;
use App\Models\Stock\StockTransfertUnite;
use App\Models\Stock\StockUnite;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Models\User;
use App\Services\Stock\StockConst;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Suppression définitive d'un fournisseur par l'admin.
 *
 * Supprimé : son compte (connexion, rôles, sessions, notifications, messages,
 * réclamations…), sa fiche entreprise, ses produits jamais vendus (photos, barèmes,
 * discussions, négociations, paniers, assignations, offres partenaires), ses entrées
 * de stock non validées. Il disparaît de toutes les listes, fiches et statistiques.
 *
 * Gardé, sans lien vers lui (choix « garder les commandes ») : les commandes des
 * clients et les produits déjà vendus (retirés de la plateforme, comme une suppression
 * de produit habituelle), et les écritures d'argent déjà passées (crédits et paiements
 * de portefeuille, commissions externes réglées, dettes du stock réglées) : sans elles,
 * la comptabilité passée afficherait des bénéfices faux.
 *
 * Refusé tant qu'il reste quelque chose à régler : commande en cours avec ses produits,
 * argent dû dans un sens ou dans l'autre, appareils en garde dans le stock.
 */
class SuppressionFournisseur
{
    private const STATUTS_EN_COURS = [
        STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_EN_LIVRAISON,
        STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_CLIENT_INJOIGNABLE, STATUT_COMMANDE_NUMERO_INCORRECT,
    ];

    /** Ce qui sera supprimé / gardé, et ce qui bloque (écran de confirmation). */
    public static function apercu(Fournisseur $f): array
    {
        $ids = self::produitIds($f);
        $vendus = self::produitsVendus($ids);

        return [
            'fournisseur' => ['id' => $f->user_id, 'nom' => $f->nom_entreprise],
            'produits_supprimes' => count(array_diff($ids, $vendus)),
            'produits_retires' => count($vendus),
            'commandes_gardees' => Commande::withoutGlobalScopes()->whereHas('lignes', fn ($q) => $q->whereIn('produit_id', $ids))->count(),
            'blocages' => self::blocages($f, $ids),
            // Mode « compte de test » : tout est effacé, seules les commandes de partenaires en cours bloquent.
            'blocages_compte_test' => self::blocages($f, $ids, true),
            'argent_annule' => round((float) $f->solde_portefeuille
                + (float) StockDetteFournisseur::where('fournisseur_id', $f->user_id)->whereNull('payee_le')->sum('montant'), 2),
        ];
    }

    /** @return list<string> */
    public static function blocages(Fournisseur $f, ?array $ids = null, bool $compteTest = false): array
    {
        $ids ??= self::produitIds($f);
        $b = [];

        $partenaires = CommandePartenaire::whereNotIn('statut', CommandePartenaire::STATUTS_FINAUX)
            ->whereHas('lignes', fn ($q) => $q->whereIn('produit_id', $ids))->count();
        if ($partenaires > 0) {
            $b[] = "{$partenaires} commande(s) de partenaires en cours contiennent ses produits.";
        }
        if ($compteTest) {
            return $b;
        }

        $enCours = Commande::whereIn('statut_commande', self::STATUTS_EN_COURS)
            ->whereHas('lignes', fn ($q) => $q->whereIn('produit_id', $ids))->count();
        if ($enCours > 0) {
            $b[] = "{$enCours} commande(s) en cours contiennent ses produits : livrez-les ou annulez-les d’abord.";
        }
        if ((float) $f->solde_portefeuille > 0) {
            $b[] = 'Il reste '.number_format((float) $f->solde_portefeuille, 0, ',', ' ').' F à lui verser sur son portefeuille.';
        }
        $dettes = (float) StockDetteFournisseur::where('fournisseur_id', $f->user_id)->whereNull('payee_le')->sum('montant');
        if ($dettes > 0) {
            $b[] = 'Il reste '.number_format($dettes, 0, ',', ' ').' F de dettes du stock à lui régler.';
        }
        $commissions = (float) AchatExterne::where('fournisseur_id', $f->user_id)->where('statut', STATUT_ACHAT_EXTERNE_EN_ATTENTE)->sum('commission_due');
        if ($commissions > 0) {
            $b[] = 'Il doit encore '.number_format($commissions, 0, ',', ' ').' F de commissions sur ses ventes externes.';
        }
        $unites = StockUnite::where('fournisseur_id', $f->user_id)->whereIn('statut', StockConst::U_EN_GARDE)->count();
        if ($unites > 0) {
            $b[] = "{$unites} de ses appareils sont encore dans le stock d’Ordi’Space : restituez-les d’abord.";
        }

        return $b;
    }

    /**
     * @param  bool  $compteTest  Compte de test : efface aussi les commandes contenant ses produits,
     *                            son argent (portefeuille, ventes externes, dettes) et son stock.
     */
    public static function supprimer(Fournisseur $f, User $admin, bool $compteTest = false): array
    {
        return DB::transaction(function () use ($f, $admin, $compteTest) {
            $f = Fournisseur::whereKey($f->user_id)->lockForUpdate()->firstOrFail();
            $ids = self::produitIds($f);
            if ($blocages = self::blocages($f, $ids, $compteTest)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['fournisseur' => $blocages]);
            }
            $commandesEffacees = $compteTest ? self::purgerCompteTest($f, $ids) : 0;
            $vendus = self::produitsVendus($ids);
            $user = User::findOrFail($f->user_id);
            $nom = $f->nom_entreprise;
            $fichiers = [];

            // Entrées de stock jamais validées : sans effet sur le stock ni la comptabilité.
            $entrees = StockEntree::where('fournisseur_id', $f->user_id)->whereIn('statut', ['brouillon', 'a_valider', 'refusee'])->pluck('id');
            StockLigneEntree::whereIn('entree_id', $entrees)->delete();
            StockEntree::whereIn('id', $entrees)->delete();

            // Produits déjà vendus : retirés de la plateforme, gardés pour l'historique des commandes.
            foreach (Produit::withTrashed()->whereIn('id', $vendus)->get() as $p) {
                DB::table('lignes_panier')->where('produit_id', $p->id)->delete();
                DB::table('commercial_produit')->where('produit_id', $p->id)->delete();
                DB::table('offres_partenaire')->where('produit_id', $p->id)->update(['actif' => false]);
                DB::table('messages')->where('produit_id', $p->id)->delete();
                DB::table('consultations_negociations_prix')->where('produit_id', $p->id)->delete();
                $p->forceFill(['est_booste' => false])->saveQuietly();
                if (! $p->trashed()) {
                    $p->delete();
                }
            }

            // Produits jamais vendus : effacés (photos, barèmes, discussions… en cascade).
            foreach (Produit::withTrashed()->with('images')->whereIn('id', array_diff($ids, $vendus))->get() as $p) {
                foreach ($p->images as $image) {
                    $fichiers[] = $image->cheminStockage();
                }
                self::detacherFicheStock($p->id);
                $p->forceDelete();
            }

            // Compte : ce qui bloquerait la suppression de l'utilisateur.
            DB::table('reclamations')->where('user_id', $user->id)->delete();
            DB::table('messages_partenaire')->where('auteur_id', $user->id)->delete();
            DB::table('personal_access_tokens')->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id)->delete();
            $user->syncRoles([]);
            $user->syncPermissions([]);
            if ($photo = $user->getRawOriginal('photo')) {
                $fichiers[] = $photo;
            }

            $user->delete(); // fiche entreprise, notifications, messages, consultations… en cascade

            JournalAudit::enregistrer(
                $admin->id,
                ACTION_FOURNISSEUR_SUPPRIME,
                'fournisseur',
                "Fournisseur « {$nom} » (compte #{$f->user_id}) supprimé définitivement".($compteTest ? " (compte de test : {$commandesEffacees} commande(s), argent et stock effacés)" : '').' : '.count(array_diff($ids, $vendus)).' produit(s) supprimé(s), '.count($vendus).' retiré(s) (déjà vendus).',
                acteurId: $admin->id,
                donnees: ['fournisseur_id' => $f->user_id, 'nom' => $nom, 'compte_test' => $compteTest, 'commandes_effacees' => $commandesEffacees, 'produits_supprimes' => array_values(array_diff($ids, $vendus)), 'produits_retires' => $vendus],
            );

            DB::afterCommit(function () use ($fichiers) {
                foreach (array_filter($fichiers) as $chemin) {
                    rescue(fn () => Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($chemin), report: false);
                }
            });

            return ['produits_supprimes' => count(array_diff($ids, $vendus)), 'produits_retires' => count($vendus), 'commandes_effacees' => $commandesEffacees];
        });
    }

    /** Compte de test : commandes, argent et stock du fournisseur effacés. Retourne le nombre de commandes effacées. */
    private static function purgerCompteTest(Fournisseur $f, array $ids): int
    {
        $commandes = Commande::withoutGlobalScopes()->whereHas('lignes', fn ($q) => $q->whereIn('produit_id', $ids))->get();
        $commandeIds = $commandes->pluck('id');

        // Traces du stock liées à ces commandes ; les unités d'autres propriétaires réservées sont libérées.
        StockColis::whereIn('commande_id', $commandeIds)->delete();
        StockSortie::whereIn('commande_id', $commandeIds)->delete();
        StockSousTraitance::whereIn('commande_id', $commandeIds)->delete();
        StockUnite::whereIn('commande_id', $commandeIds)->where('statut', StockConst::U_RESERVE)
            ->where(fn ($q) => $q->whereNull('fournisseur_id')->orWhere('fournisseur_id', '!=', $f->user_id))
            ->update(['statut' => StockConst::U_EN_STOCK, 'commande_id' => null]);
        $commandes->each(fn (Commande $c) => $c->effacerDefinitivement());

        // Argent : portefeuille, ventes externes, dettes du stock.
        TransactionPortefeuilleFournisseur::where('fournisseur_id', $f->user_id)->delete();
        AchatExterne::where('fournisseur_id', $f->user_id)->delete();
        StockDetteFournisseur::where('fournisseur_id', $f->user_id)->delete();

        // Stock : ses appareils et tout leur historique, ses entrées, ses sous-traitances.
        $unites = StockUnite::where('fournisseur_id', $f->user_id)->pluck('id');
        StockMouvement::whereIn('stock_unite_id', $unites)->delete();
        StockTransfertUnite::whereIn('stock_unite_id', $unites)->delete();
        StockRetourClient::whereIn('stock_unite_id', $unites)->delete();
        StockDetteFournisseur::whereIn('stock_unite_id', $unites)->delete();
        StockColis::where(fn ($q) => $q->whereIn('stock_unite_id', $unites)->orWhere('fournisseur_id', $f->user_id))->delete();
        StockUnite::whereIn('id', $unites)->delete();
        StockSousTraitance::where('fournisseur_id', $f->user_id)->delete();
        StockLigneEntree::whereIn('entree_id', StockEntree::where('fournisseur_id', $f->user_id)->pluck('id'))->delete();
        StockEntree::where('fournisseur_id', $f->user_id)->delete();
        $f->forceFill(['solde_portefeuille' => 0])->save();

        return $commandes->count();
    }

    /** @return list<int> */
    private static function produitIds(Fournisseur $f): array
    {
        return Produit::withTrashed()->where('fournisseur_id', $f->user_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    /** Produits présents dans une vente (client, partenaire, stock partenaire) : on ne peut pas les effacer. @return list<int> */
    private static function produitsVendus(array $ids): array
    {
        if (! $ids) {
            return [];
        }
        $vendus = collect();
        foreach (['lignes_commande', 'lignes_commande_partenaire', 'lignes_approvisionnement_partenaire', 'mouvements_stock_partenaire'] as $table) {
            $vendus = $vendus->merge(DB::table($table)->whereIn('produit_id', $ids)->distinct()->pluck('produit_id'));
        }

        return $vendus->map(fn ($id) => (int) $id)->unique()->values()->all();
    }

    /** Fiche stock d'un produit effacé : supprimée si elle n'a aucun historique, sinon détachée. */
    private static function detacherFicheStock(int $produitId): void
    {
        foreach (StockProduit::where('produit_id', $produitId)->get() as $fiche) {
            $historique = StockUnite::where('stock_produit_id', $fiche->id)->exists()
                || StockColis::where('stock_produit_id', $fiche->id)->exists()
                || StockLigneEntree::where('stock_produit_id', $fiche->id)->exists()
                || StockMouvement::where('stock_produit_id', $fiche->id)->exists()
                || StockSousTraitance::where('stock_produit_id', $fiche->id)->exists();
            $historique ? $fiche->update(['produit_id' => null]) : $fiche->delete();
        }
    }
}
