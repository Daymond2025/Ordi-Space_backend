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
class StockEntree extends Model
{
    protected $table = 'stock_entrees';

    protected $fillable = ['numero','fournisseur_id','type_transaction','lieu_id','produit_catalogue_id','date_reception','bon_livraison','reference_bon','statut','motif_refus','saisi_par','valide_par','envoyee_le','validee_le'];

    protected function casts(): array
    {
        return ['date_reception' => 'date', 'envoyee_le' => 'datetime', 'validee_le' => 'datetime'];
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(StockLigneEntree::class, 'entree_id');
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class, 'fournisseur_id', 'user_id');
    }

    public function lieu(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_id');
    }

    public function saisiPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'saisi_par');
    }

    public function validePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'valide_par');
    }
}
