<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class ComptaOperation extends Model
{
    use SoftDeletes;

    protected $table = 'compta_operations';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['montant' => 'float', 'sens' => 'integer', 'deja_garde' => 'boolean', 'date_operation' => 'date'];
    }

    public function compte()
    {
        return $this->belongsTo(ComptaCompte::class, 'compte_id');
    }

    public function user()
    {
        return $this->belongsTo(\App\Models\User::class);
    }
}
