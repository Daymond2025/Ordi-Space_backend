<?php

namespace App\Models\Stock;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/**
 * Journal des mouvements de stock : rien ne s'efface. Une ligne créée ne peut
 * plus être modifiée ni supprimée — une erreur se corrige par un nouveau
 * mouvement (déclaration de correction validée par le DG).
 */
class StockMouvement extends Model
{
    protected $table = 'stock_mouvements';

    public const UPDATED_AT = null;

    protected $fillable = [
        'type', 'stock_produit_id', 'stock_unite_id', 'quantite', 'lieu_depart_id', 'lieu_arrivee_id',
        'valeur', 'commande_id', 'reference', 'motif', 'fait_par', 'valide_par',
    ];

    protected function casts(): array
    {
        return ['valeur' => 'float', 'quantite' => 'integer', 'created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Un mouvement de stock ne peut pas être modifié.'));
        static::deleting(fn () => throw new LogicException('Un mouvement de stock ne peut pas être supprimé.'));
    }

    public function stockProduit(): BelongsTo
    {
        return $this->belongsTo(StockProduit::class, 'stock_produit_id');
    }

    public function unite(): BelongsTo
    {
        return $this->belongsTo(StockUnite::class, 'stock_unite_id');
    }

    public function lieuDepart(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_depart_id');
    }

    public function lieuArrivee(): BelongsTo
    {
        return $this->belongsTo(StockLieu::class, 'lieu_arrivee_id');
    }

    public function faitPar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'fait_par');
    }

    public function validePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'valide_par');
    }
}
