<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commande;
use App\Models\Comptabilite\ComptaChargeFixe;
use App\Models\Comptabilite\ComptaCompte;
use App\Models\Comptabilite\ComptaDette;
use App\Models\Comptabilite\ComptaInvestissement;
use App\Models\Comptabilite\ComptaObjectif;
use App\Models\Comptabilite\ComptaOperation;
use App\Models\Comptabilite\ComptaTrace;
use App\Models\Comptabilite\ComptaVerification;
use App\Services\Comptabilite\ComptabiliteSaisies as S;
use App\Services\Comptabilite\ComptabiliteService;
use App\Services\Comptabilite\FraisCommande;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Comptabilité : accueil (« Tout ce qu'on a »), saisies à la main, À payer,
 * investissements, objectifs, vérifications de l'argent et historique.
 * Réservé à l'espace Finance (tous les administrateurs autorisés).
 */
class ComptabiliteSaisiesController extends Controller
{
    // ================================================================ accueil

    public function accueil(Request $request): JsonResponse
    {
        [$debut, $fin] = $this->periode($request);
        $ventes = ComptabiliteService::ventes($debut, $fin);
        $totaux = ComptabiliteService::totaux(ComptabiliteService::ecritures($debut, $fin, $ventes), $ventes);
        $disponible = S::argentDisponible();
        $securise = S::montantSecurise();
        $produits = S::argentDansProduits();
        $aPayer = S::aPayer();
        $engagements = ComptabiliteService::engagements();
        $dettesSysteme = round(collect($engagements['a_payer'])->whereIn('cle', ['fournisseurs', 'achats_stock', 'commerciaux', 'apporteurs', 'recruteurs'])->sum('montant'), 2);
        $totalAPayer = round($aPayer['total_parts'] + $aPayer['total_charges'] + $aPayer['total_dettes'] + $dettesSysteme, 2);

        return $this->success([
            'periode' => ['debut' => $debut->toIso8601String(), 'fin' => $fin->toIso8601String()],
            'tout_ce_quon_a' => round($disponible['montant'] + $securise + $produits['total'] - $totalAPayer, 2),
            'argent_disponible' => $disponible,
            'montant_securise' => $securise,
            'argent_produits' => $produits,
            'a_payer' => [
                'total' => $totalAPayer,
                'commissions_livraisons' => $aPayer['total_parts'],
                'charges' => $aPayer['total_charges'],
                'dettes' => $aPayer['total_dettes'],
                'portefeuilles' => $dettesSysteme,
            ],
            'disposition' => S::dispositionComptes($disponible['montant']),
            'resultat' => $totaux['resultat'],
            'tresorerie' => $totaux['tresorerie'],
            'chiffres' => $totaux['chiffres'],
        ]);
    }

    public function reglages(): JsonResponse
    {
        $types = fn (string $nature, array $defaut) => collect($defaut)
            ->merge(ComptaOperation::where('nature', $nature)->whereNotNull('type')->distinct()->pluck('type'))->unique()->values();

        return $this->success([
            'comptes' => ComptaCompte::orderBy('ordre')->get(),
            'types_depense' => $types('depense', S::TYPES_DEPENSE),
            'types_charge' => collect(S::TYPES_CHARGE)->merge(ComptaChargeFixe::whereNotNull('type')->distinct()->pluck('type'))->unique()->values(),
            'types_investissement' => collect(S::TYPES_INVESTISSEMENT)->merge(ComptaInvestissement::distinct()->pluck('type'))->unique()->values(),
            'types_dette' => ComptaDette::whereNotNull('type')->distinct()->pluck('type'),
            'date_depart' => S::dateDepart()->toDateString(),
            // Pour relier un investissement à un produit du stock.
            'produits_stock' => \App\Models\Stock\StockProduit::orderBy('marque')->orderBy('modele')->limit(1000)->get()->map(fn ($p) => ['id' => $p->id, 'nom' => $p->nom])->values(),
        ]);
    }

    public function enregistrerCompte(Request $request, ?ComptaCompte $compte = null): JsonResponse
    {
        $data = $request->validate([
            'nom' => ['required', 'string', 'max:80'],
            'type' => ['required', 'string', 'max:30'],
            'actif' => ['sometimes', 'boolean'],
        ]);
        $compte ??= new ComptaCompte(['ordre' => (int) ComptaCompte::max('ordre') + 1]);
        $nouveau = ! $compte->exists;
        $compte->fill($data)->save();
        ComptaTrace::noter($nouveau ? 'creation' : 'modification', 'compte', $compte->id, "Compte {$compte->nom}");

        return $this->success($compte);
    }

    // ============================================================= opérations

    public function operations(Request $request): JsonResponse
    {
        [$debut, $fin] = $this->periode($request);
        $q = ComptaOperation::with('compte:id,nom', 'user:id,nom,prenom')
            ->whereDate('date_operation', '>=', $debut->toDateString())->whereDate('date_operation', '<=', $fin->toDateString())
            ->when($request->filled('nature'), fn ($r) => $r->whereIn('nature', explode(',', $request->string('nature'))))
            ->orderByDesc('date_operation')->orderByDesc('id');

        return $this->success($q->limit(2000)->get()->map(fn ($o) => $this->operation($o)));
    }

    public function creerOperation(Request $request): JsonResponse
    {
        $data = $this->validerOperation($request);
        if ($data['nature'] === 'securise' && (int) $data['sens'] === -1) {
            $dispo = S::argentDisponible()['montant'];
            if ((float) $data['montant'] > $dispo) {
                throw ValidationException::withMessages(['montant' => ['On ne peut pas sécuriser plus que l’argent disponible ('.number_format($dispo, 0, ',', ' ').' FCFA).']]);
            }
        }
        if ($data['nature'] === 'securise' && (int) $data['sens'] === 1 && (float) $data['montant'] > S::montantSecurise()) {
            throw ValidationException::withMessages(['montant' => ['Ce montant dépasse le montant sécurisé.']]);
        }
        $data['recu'] = $this->recu($request);
        $o = ComptaOperation::create($data + ['user_id' => $request->user()->id]);
        ComptaTrace::noter('creation', 'operation', $o->id, ucfirst($o->nature).' — '.$o->libelle, null, (float) $o->montant);

        return $this->success($this->operation($o->load('compte:id,nom', 'user:id,nom,prenom')), [], 201);
    }

    public function modifierOperation(Request $request, ComptaOperation $operation): JsonResponse
    {
        $data = $request->validate([
            'type' => ['nullable', 'string', 'max:80'],
            'libelle' => ['sometimes', 'string', 'max:190'],
            'montant' => ['sometimes', 'numeric', 'gt:0'],
            'date_operation' => ['sometimes', 'date'],
            'compte_id' => ['nullable', 'exists:compta_comptes,id'],
            'auteur' => ['nullable', 'string', 'max:120'],
            'beneficiaire' => ['nullable', 'string', 'max:150'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        if ($request->hasFile('recu')) {
            $data['recu'] = $this->recu($request);
        }
        $avant = (float) $operation->montant;
        $operation->update($data);
        ComptaTrace::noter('modification', 'operation', $operation->id, ucfirst($operation->nature).' — '.$operation->libelle, $avant, (float) $operation->montant, array_keys($data));

        return $this->success($this->operation($operation->fresh(['compte:id,nom', 'user:id,nom,prenom'])));
    }

    public function supprimerOperation(ComptaOperation $operation): JsonResponse
    {
        ComptaTrace::noter('suppression', 'operation', $operation->id, ucfirst($operation->nature).' — '.$operation->libelle, (float) $operation->montant, null);
        $operation->delete();

        return $this->success(['supprime' => true]);
    }

    // ========================================================= charges fixes

    public function charges(Request $request): JsonResponse
    {
        $mois = $request->filled('mois') ? Carbon::createFromFormat('Y-m', $request->string('mois'))->startOfMonth() : now()->startOfMonth();
        $periode = $mois->format('Y-m');
        $paye = ComptaOperation::whereIn('nature', ['charge', 'avance'])->where('periode', $periode)->get()->groupBy('charge_fixe_id');

        $charges = ComptaChargeFixe::orderBy('libelle')->get()->map(function ($c) use ($paye, $mois) {
            $ops = $paye[$c->id] ?? collect();
            $actif = $c->debut->lte($mois->copy()->endOfMonth()) && (! $c->fin || $c->fin->gte($mois));
            $dejaPaye = round((float) $ops->sum('montant'), 2);

            return $c->toArray() + [
                'actif_ce_mois' => $actif,
                'avances' => round((float) $ops->where('nature', 'avance')->sum('montant'), 2),
                'deja_paye' => $dejaPaye,
                'reste' => $actif ? max(0.0, round((float) $c->montant - $dejaPaye, 2)) : 0.0,
                'paye' => $actif && $dejaPaye >= (float) $c->montant,
                'paiements' => $ops->map(fn ($o) => $this->operation($o))->values(),
            ];
        });

        return $this->success([
            'mois' => $periode,
            'charges' => $charges,
            'total' => round($charges->where('actif_ce_mois', true)->sum('montant'), 2),
            'reste' => round($charges->sum('reste'), 2),
            'prorata_jours_passes' => round(S::chargesProrata($mois, $mois->copy()->endOfMonth())->sum('montant'), 2),
        ]);
    }

    public function enregistrerCharge(Request $request, ?ComptaChargeFixe $charge = null): JsonResponse
    {
        $data = $request->validate([
            'libelle' => ['required', 'string', 'max:150'],
            'type' => ['nullable', 'string', 'max:80'],
            'montant' => ['required', 'numeric', 'gt:0'],
            'beneficiaire' => ['nullable', 'string', 'max:150'],
            'jour_paiement' => ['nullable', 'integer', 'between:1,31'],
            'salaire' => ['sometimes', 'boolean'],
            'debut' => ['required', 'date'],
            'fin' => ['nullable', 'date', 'after_or_equal:debut'],
        ]);
        $charge ??= new ComptaChargeFixe(['cree_par' => $request->user()->id]);
        $avant = $charge->exists ? (float) $charge->montant : null;
        $charge->fill($data)->save();
        ComptaTrace::noter($avant === null ? 'creation' : 'modification', 'charge_fixe', $charge->id, "Charge fixe {$charge->libelle}", $avant, (float) $charge->montant);

        return $this->success($charge);
    }

    public function supprimerCharge(ComptaChargeFixe $charge): JsonResponse
    {
        ComptaTrace::noter('suppression', 'charge_fixe', $charge->id, "Charge fixe {$charge->libelle}", (float) $charge->montant, null);
        $charge->delete();

        return $this->success(['supprime' => true]);
    }

    /** « Pas encore payé » → « Payé » : paie le reste du mois (avances déduites). Avec avance=true : une avance sur ce mois. */
    public function payerCharge(Request $request, ComptaChargeFixe $charge): JsonResponse
    {
        $data = $request->validate([
            'periode' => ['required', 'date_format:Y-m'],
            'avance' => ['sometimes', 'boolean'],
            'montant' => ['required_if:avance,true', 'nullable', 'numeric', 'gt:0'],
            'compte_id' => ['nullable', 'exists:compta_comptes,id'],
            'date_operation' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $dejaPaye = (float) ComptaOperation::whereIn('nature', ['charge', 'avance'])->where('charge_fixe_id', $charge->id)->where('periode', $data['periode'])->sum('montant');
        $reste = round((float) $charge->montant - $dejaPaye, 2);
        $avance = (bool) ($data['avance'] ?? false);
        $montant = $avance ? (float) $data['montant'] : (float) ($data['montant'] ?? $reste);
        if ($reste <= 0 || $montant > $reste) {
            throw ValidationException::withMessages(['montant' => [$reste <= 0 ? 'Cette charge est déjà payée pour ce mois.' : 'Le montant dépasse ce qui reste à payer ('.number_format($reste, 0, ',', ' ').' FCFA).']]);
        }
        $mois = Carbon::createFromFormat('Y-m', $data['periode'])->locale('fr')->isoFormat('MMMM YYYY');
        $o = ComptaOperation::create([
            'nature' => $avance ? 'avance' : 'charge', 'sens' => -1, 'type' => $charge->type,
            'libelle' => ($avance ? 'Avance — ' : '')."{$charge->libelle} ({$mois})", 'montant' => $montant,
            'date_operation' => $data['date_operation'] ?? now()->toDateString(), 'compte_id' => $data['compte_id'] ?? null,
            'charge_fixe_id' => $charge->id, 'periode' => $data['periode'], 'beneficiaire' => $charge->beneficiaire,
            'note' => $data['note'] ?? null, 'user_id' => $request->user()->id,
        ]);
        ComptaTrace::noter('paiement', 'charge_fixe', $charge->id, $o->libelle, null, $montant);

        return $this->success($this->operation($o), [], 201);
    }

    // ================================================================ dettes

    public function enregistrerDette(Request $request, ?ComptaDette $dette = null): JsonResponse
    {
        $data = $request->validate([
            'libelle' => ['required', 'string', 'max:150'],
            'type' => ['nullable', 'string', 'max:80'],
            'beneficiaire' => ['nullable', 'string', 'max:150'],
            'montant' => ['required', 'numeric', 'gt:0'],
            'date_dette' => ['required', 'date'],
            'echeance' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $dette ??= new ComptaDette(['cree_par' => $request->user()->id]);
        $avant = $dette->exists ? (float) $dette->montant : null;
        $dette->fill($data)->save();
        ComptaTrace::noter($avant === null ? 'creation' : 'modification', 'dette', $dette->id, "À payer : {$dette->libelle}", $avant, (float) $dette->montant);

        return $this->success($dette);
    }

    public function supprimerDette(ComptaDette $dette): JsonResponse
    {
        ComptaTrace::noter('suppression', 'dette', $dette->id, "À payer : {$dette->libelle}", (float) $dette->montant, null);
        $dette->delete();

        return $this->success(['supprime' => true]);
    }

    // ================================================================ à payer

    public function aPayer(): JsonResponse
    {
        $engagements = ComptabiliteService::engagements();

        return $this->success(S::aPayer() + [
            'portefeuilles' => collect($engagements['a_payer'])->whereIn('cle', ['fournisseurs', 'achats_stock', 'commerciaux', 'apporteurs', 'recruteurs'])->values(),
        ]);
    }

    /**
     * « Marquer payé » (une part) ou « Tout payer » (toutes les parts d'une personne),
     * ou paiement d'une autre somme à payer. deja_garde : le relais ou le livreur a gardé sa part.
     */
    public function marquerPaye(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parts' => ['nullable', 'array', 'max:500'],
            'parts.*.commande_id' => ['required', 'integer', 'exists:commandes,id'],
            'parts.*.objet' => ['required', Rule::in(['commission_relais', 'livraison'])],
            'parts.*.montant' => ['required', 'numeric', 'gt:0'],
            'parts.*.beneficiaire' => ['nullable', 'string', 'max:150'],
            'dette_id' => ['nullable', 'exists:compta_dettes,id'],
            'montant' => ['required_with:dette_id', 'nullable', 'numeric', 'gt:0'],
            'compte_id' => ['nullable', 'exists:compta_comptes,id'],
            'deja_garde' => ['sometimes', 'boolean'],
            'date_operation' => ['nullable', 'date'],
        ]);
        $base = ['nature' => 'reglement', 'sens' => -1, 'compte_id' => ($data['deja_garde'] ?? false) ? null : ($data['compte_id'] ?? null),
            'deja_garde' => (bool) ($data['deja_garde'] ?? false), 'date_operation' => $data['date_operation'] ?? now()->toDateString(), 'user_id' => $request->user()->id];

        $creees = DB::transaction(function () use ($data, $base) {
            $ops = collect();
            foreach ($data['parts'] ?? [] as $p) {
                $ops->push(ComptaOperation::create($base + [
                    'objet' => $p['objet'], 'commande_id' => $p['commande_id'], 'beneficiaire' => $p['beneficiaire'] ?? null, 'montant' => $p['montant'],
                    'libelle' => S::OBJETS[$p['objet']]." — commande #{$p['commande_id']}",
                ]));
            }
            if (! empty($data['dette_id'])) {
                $d = ComptaDette::withSum('reglements', 'montant')->findOrFail($data['dette_id']);
                $reste = round((float) $d->montant - (float) ($d->reglements_sum_montant ?? 0), 2);
                if ((float) $data['montant'] > $reste) {
                    throw ValidationException::withMessages(['montant' => ['Le montant dépasse ce qui reste à payer ('.number_format($reste, 0, ',', ' ').' FCFA).']]);
                }
                $ops->push(ComptaOperation::create($base + ['objet' => 'dette', 'dette_id' => $d->id, 'type' => $d->type, 'beneficiaire' => $d->beneficiaire, 'montant' => $data['montant'], 'libelle' => "À payer : {$d->libelle}"]));
            }
            $ops->each(fn ($o) => ComptaTrace::noter('paiement', 'reglement', $o->id, $o->libelle.($o->beneficiaire ? " — {$o->beneficiaire}" : '').($o->deja_garde ? ' (part déjà gardée)' : ''), null, (float) $o->montant));

            return $ops;
        });

        return $this->success(['payes' => $creees->count(), 'montant' => round($creees->sum('montant'), 2)]);
    }

    // ======================================================== investissements

    public function investissements(): JsonResponse
    {
        $manuels = S::investissementsManuels();
        $stock = S::investissementsStock();
        $tous = $manuels->concat($stock);

        return $this->success([
            'investissements' => $tous->sortByDesc('date')->values(),
            'totaux' => [
                'sortant' => round($tous->sum('sortant'), 2),
                'entrant' => round($tous->sum('entrant'), 2),
                'benefice' => round($tous->sum('benefice'), 2),
                'en_cours' => round($tous->sum('en_cours'), 2),
                'perdu' => round($tous->sum('perdu'), 2),
            ],
        ]);
    }

    public function enregistrerInvestissement(Request $request, ?ComptaInvestissement $investissement = null): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', 'string', 'max:80'],
            'libelle' => ['required', 'string', 'max:150'],
            'quantite' => ['nullable', 'integer', 'min:1'],
            'montant' => ['required', 'numeric', 'gt:0'],
            'date_investissement' => ['required', 'date'],
            'stock_produit_id' => ['nullable', 'exists:stock_produits,id'],
            'date_retour_prevue' => ['nullable', 'date'],
            'termine' => ['sometimes', 'boolean'],
            'note' => ['nullable', 'string', 'max:1000'],
            'compte_id' => ['nullable', 'exists:compta_comptes,id'],
        ]);
        $nouveau = $investissement === null;
        $investissement ??= new ComptaInvestissement(['cree_par' => $request->user()->id]);
        $avant = $nouveau ? null : (float) $investissement->montant;

        DB::transaction(function () use ($investissement, $data, $nouveau, $request) {
            $investissement->fill(collect($data)->except('compte_id')->all())->save();
            // L'argent mis sort des comptes : une opération suit le montant de l'investissement.
            $op = ComptaOperation::firstOrNew(['investissement_id' => $investissement->id, 'nature' => 'investissement']);
            $op->fill(['sens' => -1, 'type' => $investissement->type, 'libelle' => "Investissement — {$investissement->libelle}", 'montant' => $investissement->montant,
                'date_operation' => $investissement->date_investissement, 'user_id' => $op->user_id ?? $request->user()->id]);
            if ($nouveau || array_key_exists('compte_id', $data)) {
                $op->compte_id = $data['compte_id'] ?? null;
            }
            $op->save();
        });
        ComptaTrace::noter($nouveau ? 'creation' : 'modification', 'investissement', $investissement->id, "Investissement {$investissement->libelle}", $avant, (float) $investissement->montant);

        return $this->success($investissement);
    }

    public function supprimerInvestissement(ComptaInvestissement $investissement): JsonResponse
    {
        DB::transaction(function () use ($investissement) {
            ComptaOperation::where('investissement_id', $investissement->id)->delete();
            ComptaTrace::noter('suppression', 'investissement', $investissement->id, "Investissement {$investissement->libelle}", (float) $investissement->montant, null);
            $investissement->delete();
        });

        return $this->success(['supprime' => true]);
    }

    /** Argent revenu d'un investissement (hors stock) ou partie déclarée perdue. */
    public function mouvementInvestissement(Request $request, ComptaInvestissement $investissement): JsonResponse
    {
        $data = $request->validate([
            'sorte' => ['required', Rule::in(['retour', 'perte'])],
            'montant' => ['required', 'numeric', 'gt:0'],
            'compte_id' => ['nullable', 'exists:compta_comptes,id'],
            'date_operation' => ['nullable', 'date'],
        ]);
        $date = $data['date_operation'] ?? now()->toDateString();
        if ($data['sorte'] === 'perte') {
            $avant = (float) $investissement->montant_perdu;
            if ($avant + (float) $data['montant'] > (float) $investissement->montant) {
                throw ValidationException::withMessages(['montant' => ['La perte dépasse le montant investi.']]);
            }
            $investissement->update(['montant_perdu' => $avant + (float) $data['montant'], 'date_perte' => $date]);
            ComptaTrace::noter('modification', 'investissement', $investissement->id, "Perte sur l’investissement {$investissement->libelle}", $avant, (float) $investissement->montant_perdu);
        } else {
            $o = ComptaOperation::create(['nature' => 'retour', 'sens' => 1, 'type' => $investissement->type, 'libelle' => "Retour — {$investissement->libelle}",
                'montant' => $data['montant'], 'date_operation' => $date, 'compte_id' => $data['compte_id'] ?? null, 'investissement_id' => $investissement->id, 'user_id' => $request->user()->id]);
            ComptaTrace::noter('creation', 'operation', $o->id, $o->libelle, null, (float) $o->montant);
        }

        return $this->success(['ok' => true]);
    }

    // ============================================================== objectifs

    public function objectifs(): JsonResponse
    {
        return $this->success(ComptaObjectif::orderByDesc('debut')->get()->map(fn ($o) => S::objectif($o)));
    }

    public function creerObjectif(Request $request): JsonResponse
    {
        $data = $request->validate([
            'sorte' => ['required', Rule::in(['vendre', 'gagner'])],
            'libelle' => ['nullable', 'string', 'max:150'],
            'montant' => ['required', 'numeric', 'gt:0'],
            'debut' => ['required', 'date'],
            'mois' => ['required', 'integer', 'between:1,24'],
        ]);
        $data['libelle'] = ($data['libelle'] ?? null) ?: ($data['sorte'] === 'vendre' ? 'Vendre' : 'Gagner').' '.number_format($data['montant'], 0, ',', ' ').' FCFA';
        $o = ComptaObjectif::create($data + ['cree_par' => $request->user()->id]);
        ComptaTrace::noter('creation', 'objectif', $o->id, "Objectif {$o->libelle}", null, (float) $o->montant);

        return $this->success(S::objectif($o), [], 201);
    }

    public function supprimerObjectif(ComptaObjectif $objectif): JsonResponse
    {
        ComptaTrace::noter('suppression', 'objectif', $objectif->id, "Objectif {$objectif->libelle}", (float) $objectif->montant, null);
        $objectif->delete();

        return $this->success(['supprime' => true]);
    }

    // ========================================================== vérifications

    public function verifications(): JsonResponse
    {
        return $this->success(ComptaVerification::with('user:id,nom,prenom')->latest('date_verification')->limit(100)->get()->map(fn ($v) => [
            'id' => $v->id, 'date' => $v->date_verification->toIso8601String(), 'lignes' => $v->lignes, 'total_compte' => $v->total_compte,
            'attendu' => $v->attendu, 'ecart' => $v->attendu === null ? null : round($v->total_compte - $v->attendu, 2),
            'note' => $v->note, 'par' => ComptabiliteService::nom($v->user),
        ]));
    }

    /** Vérifier mon argent : l'argent compté sur chaque compte, comparé à ce qu'on devrait avoir. */
    public function verifier(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lignes' => ['required', 'array', 'min:1'],
            'lignes.*.compte_id' => ['required', 'exists:compta_comptes,id'],
            'lignes.*.montant' => ['required', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:1000'],
        ]);
        $attendu = S::argentDisponible()['montant'];
        $noms = ComptaCompte::pluck('nom', 'id');
        $lignes = collect($data['lignes'])->map(fn ($l) => ['compte_id' => (int) $l['compte_id'], 'nom' => $noms[$l['compte_id']] ?? '', 'montant' => (float) $l['montant']])->values();
        $v = ComptaVerification::create([
            'date_verification' => now(), 'lignes' => $lignes->all(), 'total_compte' => round($lignes->sum('montant'), 2),
            'attendu' => $attendu, 'note' => $data['note'] ?? null, 'user_id' => $request->user()->id,
        ]);
        ComptaTrace::noter('creation', 'verification', $v->id, 'Argent compté sur les comptes', $attendu, (float) $v->total_compte);

        return $this->success(['id' => $v->id, 'total_compte' => $v->total_compte, 'attendu' => $attendu, 'ecart' => round($v->total_compte - $attendu, 2)], [], 201);
    }

    // ============================================================= historique

    public function traces(Request $request): JsonResponse
    {
        $p = ComptaTrace::with('user:id,nom,prenom')->latest('created_at')->latest('id')->paginate(50);

        return $this->success(collect($p->items())->map(fn ($t) => [
            'id' => $t->id, 'date' => $t->created_at?->toIso8601String(), 'par' => ComptabiliteService::nom($t->user), 'action' => $t->action,
            'objet' => $t->objet, 'libelle' => $t->libelle, 'ancien_montant' => $t->ancien_montant, 'nouveau_montant' => $t->nouveau_montant,
        ]), ['page' => $p->currentPage(), 'pages' => $p->lastPage(), 'total' => $p->total()]);
    }

    // ===================================================== frais de commande

    public function frais(Commande $commande): JsonResponse
    {
        return $this->success(FraisCommande::lire($commande->load('paiement')));
    }

    public function enregistrerFrais(Request $request, Commande $commande): JsonResponse
    {
        $data = $request->validate(FraisCommande::REGLES);
        FraisCommande::enregistrer($commande, $data['frais'] ?? []);

        return $this->success(FraisCommande::lire($commande->load('paiement')));
    }

    // ================================================================ outils

    private function validerOperation(Request $request): array
    {
        $data = $request->validate([
            'nature' => ['required', Rule::in(['depense', 'apport', 'securise', 'ajustement'])],
            'sens' => ['nullable', Rule::in([1, -1, '1', '-1'])],
            'type' => ['nullable', 'string', 'max:80'],
            'libelle' => ['nullable', 'string', 'max:190'],
            'montant' => ['required', 'numeric', 'gt:0'],
            'date_operation' => ['required', 'date'],
            'compte_id' => ['nullable', 'exists:compta_comptes,id'],
            'auteur' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:1000'],
            'recu' => ['nullable', 'image', 'max:6144'],
        ]);
        $data['sens'] = match ($data['nature']) {
            'depense' => -1,
            'apport' => 1,
            default => (int) ($data['sens'] ?? -1),
        };
        $data['libelle'] = ($data['libelle'] ?? null) ?: match ($data['nature']) {
            'depense' => $data['type'] ?? 'Dépense',
            'apport' => 'Argent ajouté',
            'securise' => $data['sens'] === -1 ? 'Montant sécurisé' : 'Montant libéré',
            default => 'Ajustement',
        };
        unset($data['recu']);

        return $data;
    }

    private function recu(Request $request): ?string
    {
        return $request->hasFile('recu') ? $request->file('recu')->store('compta/recus', 'public') : null;
    }

    private function operation(ComptaOperation $o): array
    {
        return [
            'id' => $o->id, 'nature' => $o->nature, 'sens' => $o->sens, 'type' => $o->type, 'libelle' => $o->libelle, 'montant' => (float) $o->montant,
            'date' => $o->date_operation?->toDateString(), 'compte_id' => $o->compte_id, 'compte' => $o->compte?->nom, 'auteur' => $o->auteur,
            'beneficiaire' => $o->beneficiaire, 'objet' => $o->objet, 'commande_id' => $o->commande_id, 'charge_fixe_id' => $o->charge_fixe_id,
            'periode' => $o->periode, 'dette_id' => $o->dette_id, 'investissement_id' => $o->investissement_id, 'deja_garde' => $o->deja_garde,
            'recu' => $o->recu ? asset('storage/'.$o->recu) : null, 'note' => $o->note,
            'par' => ComptabiliteService::nom($o->user), 'cree_le' => $o->created_at?->toIso8601String(),
        ];
    }

    /** date_debut/date_fin (AAAA-MM-JJ) ; par défaut le mois en cours. */
    private function periode(Request $request): array
    {
        $request->validate(['date_debut' => ['nullable', 'date'], 'date_fin' => ['nullable', 'date']]);
        $debut = $request->filled('date_debut') ? Carbon::parse($request->string('date_debut'))->startOfDay() : now()->startOfMonth();
        $fin = $request->filled('date_fin') ? Carbon::parse($request->string('date_fin'))->endOfDay() : now()->endOfDay();

        return [$debut, $fin->lt($debut) ? $debut->copy()->endOfDay() : $fin];
    }
}
