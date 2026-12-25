<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;

class ComptaCompte extends Model
{

    protected $table = 'compta_comptes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['actif' => 'boolean'];
    }
}
