<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;

class ComptaVerification extends Model
{

    protected $table = 'compta_verifications';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['lignes' => 'array', 'total_compte' => 'float', 'attendu' => 'float', 'date_verification' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }
}
