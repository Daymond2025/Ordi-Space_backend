<?php

namespace App\Models\Stock;

use App\Models\Categorie;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\Produit;
use App\Models\User;
use App\Services\Stock\StockConst;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** Module Stock — voir la migration create_module_stock_tables. */
class StockDetteFournisseur extends Model
{
    protected $table = 'stock_dettes_fournisseurs';

    protected $fillable = ['fournisseur_id','origine','entree_id','stock_unite_id','commande_id','montant','statut','payee_le','mode_paiement','reference_paiement','payee_par'];

    protected function casts(): array
    {
        return ['montant' => 'float', 'payee_le' => 'datetime'];
    }

    /**
     * Dettes à régler depuis le module stock : les achats, et les ventes en
     * dépôt / sous-traitance dont la part n'a pas déjà été créditée au
     * portefeuille du fournisseur (produit du catalogue relié à ce fournisseur),
     * sinon elle serait payée deux fois.
     */
    public function scopeHorsPortefeuille(\Illuminate\Database\Eloquent\Builder $q): \Illuminate\Database\Eloquent\Builder
    {
        return $q->where(fn ($q) => $q->where('origine', 'achat')
            ->orWhereNull('commande_id')
            ->orWhereNotExists(fn ($s) => $s->selectRaw('1')->from('transactions_portefeuille_fournisseurs as tpf')
                ->whereColumn('tpf.commande_id', 'stock_dettes_fournisseurs.commande_id')
                ->whereColumn('tpf.fournisseur_id', 'stock_dettes_fournisseurs.fournisseur_id')
                ->where('tpf.type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)));
    }

    public function entree(): BelongsTo
    {
        return $this->belongsTo(StockEntree::class, 'entree_id');
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class, 'fournisseur_id', 'user_id');
    }
}
