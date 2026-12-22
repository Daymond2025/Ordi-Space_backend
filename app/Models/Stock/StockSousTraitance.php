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
class StockSousTraitance extends Model
{
    protected $table = 'stock_sous_traitances';

    protected $fillable = ['commande_id','stock_produit_id','fournisseur_id','quantite','prix_vente','prix_fournisseur','statut','envoyee_le','acceptee_le','livree_le','numero_serie','frais_livraison','frais_payes_par','motif'];

    protected function casts(): array
    {
        return ['prix_vente' => 'float', 'prix_fournisseur' => 'float', 'frais_livraison' => 'float', 'quantite' => 'integer', 'envoyee_le' => 'datetime', 'acceptee_le' => 'datetime', 'livree_le' => 'datetime'];
    }

    public function commande(): BelongsTo
    {
        return $this->belongsTo(Commande::class, 'commande_id');
    }

    public function stockProduit(): BelongsTo
    {
        return $this->belongsTo(StockProduit::class, 'stock_produit_id');
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class, 'fournisseur_id', 'user_id');
    }
}
