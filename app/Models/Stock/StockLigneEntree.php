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
class StockLigneEntree extends Model
{
    protected $table = 'stock_lignes_entree';

    protected $fillable = ['entree_id','stock_produit_id','numero_serie_fabricant','numero_revendeur','photo_etiquette','quantite','prix_achat','prix_vente','frais_approche'];

    protected function casts(): array
    {
        return ['prix_achat' => 'float', 'prix_vente' => 'float', 'frais_approche' => 'float', 'quantite' => 'integer'];
    }

    public function entree(): BelongsTo
    {
        return $this->belongsTo(StockEntree::class, 'entree_id');
    }

    public function stockProduit(): BelongsTo
    {
        return $this->belongsTo(StockProduit::class, 'stock_produit_id');
    }
}
