<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ComptaInvestissement extends Model
{
    use SoftDeletes;

    protected $table = 'compta_investissements';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['montant' => 'float', 'montant_perdu' => 'float', 'termine' => 'boolean', 'date_investissement' => 'date', 'date_retour_prevue' => 'date'];
    }

    public function stockProduit()
    {
        return $this->belongsTo(\App\Models\Stock\StockProduit::class, 'stock_produit_id');
    }

    public function retours()
    {
        return $this->hasMany(ComptaOperation::class, 'investissement_id')->where('nature', 'retour');
    }
}
