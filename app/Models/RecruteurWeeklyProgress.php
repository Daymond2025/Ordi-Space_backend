<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Progression hebdomadaire du Recruteur (lundi → samedi) : commerces par
 * jour, total, et calcul de la paie du samedi (2 000 F par tranche de 15
 * commerces, 6 tranches max).
 */
class RecruteurWeeklyProgress extends Model
{
    protected $table = 'recruteur_weekly_progress';

    protected $fillable = [
        'recruteur_id', 'week_start', 'week_end', 'daily_counts',
        'total_commerces', 'status', 'paid_at', 'payment_amount',
    ];

    protected $casts = [
        'daily_counts' => 'array',
        'total_commerces' => 'integer',
        'payment_amount' => 'integer',
        'week_start' => 'date',
        'week_end' => 'date',
        'paid_at' => 'datetime',
    ];

    public function recruteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recruteur_id');
    }

    public function addCommerce(): void
    {
        $today = now()->toDateString();
        $counts = $this->daily_counts ?? [];
        $counts[$today] = ($counts[$today] ?? 0) + 1;

        $this->update([
            'daily_counts' => $counts,
            'total_commerces' => array_sum($counts),
        ]);
    }

    public function calculatePayment(): int
    {
        $validDays = min((int) floor($this->total_commerces / RECRUTEUR_DAILY_QUOTA), RECRUTEUR_WEEKLY_MAX_DAYS);

        return $validDays * RECRUTEUR_DAILY_RATE;
    }

    public function calculatePenalty(): int
    {
        return max(0, RECRUTEUR_WEEKLY_QUOTA - $this->total_commerces) * RECRUTEUR_PENALTY_PER_MISSING;
    }

    public function calculateFinalPayment(): int
    {
        return max(0, $this->calculatePayment() - $this->calculatePenalty());
    }

    public function getProgressPercentage(): float
    {
        return min(100, round(($this->total_commerces / RECRUTEUR_WEEKLY_QUOTA) * 100, 1));
    }

    public function getRemainingCommerces(): int
    {
        return max(0, RECRUTEUR_WEEKLY_QUOTA - $this->total_commerces);
    }

    public static function getOrCreateCurrent(int $recruteurId): self
    {
        $lundi = Carbon::now()->startOfWeek(Carbon::MONDAY);

        // whereDate : la colonne castée « date » peut être stockée avec l'heure (sqlite).
        return self::where('recruteur_id', $recruteurId)->whereDate('week_start', $lundi->toDateString())->first()
            ?? self::create([
                'recruteur_id' => $recruteurId,
                'week_start' => $lundi->toDateString(),
                'week_end' => $lundi->copy()->addDays(5)->toDateString(),
                'daily_counts' => [],
                'total_commerces' => 0,
                'status' => 'in_progress',
            ]);
    }
}
