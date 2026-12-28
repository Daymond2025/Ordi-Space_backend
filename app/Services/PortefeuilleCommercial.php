<?php

namespace App\Services;

use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\JournalAudit;
use App\Models\TransactionPortefeuilleCommercial;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Portefeuille d'un commercial, vu de la même façon par le commercial, l'admin
 * et la comptabilité :
 *  - solde : argent qui lui appartient encore (commissions créditées − reprises
 *    après annulation − retraits payés) ;
 *  - en cours de retrait : demandes en attente, réservées jusqu'à la décision de l'admin ;
 *  - disponible : ce qu'il peut encore demander (solde − en cours).
 * Un retrait « marqué payé » débite le solde (Admin\RetraitController::valider).
 *
 * Contrôle : le solde stocké doit égaler crédits − débits de son historique, et
 * chaque retrait payé doit avoir son débit « Retrait effectué ». Sinon, l'écart
 * est signalé à l'admin, qui peut le corriger (corriger()).
 */
class PortefeuilleCommercial
{
    /** @return array<string, mixed> */
    public static function resume(Commercial $c): array
    {
        $t = TransactionPortefeuilleCommercial::where('commercial_id', $c->user_id)
            ->selectRaw('type, libelle, SUM(montant) as total')->groupBy('type', 'libelle')->get();
        $credits = (float) $t->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->sum('total');
        $debits = (float) $t->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->sum('total');
        $retire = (float) $t->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->where('libelle', LIBELLE_RETRAIT_COMMERCIAL)->sum('total');

        $retraits = DemandeRetrait::where('user_id', $c->user_id)->selectRaw('statut, SUM(montant) as total, COUNT(*) as nombre')->groupBy('statut')->get()->keyBy('statut');
        $enAttente = (float) ($retraits[STATUT_RETRAIT_EN_ATTENTE]->total ?? 0);
        $payes = (float) ($retraits[STATUT_RETRAIT_VALIDE]->total ?? 0);

        $solde = round((float) $c->solde_portefeuille, 2);
        $soldeCalcule = round($credits - $debits, 2);
        $nonDeduits = round(max(0, $payes - $retire), 2);

        return [
            'solde' => $solde,
            'en_cours_de_retrait' => round($enAttente, 2),
            'demandes_en_attente' => (int) ($retraits[STATUT_RETRAIT_EN_ATTENTE]->nombre ?? 0),
            'disponible' => round(max(0, $solde - $enAttente), 2),
            'total_gagne' => round($credits, 2),
            'total_repris' => round($debits - $retire, 2),
            'total_retire' => round($retire, 2),
            'controle' => [
                'coherent' => abs($solde - $soldeCalcule) < 0.01 && $nonDeduits < 0.01 && $solde > -0.01,
                'solde_selon_historique' => $soldeCalcule,
                'ecart_solde' => round($solde - $soldeCalcule, 2),
                'retraits_payes' => round($payes, 2),
                'retraits_payes_non_deduits' => $nonDeduits,
                'solde_negatif' => $solde < -0.01,
            ],
        ];
    }

    /** Commerciaux dont le portefeuille présente un écart. */
    public static function anomalies(): Collection
    {
        $ids = TransactionPortefeuilleCommercial::distinct()->pluck('commercial_id')
            ->merge(DemandeRetrait::whereHas('user', fn ($q) => $q->where('type_utilisateur', ROLE_COMMERCIAL))->distinct()->pluck('user_id'))
            ->merge(Commercial::where('solde_portefeuille', '!=', 0)->pluck('user_id'))
            ->unique();

        return Commercial::with('user:id,nom,prenom')->whereIn('user_id', $ids)->get()
            ->map(fn (Commercial $c) => ['id' => $c->user_id, 'nom' => trim(($c->user?->prenom ?? '').' '.($c->user?->nom ?? '')), ...self::resume($c)])
            ->reject(fn ($l) => $l['controle']['coherent'])->values();
    }

    /**
     * Corrige un écart : ajoute le débit « Retrait effectué » des retraits payés
     * qui n'avaient pas été déduits, puis aligne le solde sur l'historique.
     *
     * @return array<string, mixed> le résumé après correction
     */
    public static function corriger(Commercial $c, User $admin): array
    {
        return DB::transaction(function () use ($c, $admin) {
            $c = Commercial::whereKey($c->user_id)->lockForUpdate()->firstOrFail();
            $avant = self::resume($c);

            $manquant = $avant['controle']['retraits_payes_non_deduits'];
            // Le solde stocké est d'abord aligné sur l'historique, puis le débit manquant est passé.
            if (abs($avant['controle']['ecart_solde']) >= 0.01) {
                $c->forceFill(['solde_portefeuille' => $avant['controle']['solde_selon_historique']])->save();
            }
            if ($manquant >= 0.01) {
                $c->debiterPortefeuille($manquant, LIBELLE_RETRAIT_COMMERCIAL, null, null, null);
            }

            $apres = self::resume($c->fresh());
            JournalAudit::enregistrer($admin->id, ACTION_PORTEFEUILLE_COMMERCIAL_CORRIGE, 'commercial',
                'Portefeuille du commercial #'.$c->user_id.' corrigé : solde '.number_format($avant['solde'], 0, ',', ' ').' F → '
                .number_format($apres['solde'], 0, ',', ' ').' F'.($manquant >= 0.01 ? ' (retraits payés non déduits : '.number_format($manquant, 0, ',', ' ').' F)' : '').'.',
                acteurId: $admin->id, donnees: ['commercial_id' => $c->user_id, 'avant' => $avant, 'apres' => $apres]);

            return $apres;
        });
    }
}
