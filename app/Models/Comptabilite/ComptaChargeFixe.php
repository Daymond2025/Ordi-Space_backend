<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ComptaChargeFixe extends Model
{
    use SoftDeletes;

    protected $table = 'compta_charges_fixes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['montant' => 'float', 'salaire' => 'boolean', 'debut' => 'date', 'fin' => 'date'];
    }
}
