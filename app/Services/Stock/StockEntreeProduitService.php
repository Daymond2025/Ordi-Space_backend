<?php

namespace App\Services\Stock;

use App\Models\Produit;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockProduit;
use App\Models\User;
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

        $seriesCompletes = true;
        if ($fiche->suivi_serie) {
            // Un appareil suivi = une ligne, identifiée par son numéro de série.
            for ($i = 0; $i < $quantite; $i++) {
                $numero = StockConst::normaliserCode((string) ($numeros[$i] ?? '')) ?: null;
                $seriesCompletes = $seriesCompletes && $numero !== null;
                $entree->lignes()->create([
                    'stock_produit_id' => $fiche->id,
                    'numero_serie_fabricant' => $numero,
                    'quantite' => 1,
                    'prix_achat' => $prixAchat,
                    'prix_vente' => $prixVente,
                    'frais_approche' => $frais,
                ]);
            }
        } else {
            $entree->lignes()->create([
                'stock_produit_id' => $fiche->id,
                'quantite' => $quantite,
                'prix_achat' => $prixAchat,
                'prix_vente' => $prixVente,
                'frais_approche' => $frais,
            ]);
        }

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
