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
class StockRetourClient extends Model
{
    protected $table = 'stock_retours_clients';

    protected $fillable = ['commande_id','stock_unite_id','motif','etat_constate','photo','decision','montant_rembourse','lieu_id','fait_par'];

    protected function casts(): array
    {
        return ['montant_rembourse' => 'float'];
    }

    public function unite(): BelongsTo
    {
        return $this->belongsTo(StockUnite::class, 'stock_unite_id');
    }
}
