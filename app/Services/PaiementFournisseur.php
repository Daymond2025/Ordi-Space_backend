<?php

namespace App\Services;

use App\Models\Fournisseur;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Bouton « Payer » d'un fournisseur, le même partout dans l'admin (fiche fournisseur,
 * comptabilité, stock) : règle en une fois tout ce qu'Ordi'Space lui doit.
 *  - son portefeuille (ventes livrées à lui reverser) : les crédits en attente passent
 *    « payé » et un débit du solde est créé (sortie d'argent en comptabilité) ;
 *  - ses dettes du module stock hors portefeuille (achats validés, ventes en dépôt ou
 *    sous-traitance) : réglées comme depuis Finance › Dettes fournisseurs du stock.
 * Les dettes du stock ne sont réglées que par un admin ayant accès à l'espace Finance.
 */
class PaiementFournisseur
{
    public static function peutReglerStock(User $user): bool
    {
        return $user->type_utilisateur === ROLE_ADMINISTRATEUR
            && ($user->administrateur?->peutAccederEspace('finance') ?? true);
    }

    /** @return array{portefeuille: float, ventes_en_attente: int, dettes_stock: float, nombre_dettes_stock: int, total: float, stock_reglable: bool} */
    public static function aPayer(Fournisseur $f, User $user): array
    {
        $dettes = self::dettesStock($f);
        $stock = self::peutReglerStock($user);
        $portefeuille = max(0.0, round((float) $f->solde_portefeuille, 2));
        $montantStock = round((float) $dettes->sum('montant'), 2);

        return [
            'portefeuille' => $portefeuille,
            'ventes_en_attente' => $f->transactionsPortefeuille()->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
                ->where('statut', STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE)->count(),
            'dettes_stock' => $montantStock,
            'nombre_dettes_stock' => $dettes->count(),
            'total' => round($portefeuille + ($stock ? $montantStock : 0), 2),
            'stock_reglable' => $stock,
        ];
    }

    /** @return array{portefeuille: float, dettes_stock: float, total: float} */
    public static function payer(Fournisseur $f, User $admin, string $mode, ?string $reference, ?string $date = null): array
    {
        return DB::transaction(function () use ($f, $admin, $mode, $reference, $date) {
            $f = Fournisseur::whereKey($f->user_id)->lockForUpdate()->firstOrFail();
            $libelle = trim($mode.($reference ? " · {$reference}" : ''));

            $portefeuille = max(0.0, round((float) $f->solde_portefeuille, 2));
            if ($portefeuille > 0) {
                $f->transactionsPortefeuille()->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
                    ->where('statut', STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE)
                    ->update(['statut' => STATUT_TRANSACTION_PORTEFEUILLE_PAYE, 'reference_paiement' => $libelle]);
                $f->debiterPortefeuille($portefeuille, "Paiement fournisseur ({$libelle})", $admin->id);
            }

            $stock = 0.0;
            if (self::peutReglerStock($admin)) {
                $dettes = self::dettesStock($f, true);
                $stock = round((float) $dettes->sum('montant'), 2);
                if ($dettes->isNotEmpty()) {
                    StockDetteFournisseur::whereIn('id', $dettes->pluck('id'))->update([
                        'statut' => 'payee', 'payee_le' => $date ? Carbon::parse($date) : now(), 'mode_paiement' => $mode,
                        'reference_paiement' => $reference, 'payee_par' => $admin->id,
                    ]);
                }
            }

            if ($portefeuille <= 0 && $stock <= 0) {
                throw ValidationException::withMessages(['fournisseur' => 'Rien à payer à ce fournisseur pour le moment.']);
            }

            return ['portefeuille' => $portefeuille, 'dettes_stock' => $stock, 'total' => round($portefeuille + $stock, 2)];
        });
    }

    private static function dettesStock(Fournisseur $f, bool $verrou = false)
    {
        return StockDetteFournisseur::where('fournisseur_id', $f->user_id)->where('statut', 'due')->horsPortefeuille()
            ->when($verrou, fn ($q) => $q->lockForUpdate())->get(['id', 'montant']);
    }
}
