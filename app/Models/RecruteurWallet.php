<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * Portefeuille du Recruteur : solde instantané (commissions par commerce,
 * retirable), solde hebdomadaire (paie du samedi) et total gagné.
 */
class RecruteurWallet extends Model
{
    protected $fillable = ['recruteur_id', 'instant_balance', 'weekly_balance', 'total_earned'];

    protected $casts = [
        'instant_balance' => 'integer',
        'weekly_balance' => 'integer',
        'total_earned' => 'integer',
    ];

    public static function pour(int $recruteurId): self
    {
        return self::firstOrCreate(
            ['recruteur_id' => $recruteurId],
            ['instant_balance' => 0, 'weekly_balance' => 0, 'total_earned' => 0]
        );
    }

    public function recruteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recruteur_id');
    }

    public function transactions(): HasMany
    {
        return $this->hasMany(RecruteurWalletTransaction::class, 'recruteur_wallet_id');
    }

    public function creditInstant(int $amount, string $description = ''): void
    {
        $this->increment('instant_balance', $amount);
        $this->increment('total_earned', $amount);

        $this->transactions()->create([
            'type' => 'instant_commission',
            'amount' => $amount,
            'description' => $description,
            'status' => 'paid',
        ]);
    }

    public function creditWeekly(int $amount, string $weekRef): void
    {
        $this->increment('weekly_balance', $amount);
        $this->increment('total_earned', $amount);

        $this->transactions()->create([
            'type' => 'weekly_payment',
            'amount' => $amount,
            'description' => "Paiement hebdomadaire $weekRef",
            'week_ref' => $weekRef,
            'status' => 'paid',
        ]);
    }

    public function debitInstant(int $amount, string $description = ''): bool
    {
        if ($this->instant_balance < $amount) {
            return false;
        }

        $this->decrement('instant_balance', $amount);

        $this->transactions()->create([
            'type' => 'withdrawal',
            'amount' => -$amount,
            'description' => $description,
            'status' => 'processed',
        ]);

        return true;
    }
}
