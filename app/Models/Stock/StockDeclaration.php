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
class StockDeclaration extends Model
{
    protected $table = 'stock_declarations';

    protected $fillable = ['numero','type','lieu_id','stock_produit_id','unites','quantite','prix_achat','numero_serie','motif','photo','valeur','statut','motif_refus','inventaire_id','transfert_id','declare_par','valide_par','validee_le'];

    protected function casts(): array
    {
        return ['unites' => 'array', 'quantite' => 'integer', 'prix_achat' => 'float', 'valeur' => 'float', 'validee_le' => 'datetime'];
    }

    public function lieu(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_id');
    }

    public function stockProduit(): BelongsTo
    {
        return $this->belongsTo(StockProduit::class, 'stock_produit_id');
    }

    public function declarePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'declare_par');
    }

    public function validePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'valide_par');
    }
}
