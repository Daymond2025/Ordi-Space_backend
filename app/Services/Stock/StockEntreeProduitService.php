<?php

namespace App\Services\Stock;

use App\Models\Produit;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockProduit;
use App\Models\User;
use App\Services\NotificationAdminService;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Création d'un produit Ordi'Space (sans fournisseur au catalogue) par l'admin :
 * le prix d'achat, le fournisseur d'achat, le lieu et la quantité génèrent
 * l'entrée de stock « achat-vente » de la fiche créée automatiquement.
 *
 * - Bon de livraison joint et numéros de série complets → entrée envoyée au DG.
 *   Si l'auteur est lui-même le DG, elle est validée et publiée aussitôt.
 * - Sinon → brouillon, à compléter par la gestionnaire dans le module Stock.
 *
 * La quantité au catalogue est mémorisée sur la fiche (quantite_catalogue_reprise) :
 * les unités publiées l'identifient au lieu de s'y ajouter (pas de double comptage).
 * À la validation, la dette d'achat envers le fournisseur est créée (Dettes du stock).
 */
class StockEntreeProduitService
{
    public const DISQUE_PRIVE = 'local';

    /** @param array{fournisseur_id:int, lieu_id:int, frais_approche?:float|null, reference_bon?:string|null, numeros_serie?:array<int, string|null>} $data */
    public static function creer(Produit $produit, array $data, ?UploadedFile $bon, User $user): StockEntree
    {
        $droits = StockDroits::pour($user);
        $accesStock = $user->administrateur?->peutAccederEspace('stock') ?? false;
        if (! $accesStock || ! ($droits->estDG() || $droits->estGestionnaire())) {
            self::erreur('entree_stock', 'Seuls le DG et la gestionnaire de stock saisissent une entrée de stock.');
        }
        if ($produit->fournisseur_id) {
            self::erreur('entree_stock', 'L’entrée de stock à la création concerne les produits d’Ordi’Space (sans fournisseur au catalogue).');
        }
        if ($produit->type_livraison === TYPE_LIVRAISON_NUMERIQUE) {
            self::erreur('entree_stock', 'Un produit numérique n’a pas de stock physique.');
        }
        $quantite = (int) $produit->quantite_stock;
        if ($quantite < 1) {
            self::erreur('quantite_stock', 'Indiquez la quantité reçue (au moins 1) pour créer l’entrée de stock.');
        }
        if ((float) $produit->prix <= 0) {
            self::erreur('prix', 'Le prix d’achat doit être supérieur à 0 pour créer l’entrée de stock.');
        }

        $fiche = StockRepriseService::ficheAutomatique($produit->id, $user->id)
            ?? StockProduit::where('produit_id', $produit->id)->firstOrFail();

        $prixAchat = (float) $produit->prix;
        $prixVente = (float) ($produit->prix_vente ?: $produit->prix);
        $frais = (float) ($data['frais_approche'] ?? 0);
        $numeros = array_values($data['numeros_serie'] ?? []);

        $entree = StockEntree::create([
            'fournisseur_id' => $data['fournisseur_id'],
            'type_transaction' => StockConst::ACHAT_VENTE,
            'lieu_id' => $data['lieu_id'],
            'produit_catalogue_id' => $produit->id,
            'date_reception' => now()->toDateString(),
            'reference_bon' => $data['reference_bon'] ?? null,
            'bon_livraison' => $bon?->store('stock/bons', self::DISQUE_PRIVE),
            'statut' => 'brouillon',
            'saisi_par' => $user->id,
        ]);

        $seriesCompletes = self::creerLignes($entree, $fiche, $quantite, $prixAchat, $prixVente, $frais, $numeros);

        if ($entree->bon_livraison && $seriesCompletes) {
            $entree->load('lignes.stockProduit');
            StockService::verifierNumeros($entree);
            $entree->update([
                'statut' => 'a_valider',
                'numero' => StockService::numero('ENT', StockEntree::class),
                'envoyee_le' => now(),
            ]);
            // Le DG qui crée le produit valide lui-même (sauf vente à perte : confirmation dans le module Stock).
            if ($droits->estDG() && $prixVente >= $prixAchat) {
                StockService::validerEntree($entree, $user);
                self::publierApresValidation($entree->refresh(), $user);
            }
        }

        return $entree->refresh();
    }

    /**
     * Produit fournisseur publié en dépôt-vente : prépare l'entrée « dépôt-vente »
     * (brouillon, numéros déclarés par le fournisseur, lieu de dépôt choisi) que la
     * gestionnaire contrôle à la réception puis envoie au DG. Tant qu'elle n'y a pas
     * touché, elle suit les modifications du fournisseur ; repassé en sous-traitance,
     * le brouillon est retiré. Aucune dette à la validation : le fournisseur est payé
     * à la vente, par son portefeuille.
     */
    public static function synchroniserDepotFournisseur(int $produitId): ?StockEntree
    {
        return DB::transaction(function () use ($produitId) {
            $p = Produit::lockForUpdate()->find($produitId);
            $fiche = $p ? StockProduit::where('produit_id', $p->id)->first() : null;
            if (! $p || ! $p->fournisseur_id || ! $fiche) {
                return null;
            }
            $existante = StockEntree::where('produit_catalogue_id', $p->id)->where('type_transaction', StockConst::DEPOT_VENTE)->latest('id')->first();
            $intacte = $existante && $existante->statut === 'brouillon' && $existante->saisi_par === null;
            $enDepot = $p->mode_vente === MODE_VENTE_DEPOT && StockRepriseService::eligible($p) && (int) $p->quantite_stock >= 1;

            if (! $enDepot) {
                if ($intacte) {
                    $existante->lignes()->delete();
                    $existante->delete();
                }

                return null;
            }
            if ($existante && ! $intacte) {
                return $existante; // déjà prise en main par la gestionnaire : on n'y touche plus
            }

            $entree = $existante ?? new StockEntree(['statut' => 'brouillon', 'type_transaction' => StockConst::DEPOT_VENTE, 'produit_catalogue_id' => $p->id]);
            $entree->fill([
                'fournisseur_id' => $p->fournisseur_id,
                'lieu_id' => $p->lieu_depot_id,
                'date_reception' => now()->toDateString(),
            ])->save();

            $entree->lignes()->delete();
            self::creerLignes($entree, $fiche, (int) $p->quantite_stock, (float) $p->prix, (float) ($p->prix_vente ?: $p->prix), 0.0, $p->numeros_serie_depot ?? []);

            if (! $existante) {
                $nom = $p->nom_produit;
                DB::afterCommit(fn () => rescue(fn () => NotificationAdminService::notifierTousLesAdmins(
                    'depot_vente_a_receptionner',
                    'Dépôt-vente à réceptionner',
                    "« {$nom} » : {$p->quantite_stock} appareil(s) à réceptionner en dépôt-vente. Contrôlez-les dans Stock › Entrées (brouillon)."
                ), report: false));
            }

            return $entree->refresh();
        });
    }

    /** Un appareil suivi = une ligne avec son numéro ; sinon une ligne avec la quantité. Retourne vrai si tous les numéros sont fournis. */
    private static function creerLignes(StockEntree $entree, StockProduit $fiche, int $quantite, float $prixAchat, float $prixVente, float $frais, array $numeros): bool
    {
        $numeros = array_values($numeros);
        if (! $fiche->suivi_serie) {
            $entree->lignes()->create([
                'stock_produit_id' => $fiche->id, 'quantite' => $quantite,
                'prix_achat' => $prixAchat, 'prix_vente' => $prixVente, 'frais_approche' => $frais,
            ]);

            return true;
        }
        $complets = true;
        for ($i = 0; $i < $quantite; $i++) {
            $numero = StockConst::normaliserCode((string) ($numeros[$i] ?? '')) ?: null;
            $complets = $complets && $numero !== null;
            $entree->lignes()->create([
                'stock_produit_id' => $fiche->id, 'numero_serie_fabricant' => $numero, 'quantite' => 1,
                'prix_achat' => $prixAchat, 'prix_vente' => $prixVente, 'frais_approche' => $frais,
            ]);
        }

        return $complets;
    }

    /** Entrée issue de la création d'un produit : ses unités validées sont publiées sur ce produit. */
    public static function publierApresValidation(StockEntree $entree, User $user): void
    {
        if (! $entree->produit_catalogue_id || $entree->statut !== 'validee') {
            return;
        }
        $fiche = StockProduit::where('produit_id', $entree->produit_catalogue_id)->first();
        if ($fiche) {
            StockService::publier($fiche, $fiche->catalogues ?: ['commerciaux', 'livreurs', 'client', 'site'], $user);
        }
    }

    private static function erreur(string $champ, string $message): never
    {
        throw ValidationException::withMessages([$champ => [$message]]);
    }
}
