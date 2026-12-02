<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Demande de retrait du Recruteur — débitée du solde instantané seulement à
 * la validation par l'Admin (même logique que Daymond).
 */
class RecruteurWithdrawalRequest extends Model
{
    protected $fillable = ['recruteur_id', 'amount', 'method', 'details', 'reference', 'status', 'remarque', 'admin_id'];

    protected $casts = ['amount' => 'integer'];

    public function recruteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recruteur_id');
    }

    public function admin(): BelongsTo
    {
        return $this->belongsTo(User::class, 'admin_id');
    }

    public function toApi(bool $avecAdmin = false): array
    {
        $donnees = [
            'id' => $this->id,
            'amount' => $this->amount,
            'method' => $this->method,
            'details' => $this->details,
            'reference' => $this->reference,
            'status' => $this->status,
            'remarque' => $this->remarque,
            'date' => $this->created_at?->format('d/m/Y H:i'),
        ];

        if (! $avecAdmin) {
            return $donnees;
        }

        $recruteur = $this->recruteur;

        return $donnees + [
            'agent' => $recruteur ? [
                'id' => $recruteur->id,
                'name' => $recruteur->nomComplet(),
                'phone' => $recruteur->telephone,
                'email' => $recruteur->email,
                'city' => $recruteur->profilRecruteur?->ville,
            ] : null,
            'admin' => $this->admin ? [
                'id' => $this->admin->id,
                'first_name' => $this->admin->prenom,
                'last_name' => $this->admin->nom,
            ] : null,
        ];
    }
}
