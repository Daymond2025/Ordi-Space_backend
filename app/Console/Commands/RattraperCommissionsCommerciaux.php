<?php

namespace App\Console\Commands;

use App\Models\Commande;
use App\Models\TransactionPortefeuilleCommercial;
use App\Services\CommissionCommercial;
use Illuminate\Console\Command;

/**
 * Rattrapage des commissions commerciales jamais versées : verse la
 * commission (même règle que crediterCommissionCommercialSiEligible : une
 * seule fois par commande) aux commandes LIVRÉES qui n'en ont jamais reçu.
 * --simulation liste sans rien verser.
 */
class RattraperCommissionsCommerciaux extends Command
{
    protected $signature = 'commissions:rattraper-commerciaux {--simulation : Lister les commissions manquantes sans les verser}';

    protected $description = 'Verse les commissions commerciales des commandes livrées qui n\'en ont jamais reçu.';

    public function handle(): int
    {
        $creditees = TransactionPortefeuilleCommercial::where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->whereNotNull('commande_id')->pluck('commande_id');

        $commandes = Commande::withoutGlobalScopes()
            ->whereNotNull('commercial_id')
            ->where('statut_commande', STATUT_COMMISSION_COMMERCIAL_CREDITEE)
            ->whereNotIn('id', $creditees)
            ->with(['lignes.produit', 'commercial'])
            ->orderBy('id')
            ->get();

        if ($commandes->isEmpty()) {
            $this->info('Aucune commission manquante.');

            return self::SUCCESS;
        }

        $lignes = [];
        $total = 0.0;
        foreach ($commandes as $commande) {
            $montant = CommissionCommercial::calculer($commande, $commande->commercial);
            $total += $montant;
            $lignes[] = [$commande->id, $commande->commercial_id, $commande->statut_commande, number_format($montant, 0, ',', ' ').' F'];
        }

        $this->table(['Commande', 'Commercial', 'Statut', 'Commission'], $lignes);
        $this->line(count($lignes).' commande(s), total '.number_format($total, 0, ',', ' ').' F.');

        if ($this->option('simulation')) {
            $this->warn('Simulation : rien n\'a été versé.');

            return self::SUCCESS;
        }

        foreach ($commandes as $commande) {
            $commande->crediterCommissionCommercialSiEligible();
        }
        $this->info('Commissions versées.');

        return self::SUCCESS;
    }
}
