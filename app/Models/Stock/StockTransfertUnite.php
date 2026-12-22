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
class StockTransfertUnite extends Model
{
    protected $table = 'stock_transfert_unites';

    protected $fillable = ['transfert_id','stock_unite_id','etat_reception','motif_ecart','photo_ecart'];

    protected function casts(): array
    {
        return [];
    }

    public $timestamps = false;

    public function unite(): BelongsTo
    {
        return $this->belongsTo(StockUnite::class, 'stock_unite_id');
    }
}
