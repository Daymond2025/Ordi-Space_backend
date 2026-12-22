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
class StockTransfert extends Model
{
    protected $table = 'stock_transferts';

    protected $fillable = ['numero','lieu_depart_id','lieu_arrivee_id','motif','transporte_par','cout_transport','statut','cree_par','recu_par','recu_le'];

    protected function casts(): array
    {
        return ['cout_transport' => 'float', 'recu_le' => 'datetime'];
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(StockTransfertUnite::class, 'transfert_id');
    }

    public function lieuDepart(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_depart_id');
    }

    public function lieuArrivee(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_arrivee_id');
    }

    public function creePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par');
    }

    public function recuPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recu_par');
    }
}
