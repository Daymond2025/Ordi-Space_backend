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
class StockInventaire extends Model
{
    protected $table = 'stock_inventaires';

    protected $fillable = ['lieu_id','statut','comptage','resultat','commence_par','termine_le','envoye_le'];

    protected function casts(): array
    {
        return ['comptage' => 'array', 'resultat' => 'array', 'termine_le' => 'datetime', 'envoye_le' => 'datetime'];
    }

    public function lieu(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_id');
    }

    public function commencePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'commence_par');
    }
}
