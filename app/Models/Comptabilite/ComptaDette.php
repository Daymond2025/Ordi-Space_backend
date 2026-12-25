<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ComptaDette extends Model
{
    use SoftDeletes;

    protected $table = 'compta_dettes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['montant' => 'float', 'date_dette' => 'date', 'echeance' => 'date'];
    }

    public function reglements()
    {
        return $this->hasMany(ComptaOperation::class, 'dette_id');
    }
}
