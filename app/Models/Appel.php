<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Appel interne (audio dans l'app) lancé depuis une discussion produit.
 * Voir AppelController pour le déroulé et la migration create_appels_tables.
 */
class Appel extends Model
{
    protected $table = 'appels';

    protected $fillable = [
        'appelant_id', 'appele_id', 'vers_coordination', 'produit_id', 'statut',
        'debut_at', 'fin_at', 'vu_appelant_at', 'vu_appele_at',
    ];

    protected function casts(): array
    {
        return [
            'vers_coordination' => 'boolean',
            'debut_at' => 'datetime',
            'fin_at' => 'datetime',
            'vu_appelant_at' => 'datetime',
            'vu_appele_at' => 'datetime',
        ];
    }

    public function appelant(): BelongsTo
    {
        return $this->belongsTo(User::class, 'appelant_id');
    }

    public function appele(): BelongsTo
    {
        return $this->belongsTo(User::class, 'appele_id');
    }

    public function produit(): BelongsTo
    {
        return $this->belongsTo(Produit::class, 'produit_id')->withTrashed();
    }

    public function signaux(): HasMany
    {
        return $this->hasMany(SignalAppel::class, 'appel_id');
    }

    public function estTermine(): bool
    {
        return ! in_array($this->statut, [STATUT_APPEL_SONNE, STATUT_APPEL_EN_COURS], true);
    }
}
