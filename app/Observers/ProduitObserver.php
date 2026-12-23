<?php

namespace App\Observers;

use App\Models\Produit;
use App\Services\NotificationService as N;
use App\Services\Stock\StockRepriseService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * - Fournisseur : son produit vient d'être validé ou refusé par la coordination.
 * - Module stock : un produit physique qui devient publié reçoit sa fiche stock.
 */
class ProduitObserver
{
    public function created(Produit $produit): void
    {
        $this->ficheStockSiPublie($produit);
    }

    public function updated(Produit $produit): void
    {
        if ($produit->wasChanged(['statut_produit', 'type_livraison'])) {
            $this->ficheStockSiPublie($produit);
        }

        if (! $produit->wasChanged('statut_produit')) {
            return;
        }

        $fournisseurId = $produit->getRawOriginal('fournisseur_id');
        if (! $fournisseurId) {
            return;
        }

        [$type, $titre, $contenu] = match ($produit->statut_produit) {
            STATUT_PRODUIT_VALIDE => ['produit_valide', 'Produit validé', "Votre produit « {$produit->nom_produit} » est publié."],
            STATUT_PRODUIT_REJETE => ['produit_refuse', 'Produit refusé', "Votre produit « {$produit->nom_produit} » a été refusé. Consultez le motif et corrigez-le."],
            default => [null, null, null],
        };

        if ($type === null) {
            return;
        }

        $id = $produit->id;
        DB::afterCommit(fn () => N::sansEchec(fn () => N::notifier((int) $fournisseurId, $type, $titre, $contenu, "/produits/{$id}")));
    }

    /**
     * Après validation en base : la publication depuis le stock crée le produit
     * puis le relie à sa fiche dans la même transaction — la fiche existe alors
     * déjà et rien n'est recréé. Ne fait jamais échouer l'enregistrement du produit.
     */
    private function ficheStockSiPublie(Produit $produit): void
    {
        if (! StockRepriseService::eligible($produit)) {
            return;
        }

        $id = $produit->id;
        $auteur = auth()->id();
        DB::afterCommit(function () use ($id, $auteur) {
            try {
                StockRepriseService::ficheAutomatique($id, $auteur);
            } catch (\Throwable $e) {
                Log::warning('Fiche stock automatique non créée', ['produit_id' => $id, 'erreur' => $e->getMessage()]);
            }
        });
    }
}
