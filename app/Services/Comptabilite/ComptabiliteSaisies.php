<?php

namespace App\Services\Comptabilite;

use App\Models\Commande;
use App\Models\Comptabilite\CommandeFrais;
use App\Models\Comptabilite\ComptaChargeFixe;
use App\Models\Comptabilite\ComptaCompte;
use App\Models\Comptabilite\ComptaDette;
use App\Models\Comptabilite\ComptaInvestissement;
use App\Models\Comptabilite\ComptaObjectif;
use App\Models\Comptabilite\ComptaOperation;
use App\Models\Comptabilite\ComptaVerification;
use App\Models\Parametre;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockUnite;
use App\Services\Stock\StockConst;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Comptabilité : ce qui est saisi à la main (fiche technique de la direction).
 *
 *  - Argent disponible = dernier argent compté + entrées − sorties depuis ce moment.
 *  - Montant sécurisé : quitte l'argent disponible, reste dans « Tout ce qu'on a ».
 *  - Tout ce qu'on a = argent disponible + montant sécurisé + argent dans les produits − argent qu'on doit payer.
 *  - Charges fixes : comptées dans le résultat au prorata des jours passés ; leur paiement
 *    (avances comprises) est une sortie d'argent. Une avance n'est pas une dépense en plus.
 *  - Une semaine va du lundi au dimanche et porte le mois de son lundi.
 */
class ComptabiliteSaisies
{
    public const NATURES = ['depense', 'charge', 'avance', 'investissement', 'retour', 'securise', 'reglement', 'apport', 'ajustement'];

    /** Objets d'un règlement de somme due par le système. */
    public const OBJETS = ['commission_relais' => 'Commission du point relais', 'livraison' => 'Livraison', 'dette' => 'Autre somme à payer'];

    public const TYPES_DEPENSE = ['Transport', 'Carburant', 'Communication', 'Fournitures', 'Emballages', 'Publicité', 'Réparation', 'Repas', 'Divers'];

    public const TYPES_CHARGE = ['Salaire', 'Loyer', 'Électricité', 'Eau', 'Internet', 'Abonnement', 'Assurance'];

    public const TYPES_INVESTISSEMENT = ['Produits', 'Sacs', 'Cartons', 'Matériel', 'Publicité', 'Autre'];

    /** Date à partir de laquelle les commissions et livraisons des ventes sont suivies dans « À payer ». */
    public static function dateDepart(): Carbon
    {
        return Carbon::parse(Parametre::lire('compta_date_depart') ?? now()->toDateString())->startOfDay();
    }

    // ============================================================== écritures

    /** Ajoute au journal les saisies à la main, les charges fixes au prorata et les pertes. */
    public static function ecritures(Carbon $debut, Carbon $fin, callable $ajouter): void
    {
        $operations = ComptaOperation::with('compte:id,nom')
            ->whereDate('date_operation', '>=', $debut->toDateString())->whereDate('date_operation', '<=', $fin->toDateString())->get();
        foreach ($operations as $o) {
            $date = $o->date_operation->copy()->setTimeFrom($o->created_at ?? now());
            if (! $date->between($debut, $fin)) {
                continue; // même jour, mais avant ou après la limite (ex. dernière vérification)
            }
            $ref = $o->compte?->nom;
            $m = (float) $o->montant;
            switch ($o->nature) {
                case 'depense':
                    $ajouter('depenses_variables', $date, $m, $o->libelle, $o->auteur, null, $ref);
                    $ajouter('depenses_payees', $date, $m, $o->libelle, $o->auteur, null, $ref);
                    break;
                case 'charge':
                case 'avance':
                    $ajouter('charges_payees', $date, $m, $o->libelle, $o->beneficiaire, null, $ref);
                    break;
                case 'investissement':
                    $ajouter('investissements', $date, $m, $o->libelle, null, null, $ref);
                    break;
                case 'retour':
                    $ajouter('retours_investissement', $date, $m, $o->libelle, null, null, $ref);
                    break;
                case 'reglement':
                    if ($o->dette_id) {
                        $ajouter('depenses_variables', $date, $m, $o->libelle, $o->beneficiaire, null, $ref);
                    }
                    $ajouter('reglements', $date, $m, $o->libelle, $o->beneficiaire, $o->commande_id, $ref);
                    break;
                case 'apport':
                    $ajouter('apports', $date, $m, $o->libelle, $o->auteur, null, $ref);
                    break;
                case 'ajustement':
                    $ajouter('ajustements_caisse', $date, $o->sens * $m, $o->libelle, null, null, $ref);
                    break;
            }
        }

        foreach (self::chargesProrata($debut, $fin) as $c) {
            $ajouter('charges_fixes', $c['date'], $c['montant'], $c['libelle'], $c['beneficiaire']);
        }

        ComptaInvestissement::where('montant_perdu', '>', 0)->whereDate('date_perte', '>=', $debut->toDateString())->whereDate('date_perte', '<=', $fin->toDateString())->get()
            ->each(fn ($i) => $ajouter('investissements_perdus', $i->date_perte->copy()->endOfDay()->min($fin), (float) $i->montant_perdu, "Investissement perdu — {$i->libelle}"));

        // Produits du stock achetés par Ordi'Space et déclarés perdus (au prix fournisseur).
        StockMouvement::query()->where('stock_mouvements.type', StockConst::M_PERTE)
            ->whereBetween('stock_mouvements.created_at', [$debut, $fin])
            ->leftJoin('stock_unites', 'stock_unites.id', '=', 'stock_mouvements.stock_unite_id')
            ->where(fn ($q) => $q->whereNull('stock_unites.id')->orWhere('stock_unites.type_transaction', StockConst::ACHAT_VENTE))
            ->select('stock_mouvements.*')->get()
            ->each(fn ($mv) => $ajouter('investissements_perdus', $mv->created_at, (float) $mv->valeur, 'Produit perdu au stock'.($mv->motif ? " — {$mv->motif}" : ''), null, $mv->commande_id, $mv->reference));

        // Frais déjà faits sur les commandes annulées : ils ne reviennent pas.
        CommandeFrais::query()->where('perte_annulation', '>', 0)
            ->join('commandes', 'commandes.id', '=', 'commande_frais.commande_id')
            ->where('commandes.statut_commande', STATUT_COMMANDE_ANNULEE)
            ->whereBetween('commandes.updated_at', [$debut, $fin])
            ->select('commande_frais.*', 'commandes.updated_at as date_annulation')->get()
            ->each(fn ($f) => $ajouter('pertes_annulation', $f->date_annulation, (float) $f->perte_annulation, "Perte sur annulation commande #{$f->commande_id}".($f->raison_annulation ? " — {$f->raison_annulation}" : ''), null, $f->commande_id));
    }

    /**
     * Part des charges fixes due sur [$debut, $fin], jours passés seulement :
     * une ligne par charge et par mois touché, datée du dernier jour compté.
     */
    public static function chargesProrata(Carbon $debut, Carbon $fin): Collection
    {
        $limite = $fin->copy()->min(now()->endOfDay());
        $lignes = collect();
        if ($limite->lt($debut)) {
            return $lignes;
        }
        $charges = ComptaChargeFixe::where('debut', '<=', $limite->toDateString())
            ->where(fn ($q) => $q->whereNull('fin')->orWhere('fin', '>=', $debut->toDateString()))->get();
        foreach ($charges as $c) {
            $de = $debut->copy()->max($c->debut->copy()->startOfDay());
            $a = $limite->copy()->min($c->fin ? $c->fin->copy()->endOfDay() : $limite);
            for ($mois = $de->copy()->startOfMonth(); $mois->lte($a); $mois->addMonth()) {
                $s = $de->copy()->max($mois->copy()->startOfMonth());
                $e = $a->copy()->min($mois->copy()->endOfMonth());
                if ($e->lt($s)) {
                    continue;
                }
                $jours = $s->copy()->startOfDay()->diffInDays($e->copy()->startOfDay()) + 1;
                $montant = round((float) $c->montant * $jours / $mois->daysInMonth, 2);
                $lignes->push(['date' => $e->copy(), 'montant' => $montant, 'libelle' => "{$c->libelle} — {$jours} j. de ".$mois->locale('fr')->isoFormat('MMMM YYYY'), 'beneficiaire' => $c->beneficiaire, 'charge_id' => $c->id]);
            }
        }

        return $lignes;
    }

    // ================================================================= argent

    public static function montantSecurise(?Carbon $jusqua = null): float
    {
        $v = round(-(float) ComptaOperation::where('nature', 'securise')
            ->when($jusqua, fn ($q) => $q->where('created_at', '<=', $jusqua))
            ->selectRaw('COALESCE(SUM(sens * montant), 0) as s')->value('s'), 2);

        return $v == 0.0 ? 0.0 : $v; // jamais « -0 »
    }

    /**
     * Argent disponible maintenant : dernier argent compté + entrées − sorties
     * depuis (ou, sans vérification, tous les flux depuis le début), moins ce
     * qui a été sécurisé depuis.
     */
    public static function argentDisponible(): array
    {
        $verif = ComptaVerification::latest('date_verification')->first();
        $maintenant = now();
        if ($verif) {
            // Seulement les flux depuis le comptage (pas tout l'historique).
            $ecr = ComptabiliteService::ecritures($verif->date_verification->copy()->addSecond(), $maintenant, collect());
            $flux = (float) $ecr->where('nature', ComptabiliteService::ENCAISSEMENT)->sum('montant') - (float) $ecr->where('nature', ComptabiliteService::DECAISSEMENT)->sum('montant');
            $securiseDepuis = self::montantSecurise() - self::montantSecurise($verif->date_verification);
            $montant = (float) $verif->total_compte + $flux - $securiseDepuis;
        } else {
            $soldeMaintenant = ComptabiliteService::soldeTresorerieAvant($maintenant->copy()->addSecond());
            $flux = $soldeMaintenant;
            $montant = $soldeMaintenant - self::montantSecurise();
        }

        return [
            'montant' => round($montant, 2),
            'derniere_verification' => $verif ? ['date' => $verif->date_verification->toIso8601String(), 'montant' => (float) $verif->total_compte] : null,
            'flux_depuis' => round($flux, 2),
        ];
    }

    /** Disposition des comptes : dernier montant compté de chaque compte + opérations à la main depuis. */
    public static function dispositionComptes(float $disponible): array
    {
        $verif = ComptaVerification::latest('date_verification')->first();
        $comptes = ComptaCompte::where('actif', true)->orderBy('ordre')->get();
        $compte = collect($verif?->lignes ?? [])->keyBy('compte_id');
        $depuis = ComptaOperation::whereNotNull('compte_id')->where('nature', '!=', 'securise')
            ->when($verif, fn ($q) => $q->where('created_at', '>', $verif->date_verification))
            ->selectRaw('compte_id, SUM(sens * montant) as net')->groupBy('compte_id')->pluck('net', 'compte_id');
        $lignes = $comptes->map(fn ($c) => [
            'id' => $c->id, 'nom' => $c->nom, 'type' => $c->type,
            'compte' => isset($compte[$c->id]) ? (float) $compte[$c->id]['montant'] : null,
            'montant' => round((float) ($compte[$c->id]['montant'] ?? 0) + (float) ($depuis[$c->id] ?? 0), 2),
        ])->values();
        $reparti = round($lignes->sum('montant'), 2);

        return ['comptes' => $lignes, 'non_reparti' => round($disponible - $reparti, 2)];
    }

    /** Argent dans les produits : stock acheté encore à nous + investissements à la main en cours (hors stock). */
    public static function argentDansProduits(): array
    {
        $stock = (float) StockUnite::where('type_transaction', StockConst::ACHAT_VENTE)->whereIn('statut', StockConst::U_EN_GARDE)->sum('prix_achat');
        $autres = round(self::investissementsManuels()->whereNull('stock_produit_id')->sum('en_cours'), 2);

        return ['stock' => round($stock, 2), 'autres' => $autres, 'total' => round($stock + $autres, 2)];
    }

    // ======================================================== investissements

    /** Investissements saisis à la main, avec ce qui est revenu et ce qui reste en cours. */
    public static function investissementsManuels(): Collection
    {
        return ComptaInvestissement::with('stockProduit')->withSum('retours', 'montant')->orderByDesc('date_investissement')->get()
            ->map(function (ComptaInvestissement $i) {
                $perdu = (float) $i->montant_perdu;
                if ($i->stock_produit_id) {
                    // Relié à un produit du stock : ventes de ce produit depuis l'investissement.
                    $colis = StockColis::where('stock_produit_id', $i->stock_produit_id)->where('date_livraison', '>=', $i->date_investissement->copy()->startOfDay());
                    $entrant = (float) (clone $colis)->sum('prix_vente');
                    $benefice = (float) (clone $colis)->whereNotNull('marge_reelle')->sum('marge_reelle');
                    $enCours = $i->termine ? 0.0 : max(0.0, (float) $i->montant - $perdu - (float) (clone $colis)->sum('prix_achat'));
                } else {
                    $entrant = (float) ($i->retours_sum_montant ?? 0);
                    $benefice = $entrant - ((float) $i->montant - $perdu);
                    $enCours = $i->termine ? 0.0 : max(0.0, (float) $i->montant - $perdu - $entrant);
                }

                return [
                    'id' => $i->id, 'origine' => 'manuel', 'type' => $i->type, 'libelle' => $i->libelle, 'quantite' => $i->quantite,
                    'date' => $i->date_investissement->toDateString(), 'date_retour_prevue' => $i->date_retour_prevue?->toDateString(),
                    'stock_produit_id' => $i->stock_produit_id, 'stock_produit' => $i->stockProduit?->nom,
                    'sortant' => (float) $i->montant, 'entrant' => round($entrant, 2), 'benefice' => round($benefice, 2),
                    'en_cours' => round($enCours, 2), 'perdu' => $perdu, 'termine' => $i->termine, 'note' => $i->note,
                ];
            });
    }

    /**
     * Arrivages du stock achetés par Ordi'Space : chacun devient un investissement.
     * Sortant = coût des unités ; entrant = prix de vente des unités vendues ;
     * en cours = unités encore à nous ; perdu = unités perdues.
     */
    public static function investissementsStock(): Collection
    {
        $entrees = StockEntree::where('type_transaction', StockConst::ACHAT_VENTE)->where('statut', 'validee')
            ->with('fournisseur:user_id,nom_entreprise')->orderByDesc('date_reception')->limit(500)->get();
        if ($entrees->isEmpty()) {
            return collect();
        }
        $unites = StockUnite::whereIn('entree_id', $entrees->pluck('id'))
            ->selectRaw('entree_id, statut, COUNT(*) as n, SUM(prix_achat) as achat')->groupBy('entree_id', 'statut')->get()->groupBy('entree_id');
        $ventes = StockColis::query()->join('stock_unites', 'stock_unites.id', '=', 'stock_colis.stock_unite_id')
            ->whereIn('stock_unites.entree_id', $entrees->pluck('id'))
            ->selectRaw('stock_unites.entree_id, SUM(stock_colis.prix_vente) as vente, SUM(COALESCE(stock_colis.marge_reelle, 0)) as marge')
            ->groupBy('stock_unites.entree_id')->get()->keyBy('entree_id');
        $produits = StockUnite::whereIn('entree_id', $entrees->pluck('id'))->with('stockProduit')->get(['id', 'entree_id', 'stock_produit_id'])
            ->groupBy('entree_id')->map(fn ($g) => $g->pluck('stockProduit.nom')->filter()->unique()->implode(', '));

        return $entrees->map(function (StockEntree $e) use ($unites, $ventes, $produits) {
            $u = $unites[$e->id] ?? collect();
            $somme = fn (array $statuts) => (float) $u->whereIn('statut', $statuts)->sum('achat');

            return [
                'id' => 'arrivage-'.$e->id, 'origine' => 'stock', 'type' => 'Arrivage du stock',
                'libelle' => trim(($produits[$e->id] ?? '') ?: "Arrivage {$e->numero}"), 'quantite' => (int) $u->sum('n'),
                'reference' => $e->numero, 'fournisseur' => $e->fournisseur?->nom_entreprise,
                'date' => $e->date_reception?->toDateString(), 'date_retour_prevue' => null, 'stock_produit_id' => null, 'stock_produit' => null,
                'sortant' => round((float) $u->sum('achat'), 2), 'entrant' => round((float) ($ventes[$e->id]->vente ?? 0), 2),
                'benefice' => round((float) ($ventes[$e->id]->marge ?? 0), 2),
                'en_cours' => round($somme(StockConst::U_EN_GARDE), 2), 'perdu' => round($somme([StockConst::U_PERDU]), 2),
                'termine' => $somme(StockConst::U_EN_GARDE) == 0.0, 'note' => null,
            ];
        });
    }

    // ================================================================ à payer

    /** Sommes dues saisies ou calculées : commissions/livraisons des ventes, charges fixes et autres sommes. */
    public static function aPayer(): array
    {
        $depart = self::dateDepart();
        $ventes = ComptabiliteService::ventes($depart, now()->endOfDay());
        $ids = $ventes->pluck('commande_id');
        $colis = StockColis::whereIn('commande_id', $ids)->with('lieuSortie:id,nom', 'livreur:id,nom,prenom')->get()->groupBy('commande_id');
        $livreurs = Commande::whereIn('id', $ids)->with('livraison.livreur.user:id,nom,prenom')->get()->keyBy('id')
            ->map(fn ($c) => ComptabiliteService::nom($c->livraison?->livreur?->user));
        $regle = ComptaOperation::where('nature', 'reglement')->whereIn('commande_id', $ids)
            ->selectRaw("commande_id, objet, SUM(montant) as m")->groupBy('commande_id', 'objet')->get()
            ->mapWithKeys(fn ($r) => [$r->commande_id.'|'.$r->objet => (float) $r->m]);

        $parts = collect();
        foreach ($ventes as $v) {
            $n = $v['commande_id'];
            $c = $colis[$n] ?? collect();
            $dues = [
                ['commission_relais', 'relais', $c->pluck('lieuSortie.nom')->filter()->first() ?? 'Point relais', $v['commission_point_relais'] ?? 0],
                ['livraison', 'livreur', $c->map(fn ($x) => ComptabiliteService::nom($x->livreur))->filter()->first() ?? $livreurs[$n] ?? 'Livreur', $v['cout_livraison'] ?? 0],
            ];
            foreach ($dues as [$objet, $groupe, $nom, $montant]) {
                $reste = round((float) $montant - ($regle[$n.'|'.$objet] ?? 0), 2);
                if ($reste > 0) {
                    $parts->push(['commande_id' => $n, 'date' => $v['date'], 'objet' => $objet, 'groupe' => $groupe, 'beneficiaire' => $nom, 'client' => $v['client'], 'montant' => $reste]);
                }
            }
        }

        $charges = self::chargesNonPayees();
        $dettes = ComptaDette::withSum('reglements', 'montant')->orderBy('echeance')->get()
            ->map(fn ($d) => ['id' => $d->id, 'libelle' => $d->libelle, 'type' => $d->type, 'beneficiaire' => $d->beneficiaire, 'echeance' => $d->echeance?->toDateString(), 'date' => $d->date_dette->toDateString(), 'note' => $d->note, 'montant' => (float) $d->montant, 'reste' => round((float) $d->montant - (float) ($d->reglements_sum_montant ?? 0), 2)])
            ->filter(fn ($d) => $d['reste'] > 0)->values();

        return [
            'date_depart' => $depart->toDateString(),
            'parts' => $parts->sortByDesc('date')->values(),
            'charges' => $charges,
            'dettes' => $dettes,
            'total_parts' => round($parts->sum('montant'), 2),
            'total_charges' => round($charges->sum('reste'), 2),
            'total_dettes' => round($dettes->sum('reste'), 2),
        ];
    }

    /** Charges fixes des mois passés et du mois en cours pas encore entièrement payées (avances déduites). */
    public static function chargesNonPayees(): Collection
    {
        $mois = now()->startOfMonth();
        $paye = ComptaOperation::whereIn('nature', ['charge', 'avance'])->whereNotNull('charge_fixe_id')
            ->selectRaw('charge_fixe_id, periode, SUM(montant) as m, SUM(CASE WHEN nature = ? THEN montant ELSE 0 END) as avances', ['avance'])
            ->groupBy('charge_fixe_id', 'periode')->get()->keyBy(fn ($r) => $r->charge_fixe_id.'|'.$r->periode);
        $depart = self::dateDepart()->startOfMonth();
        $lignes = collect();
        foreach (ComptaChargeFixe::where('debut', '<=', $mois->copy()->endOfMonth())->get() as $c) {
            $de = $c->debut->copy()->startOfMonth()->max($depart->copy()->min($mois));
            for ($m = $de->copy(); $m->lte($mois); $m->addMonth()) {
                if ($c->fin && $c->fin->lt($m)) {
                    break;
                }
                $p = $paye[$c->id.'|'.$m->format('Y-m')] ?? null;
                $reste = round((float) $c->montant - (float) ($p->m ?? 0), 2);
                if ($reste > 0) {
                    $lignes->push(['charge_fixe_id' => $c->id, 'periode' => $m->format('Y-m'), 'libelle' => $c->libelle, 'type' => $c->type, 'beneficiaire' => $c->beneficiaire, 'salaire' => $c->salaire, 'jour_paiement' => $c->jour_paiement, 'montant' => (float) $c->montant, 'avances' => round((float) ($p->avances ?? 0), 2), 'deja_paye' => round((float) ($p->m ?? 0), 2), 'reste' => $reste]);
                }
            }
        }

        return $lignes;
    }

    // ============================================================== objectifs

    /**
     * Un objectif découpé en semaines (lundi → dimanche, rattachées au mois de leur lundi).
     * Ce qui manque une semaine est réparti sur les semaines qui restent.
     */
    public static function objectif(ComptaObjectif $o): array
    {
        $debut = $o->debut->copy()->startOfWeek(Carbon::MONDAY);
        $finMois = $o->debut->copy()->startOfMonth()->addMonths($o->mois)->subDay();
        $semaines = [];
        for ($s = $debut->copy(); $s->lte($finMois); $s->addWeek()) {
            $semaines[] = $s->copy();
        }
        $n = count($semaines);
        $fin = end($semaines)->copy()->endOfWeek(Carbon::SUNDAY);
        $ventes = ComptabiliteService::ventes($debut, $fin->copy()->min(now()->endOfDay()));
        $parSemaine = $o->sorte === 'vendre'
            ? $ventes->groupBy(fn ($v) => Carbon::parse($v['date'])->startOfWeek(Carbon::MONDAY)->toDateString())->map(fn ($g) => $g->sum(fn ($v) => $v['ventes'] - $v['remise']))
            : collect($semaines)->mapWithKeys(function ($s) use ($ventes) {
                $e = $s->copy()->endOfWeek(Carbon::SUNDAY);
                if ($s->gt(now())) {
                    return [$s->toDateString() => 0];
                }
                $v = $ventes->filter(fn ($x) => Carbon::parse($x['date'])->between($s, $e));
                $t = ComptabiliteService::totaux(ComptabiliteService::ecritures($s, $e->min(now()->endOfDay()), $v), $v);

                return [$s->toDateString() => $t['chiffres']['benefice']];
            });

        $cumul = 0.0;
        $lignes = [];
        foreach ($semaines as $i => $s) {
            $restantes = $n - $i;
            $cible = max(0.0, ((float) $o->montant - $cumul) / $restantes);
            $fait = round((float) ($parSemaine[$s->toDateString()] ?? 0), 2);
            $passee = $s->copy()->endOfWeek(Carbon::SUNDAY)->lt(now());
            $enCours = ! $passee && $s->lte(now());
            $lignes[] = ['debut' => $s->toDateString(), 'fin' => $s->copy()->endOfWeek(Carbon::SUNDAY)->toDateString(), 'mois' => $s->format('Y-m'), 'cible' => round($cible, 2), 'realise' => ($passee || $enCours) ? $fait : null, 'etat' => $passee ? 'passee' : ($enCours ? 'en_cours' : 'a_venir')];
            if ($passee || $enCours) {
                $cumul += $fait;
            }
        }

        return [
            'id' => $o->id, 'sorte' => $o->sorte, 'libelle' => $o->libelle, 'montant' => (float) $o->montant,
            'debut' => $debut->toDateString(), 'fin' => $fin->toDateString(), 'mois' => $o->mois,
            'realise' => round($cumul, 2), 'progression' => $o->montant > 0 ? round(min(100, $cumul / $o->montant * 100), 1) : 0,
            'semaines' => $lignes,
        ];
    }
}
