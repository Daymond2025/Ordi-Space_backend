<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\Commerce;
use App\Models\QrCode;
use App\Models\RecruteurWallet;
use App\Models\RecruteurWeeklyProgress;
use App\Models\User;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('resume_recruteurs')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Recruteurs terrain et QR Commerces : commerces recrutés sur la période, classement des recruteurs (commerces, progression de la semaine vers l'objectif de 90, gains), état des affiches QR (vierges, configurées, actives, désactivées) et nombre de scans.")]
class ResumeRecruteurs extends Tool
{
    public function handle(Request $request): Response
    {
        [$debut, $fin, $cle] = OutilsMcp::bornes($request->get('periode'));
        $commercesPeriode = Commerce::when($debut, fn ($q) => $q->whereBetween('created_at', [$debut, $fin]));

        $recruteurs = User::where('type_utilisateur', ROLE_RECRUTEUR)
            ->where('statut_compte', '!=', STATUT_COMPTE_SUPPRIME)
            ->withCount(['commercesRecrutes as commerces_total'])
            ->withCount(['commercesRecrutes as commerces_periode' => fn ($q) => $q->when($debut, fn ($x) => $x->whereBetween('created_at', [$debut, $fin]))])
            ->get()
            ->map(function (User $u) {
                // Lecture seule : aucune création de portefeuille ou de progression ici.
                $wallet = RecruteurWallet::where('recruteur_id', $u->id)->first();
                $semaine = RecruteurWeeklyProgress::where('recruteur_id', $u->id)
                    ->whereDate('week_start', now()->startOfWeek()->toDateString())->first();

                return [
                    'recruteur_id' => $u->id,
                    'nom' => $u->nomComplet(),
                    'en_ligne' => $u->estEnLigne(),
                    'commerces_sur_la_periode' => $u->commerces_periode,
                    'commerces_total' => $u->commerces_total,
                    'semaine_en_cours' => [
                        'commerces' => $semaine?->total_commerces ?? 0,
                        'objectif' => RECRUTEUR_WEEKLY_QUOTA,
                        'paie_estimee' => $semaine?->calculatePayment() ?? 0,
                    ],
                    'gains' => [
                        'solde_retirable' => $wallet?->instant_balance ?? 0,
                        'paies_hebdo' => $wallet?->weekly_balance ?? 0,
                        'total' => $wallet?->total_earned ?? 0,
                    ],
                ];
            })
            ->sortByDesc('commerces_sur_la_periode')->values();

        return Response::json([
            'periode' => OutilsMcp::descriptionPeriode($debut, $fin, $cle),
            'commerces_recrutes_sur_la_periode' => (clone $commercesPeriode)->count(),
            'commerces_total' => Commerce::count(),
            'scans_total' => (int) QrCode::sum('scan_count'),
            'affiches_qr' => QrCode::selectRaw('status, COUNT(*) as nombre')->groupBy('status')->pluck('nombre', 'status'),
            'recruteurs' => $recruteurs,
            'devise' => 'FCFA',
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['periode' => OutilsMcp::schemaPeriode($schema)];
    }
}
