<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Profil du Recruteur (ex-« agent terrain » Daymond) — le compte lui-même
 * est un User de type "recruteur" ; ici seulement sa ville d'activité.
 */
class Recruteur extends Model
{
    protected $fillable = ['user_id', 'ville'];

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
