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
class StockSortie extends Model
{
    protected $table = 'stock_sorties';

    protected $fillable = ['commande_id','lieu_id','statut','controles','sortie_sans_scan','motif_changement_lieu','livreur_id','frais_client','cout_livreur','motif_echec','cout_course_echec','retour_confirme','prete_par','remise_par','reservee_le','prete_le','remise_le','cloturee_le'];

    protected function casts(): array
    {
        return ['controles' => 'array', 'sortie_sans_scan' => 'boolean', 'retour_confirme' => 'boolean', 'frais_client' => 'float', 'cout_livreur' => 'float', 'cout_course_echec' => 'float', 'reservee_le' => 'datetime', 'prete_le' => 'datetime', 'remise_le' => 'datetime', 'cloturee_le' => 'datetime'];
    }

    public function commande(): BelongsTo
    {
        return $this->belongsTo(Commande::class, 'commande_id');
    }

    public function lieu(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_id');
    }

    public function unites(): HasMany
    {
        return $this->hasMany(StockUnite::class, 'commande_id', 'commande_id');
    }

    public function livreur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'livreur_id');
    }
}
