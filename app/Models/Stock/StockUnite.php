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
class StockUnite extends Model
{
    protected $table = 'stock_unites';

    protected $fillable = ['stock_produit_id','ligne_entree_id','entree_id','fournisseur_id','type_transaction','numero_serie_fabricant','numero_revendeur','photo_etiquette','prix_achat','prix_vente','frais_approche','couts_anterieurs','statut','lieu_id','publie','commande_id','livreur_id','date_entree','date_vente','fin_garantie'];

    protected function casts(): array
    {
        return ['prix_achat' => 'float', 'prix_vente' => 'float', 'frais_approche' => 'float', 'couts_anterieurs' => 'float', 'publie' => 'boolean', 'date_entree' => 'datetime', 'date_vente' => 'datetime', 'fin_garantie' => 'date'];
    }

    public function stockProduit(): BelongsTo
    {
        return $this->belongsTo(StockProduit::class, 'stock_produit_id');
    }

    public function lieu(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_id');
    }

    public function entree(): BelongsTo
    {
        return $this->belongsTo(StockEntree::class, 'entree_id');
    }

    public function fournisseur(): BelongsTo
    {
        return $this->belongsTo(Fournisseur::class, 'fournisseur_id', 'user_id');
    }

    public function mouvements(): HasMany
    {
        return $this->hasMany(StockMouvement::class, 'stock_unite_id');
    }

    /** Identifiant lisible : n° fabricant, sinon n° revendeur, sinon « U-12 ». */
    public function getIdentifiantAttribute(): string
    {
        return $this->numero_serie_fabricant ?: ($this->numero_revendeur ?: 'U-'.$this->id);
    }

    /** L'unité correspond-elle au code scanné (n° fabricant ou n° revendeur, casse et espaces ignorés) ? */
    public function correspondA(string $code): bool
    {
        $n = StockConst::normaliserCode($code);

        return $n !== '' && in_array($n, array_filter([
            StockConst::normaliserCode($this->numero_serie_fabricant),
            StockConst::normaliserCode($this->numero_revendeur),
        ]), true);
    }
}
