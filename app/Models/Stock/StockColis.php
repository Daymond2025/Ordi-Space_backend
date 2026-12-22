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
class StockColis extends Model
{
    protected $table = 'stock_colis';

    protected $fillable = ['commande_id','stock_unite_id','sous_traitance_id','stock_produit_id','circuit','type_transaction','fournisseur_id','commercial_id','lieu_sortie_id','livreur_id','prix_vente','prix_achat','commission_commercial','commission_point_relais','surcout_livraison','couts_anterieurs','marge_reelle','date_livraison','origine'];

    protected function casts(): array
    {
        return ['prix_vente' => 'float', 'prix_achat' => 'float', 'commission_commercial' => 'float', 'commission_point_relais' => 'float', 'surcout_livraison' => 'float', 'couts_anterieurs' => 'float', 'marge_reelle' => 'float', 'date_livraison' => 'datetime'];
    }

    public function stockProduit(): BelongsTo
    {
        return $this->belongsTo(StockProduit::class, 'stock_produit_id');
    }

    public function unite(): BelongsTo
    {
        return $this->belongsTo(StockUnite::class, 'stock_unite_id');
    }

    public function lieuSortie(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_sortie_id');
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class, 'fournisseur_id', 'user_id');
    }

    public function commercial(): BelongsTo
    {
        return $this->belongsTo(User::class, 'commercial_id');
    }

    public function livreur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'livreur_id');
    }
}
