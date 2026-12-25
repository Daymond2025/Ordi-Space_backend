<?php

namespace App\Models\Comptabilite;

use Illuminate\Database\Eloquent\Model;

class CommandeFrais extends Model
{

    protected $table = 'commande_frais';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['bonus' => 'array', 'livraison_client' => 'float', 'cout_livreur' => 'float', 'commission_relais' => 'float', 'frais_mobile_money' => 'float', 'carton' => 'float', 'montant_plus' => 'float', 'perte_annulation' => 'float'];
    }

    public function coutBonus(): float
    {
        return round(collect($this->bonus ?? [])->sum(fn ($b) => (float) ($b['cout'] ?? 0)), 2);
    }
}
