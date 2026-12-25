<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;

class ComptaTrace extends Model
{
    public const UPDATED_AT = null;

    protected $table = 'compta_traces';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'ancien_montant' => 'float', 'nouveau_montant' => 'float', 'created_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }

    public static function noter(string $action, string $objet, ?int $objetId, string $libelle, ?float $ancien = null, ?float $nouveau = null, ?array $details = null): self
    {
        return self::create(['user_id' => auth()->id(), 'action' => $action, 'objet' => $objet, 'objet_id' => $objetId, 'libelle' => mb_substr($libelle, 0, 190), 'ancien_montant' => $ancien, 'nouveau_montant' => $nouveau, 'details' => $details]);
    }
}
