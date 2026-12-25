<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ComptaObjectif extends Model
{
    use SoftDeletes;

    protected $table = 'compta_objectifs';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['montant' => 'float', 'debut' => 'date', 'mois' => 'integer'];
    }
}
