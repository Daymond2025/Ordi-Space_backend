<?php

namespace App\Console\Commands;

use App\Models\NotificationOrdispace;
use App\Models\RecruteurWallet;
use App\Models\RecruteurWeeklyProgress;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Paie hebdomadaire des Recruteurs (reprise de « agents:pay-weekly » Daymond),
 * planifiée le samedi à 15 h : 2 000 F par tranche de 15 commerces de la
 * semaine (6 tranches max), crédités sur le solde hebdomadaire.
 */
class PayerRecruteursSemaine extends Command
{
    protected $signature = 'recruteurs:payer-semaine';

    protected $description = 'Calcule et crédite la rémunération hebdomadaire des recruteurs (samedi 15 h).';

    public function handle(): int
    {
        $lundi = Carbon::now()->startOfWeek(Carbon::MONDAY);
        $semaine = $lundi->format('o').'-W'.$lundi->format('W');

        $progressions = RecruteurWeeklyProgress::whereDate('week_start', $lundi->toDateString())
            ->where('status', 'in_progress')
            ->where('total_commerces', '>', 0)
            ->get();

        $payes = 0;
        $ignores = 0;

        foreach ($progressions as $progress) {
            $montant = $progress->calculatePayment();

            if ($montant <= 0) {
                $progress->update(['status' => 'closed']);
                $ignores++;

                continue;
            }

            try {
                DB::transaction(function () use ($progress, $montant, $semaine) {
                    RecruteurWallet::pour($progress->recruteur_id)->creditWeekly($montant, $semaine);
                    $progress->update(['status' => 'paid', 'paid_at' => now(), 'payment_amount' => $montant]);
                });

                NotificationOrdispace::create([
                    'user_id' => $progress->recruteur_id,
                    'type_notification' => 'paiement_hebdomadaire',
                    'titre' => 'Paie de la semaine',
                    'contenu' => "{$progress->total_commerces} commerces cette semaine : {$montant} FCFA crédités sur votre portefeuille.",
                    'lu' => false,
                    'date_envoi' => now(),
                ]);

                $this->info("Recruteur #{$progress->recruteur_id} — {$progress->total_commerces} commerces → {$montant} FCFA");
                $payes++;
            } catch (Throwable $e) {
                Log::error("recruteurs:payer-semaine — recruteur #{$progress->recruteur_id} : ".$e->getMessage());
                $this->error("Recruteur #{$progress->recruteur_id} : ".$e->getMessage());
                $ignores++;
            }
        }

        $this->info("Terminé : {$payes} recruteur(s) payé(s), {$ignores} ignoré(s).");

        return self::SUCCESS;
    }
}
