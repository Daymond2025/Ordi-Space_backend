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
class StockLieu extends Model
{
    protected $table = 'stock_lieux';

    protected $fillable = ['nom','type','localite_id','commune','adresse','latitude','longitude','responsable_id','telephone','commission_type','commission_valeur','statut'];

    protected function casts(): array
    {
        return ['latitude' => 'float', 'longitude' => 'float', 'commission_valeur' => 'float'];
    }

    public function responsable(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsable_id');
    }

    public function inventaires(): HasMany
    {
        return $this->hasMany(StockInventaire::class, 'lieu_id');
    }

    public function estPointRelais(): bool
    {
        return $this->type === StockConst::LIEU_POINT_RELAIS;
    }

    /** Commission du point relais pour un article vendu à ce prix (null si non renseignée). */
    public function commissionPour(float $prixVente): ?float
    {
        if (! $this->estPointRelais()) {
            return 0.0;
        }
        if ($this->commission_valeur === null || ! $this->commission_type) {
            return null;
        }

        return $this->commission_type === 'pourcentage'
            ? round($prixVente * $this->commission_valeur / 100, 2)
            : (float) $this->commission_valeur;
    }
}
