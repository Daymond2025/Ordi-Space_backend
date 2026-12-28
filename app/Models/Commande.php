<?php

namespace App\Models;

use App\Models\Scopes\CommandeTransmiseScope;
use App\Services\CommissionCommercial;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class Commande extends Model
{
    protected $table = 'commandes';

    /** Commande programmée : invisible pour la coordination tant qu'elle n'est pas transmise. */
    protected static function booted(): void
    {
        static::addGlobalScope(new CommandeTransmiseScope());
    }

    protected $fillable = [
        'client_id', 'commercial_id', 'coordinateur_id', 'cree_par_id', 'canal_vente_id',
        'statut_commande', 'motif_statut', 'date_report', 'montant_total', 'montant_remise', 'frais_livraison', 'bonus_offerts', 'notes', 'privilege_id', 'date_commande',
        'date_validation', 'parrain_id', 'parrainage_recompense_versee', 'livraison_gratuite_appliquee',
        'commissions_fournisseurs_versees', 'commission_commercial', 'date_transmission',
    ];

    protected function casts(): array
    {
        return [
            'montant_total' => 'decimal:2',
            'montant_remise' => 'decimal:2',
            'frais_livraison' => 'decimal:2',
            'commission_commercial' => 'decimal:2',
            'commission_commercial_manuelle' => 'boolean',
            'date_commande' => 'datetime',
            'date_validation' => 'datetime',
            'date_transmission' => 'datetime',
            'date_report' => 'datetime',
        ];
    }

    public function privilege(): BelongsTo
    {
        return $this->belongsTo(Privilege::class, 'privilege_id');
    }

    public function parrain(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'parrain_id', 'user_id');
    }

    public function montantNet(): float
    {
        return (float) $this->montant_total - (float) $this->montant_remise + (float) $this->frais_livraison;
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class, 'client_id', 'user_id');
    }

    public function commercial(): BelongsTo
    {
        return $this->belongsTo(Commercial::class, 'commercial_id', 'user_id');
    }

    public function coordinateur(): BelongsTo
    {
        return $this->belongsTo(Coordinateur::class, 'coordinateur_id', 'user_id');
    }

    public function canalVente(): BelongsTo
    {
        return $this->belongsTo(CanalVente::class, 'canal_vente_id');
    }

    public function lignes(): HasMany
    {
        return $this->hasMany(LigneCommande::class, 'commande_id');
    }

    public function livraison(): HasOne
    {
        return $this->hasOne(Livraison::class, 'commande_id');
    }

    /** Vente "Boutique" d'un livreur, si cette commande en est une (voir VenteBoutique). */
    public function venteBoutique(): HasOne
    {
        return $this->hasOne(VenteBoutique::class, 'commande_id');
    }

    /** Frais confirmés par l'Admin au passage « Livré et payé » ou à l'annulation (comptabilité). */
    public function frais(): HasOne
    {
        return $this->hasOne(\App\Models\Comptabilite\CommandeFrais::class, 'commande_id');
    }

    public function paiement(): HasOne
    {
        return $this->hasOne(Paiement::class, 'commande_id');
    }

    /** Paiement de confirmation (page acheteur) qui a donné naissance à cette commande, s'il y en a un. */
    public function acompte(): HasOne
    {
        return $this->hasOne(AcompteConfirmation::class, 'commande_id');
    }

    /** Montant de la confirmation effectivement payée (jamais remboursable), 0 si aucune. */
    public function acomptePaye(): float
    {
        $acompte = $this->acompte;

        return $acompte && $acompte->statut === STATUT_PAIEMENT_CONFIRME ? (float) $acompte->montant : 0.0;
    }

    /**
     * Reliquat : ce que le client doit encore, à la livraison — le total moins la confirmation qu'il
     * a déjà payée en ligne. Le livreur l'encaisse pour le compte d'Ordi'Space.
     */
    public function reliquat(): float
    {
        return max(0.0, $this->montantNet() - $this->acomptePaye());
    }

    public function messages(): HasMany
    {
        return $this->hasMany(Message::class, 'commande_id');
    }

    /** Qui a saisi la commande (un coordinateur qui vend reste identifié ainsi). */
    public function creePar(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cree_par_id');
    }

    public function estValidee(): bool
    {
        return $this->coordinateur_id !== null;
    }

    /**
     * Visibilité générale de la commande (détail, suivi) — extrait de
     * l'ancien CommandeController::autoriserAcces(), comportement identique.
     */
    public function estAccessiblePar(User $user): bool
    {
        return match ($user->type_utilisateur) {
            ROLE_CLIENT => $this->client_id === $user->id,
            ROLE_COMMERCIAL => $this->commercial_id === $user->id,
            ROLE_LIVREUR => $this->livraison?->livreur_id === $user->id,
            ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR => true,
            // Écran détail/suivi commande (app Fournisseur) — même périmètre
            // qu'estAccessibleConversationPar() (au moins une ligne sur un de
            // ses produits), utilisé jusqu'ici uniquement pour la discussion.
            ROLE_FOURNISSEUR => $this->lignes()->whereHas('produit', fn ($q) => $q->where('fournisseur_id', $user->id))->exists(),
            default => false,
        };
    }

    /**
     * Discussion commande (Espace Coordinateur) — périmètre plus étroit que
     * estAccessiblePar() : seuls fournisseur/commercial/coordinateur y
     * participent d'après le cahier des charges (ni client, ni livreur).
     */
    public function estAccessibleConversationPar(User $user): bool
    {
        return match ($user->type_utilisateur) {
            ROLE_ADMINISTRATEUR, ROLE_COORDINATEUR => true,
            ROLE_COMMERCIAL => $this->commercial_id === $user->id,
            ROLE_FOURNISSEUR => $this->lignes()->whereHas('produit', fn ($q) => $q->where('fournisseur_id', $user->id))->exists(),
            default => false,
        };
    }

    /**
     * App Commercial — le commercial corrige sa commande (nom, numéro, lieu,
     * date de livraison) tant qu'aucun livreur ne l'a prise en charge :
     * jamais en livraison, livrée ou annulée, ni une fois un livreur assigné.
     * Valable aussi après validation ou un suivi client (report, client
     * injoignable…) : c'est justement là qu'il faut corriger un numéro.
     */
    public function estModifiableParCommercial(User $user): bool
    {
        if ($user->type_utilisateur !== ROLE_COMMERCIAL || $this->commercial_id !== $user->id) {
            return false;
        }

        if (in_array($this->statut_commande, [STATUT_COMMANDE_EN_LIVRAISON, STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE], true)) {
            return false;
        }

        return $this->livraison?->livreur_id === null;
    }

    /**
     * App Commercial — suppression définitive, seulement tant que personne
     * n'a encore touché au statut : toujours « en attente », jamais validée,
     * et aucun changement de statut au journal (tous les chemins —
     * coordinateur, admin, commercial lui-même — y écrivent
     * ACTION_COMMANDE_STATUT_MODIFIE, même un aller-retour vers « en attente »).
     */
    public function estSupprimableParCommercial(User $user): bool
    {
        if ($user->type_utilisateur !== ROLE_COMMERCIAL || $this->commercial_id !== $user->id) {
            return false;
        }

        if ($this->statut_commande !== STATUT_COMMANDE_EN_ATTENTE || $this->coordinateur_id !== null || $this->livraison?->livreur_id !== null) {
            return false;
        }

        return ! JournalAudit::where('commande_id', $this->id)
            ->where('action', ACTION_COMMANDE_STATUT_MODIFIE)
            ->exists();
    }

    /** Commande programmée pas encore montrée à la coordination (voir CommandeTransmiseScope). */
    public function estEnAttenteDeTransmission(): bool
    {
        return $this->coordination_notifiee_le === null
            && $this->date_transmission !== null
            && $this->date_transmission->isFuture();
    }

    /**
     * "Carte invitation" : le parrain est crédité sur son portefeuille dès
     * que la commande de son filleul — portant sur un produit à livraison
     * physique (un ordinateur, publié par un fournisseur ou directement par
     * l'Admin), jamais une licence numérique — est livrée. Une seule fois
     * par commande. Partagé entre le flux normal (LivraisonController::livrer)
     * et l'override admin.
     */
    public function crediterParrainageSiEligible(): void
    {
        if (! $this->parrain_id || $this->parrainage_recompense_versee) {
            return;
        }

        $concerneUnOrdinateur = $this->lignes()
            ->whereHas('produit', fn ($q) => $q->where('type_livraison', TYPE_LIVRAISON_PHYSIQUE))
            ->exists();

        $privilegeParrainage = Privilege::where('type_privilege', TYPE_PRIVILEGE_PARRAINAGE)
            ->where('actif', true)
            ->first();

        if (! $concerneUnOrdinateur || ! $privilegeParrainage || ! $privilegeParrainage->valeur) {
            return;
        }

        $parrain = Client::find($this->parrain_id);
        $parrain->crediterPortefeuille(
            (float) $privilegeParrainage->valeur,
            "Parrainage — commande #{$this->id}",
            $this->id
        );

        $this->update(['parrainage_recompense_versee' => true]);
    }

    /**
     * Crédite chaque fournisseur concerné par cette commande (montant net de
     * sa commission, propre à chaque fournisseur) une seule fois — même
     * garde-fou d'idempotence que crediterParrainageSiEligible(). Les
     * produits publiés directement par l'Admin (sans fournisseur) n'ont pas
     * de commission à verser.
     */
    /**
     * Effacement définitif (commande de test, suppression d'un compte de test) :
     * stock rendu au catalogue si elle était en cours, commission du commercial
     * reprise, puis la commande et tout ce qui en dépend (lignes, livraison,
     * paiement, garanties, messages, vente boutique… en cascade).
     */
    public function effacerDefinitivement(): void
    {
        $this->loadMissing('lignes.produit');
        $id = $this->id;

        if (! in_array($this->statut_commande, [STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE], true)) {
            $this->lignes->each(fn ($ligne) => $ligne->produit?->increment('quantite_stock', $ligne->quantite));
        }

        $this->reprendreCommissionCommercialSiEligible();

        // Tables en RESTRICT d'abord, le reste part en cascade.
        DB::table('abonnements_garantix')->whereIn('ligne_commande_id', $this->lignes->pluck('id'))->delete();
        DB::table('notifications_ordispace')->whereIn('lien', ["/commande/{$id}", "/commandes/{$id}", "/mes-commandes/{$id}"])->delete();

        $this->delete();
    }

    public function crediterFournisseursSiEligible(): void
    {
        if ($this->commissions_fournisseurs_versees) {
            return;
        }

        $lignesParFournisseur = $this->lignes()->with('produit.fournisseur')->get()
            ->filter(fn (LigneCommande $ligne) => $ligne->produit && ! $ligne->produit->estPublieParAdmin())
            ->groupBy(fn (LigneCommande $ligne) => $ligne->produit->fournisseur_id);

        foreach ($lignesParFournisseur as $fournisseurId => $lignes) {
            $fournisseur = Fournisseur::find($fournisseurId);

            if (! $fournisseur) {
                continue;
            }

            // Nouveau flux (prix_partenaire_unitaire renseigné, produit publié
            // via l'écran de publication) : le fournisseur touche l'intégralité
            // de son prix partenaire, taux_commission ne s'applique plus — la
            // marge Ordi'Space vient de l'écart prix de vente/prix partenaire,
            // pas d'une ponction sur le fournisseur. Lignes historiques
            // (prix_partenaire_unitaire nul, produits publiés avant cette
            // fonctionnalité) : ancien calcul taux_commission inchangé.
            $lignesNouveauFlux = $lignes->filter(fn (LigneCommande $l) => $l->prix_partenaire_unitaire !== null);
            $lignesHistoriques = $lignes->filter(fn (LigneCommande $l) => $l->prix_partenaire_unitaire === null);

            $montantNouveauFlux = $lignesNouveauFlux->sum(fn (LigneCommande $l) => (float) $l->prix_partenaire_unitaire * $l->quantite);

            $montantBrutHistorique = $lignesHistoriques->sum(fn (LigneCommande $l) => (float) $l->prix_unitaire * $l->quantite);
            $montantNetHistorique = round($montantBrutHistorique * (1 - (float) $fournisseur->taux_commission / 100), 2);
            $commissionPrelevee = round($montantBrutHistorique - $montantNetHistorique, 2);

            $montantNet = round($montantNouveauFlux + $montantNetHistorique, 2);

            $fournisseur->crediterPortefeuille($montantNet, "Vente commande #{$this->id}", $this->id, $commissionPrelevee);
        }

        $this->update(['commissions_fournisseurs_versees' => true]);
    }

    /**
     * "Commande livrée" ("Mes paiements", app Commercial) — crédite la
     * commission du commercial PAR PRODUIT VENDU, selon son type (interne :
     * montant fixe ; indépendant : montant propre au produit, voir
     * App\Services\CommissionCommercial). Le montant est figé sur la commande
     * (commission_commercial) au moment du crédit. Idempotent (une seule
     * transaction "credit" par commande) pour rester correct même si la
     * commande repasse par "livrée" plusieurs fois (ex. correction de statut).
     * Le verrou sur le commercial + la contrainte unique (commande_id, type)
     * empêchent un double crédit si deux requêtes concurrentes passent toutes
     * les deux le premier exists() avant qu'aucune n'ait commité son insert.
     */
    public function crediterCommissionCommercialSiEligible(): void
    {
        if (! $this->commercial_id) {
            return;
        }

        if (TransactionPortefeuilleCommercial::where('commande_id', $this->id)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->exists()) {
            return;
        }

        // Autonome (ne suppose jamais que l'appelant a déjà chargé ces
        // relations) : appelé aussi bien depuis appliquerChangementStatut()
        // que directement depuis CommandeController::valider() (chemin
        // principal de validation, qui ne passe pas par cette méthode-là).
        $this->loadMissing('client.user', 'livraison.adresse.localite');

        try {
            DB::transaction(function () {
                $commercial = Commercial::where('user_id', $this->commercial_id)->lockForUpdate()->first();
                if (! $commercial) {
                    return;
                }

                // Revérifié sous verrou : la lecture précédente (ligne ~255)
                // n'était pas protégée contre une requête concurrente.
                if (TransactionPortefeuilleCommercial::where('commande_id', $this->id)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->exists()) {
                    return;
                }

                // Montant fixé par l'Admin (détail commande) : jamais recalculé.
                $montant = $this->commission_commercial_manuelle && $this->commission_commercial !== null
                    ? (float) $this->commission_commercial
                    : CommissionCommercial::calculer($this, $commercial);
                $this->forceFill(['commission_commercial' => $montant])->saveQuietly();

                if ($montant <= 0) {
                    return;
                }

                $commercial->crediterPortefeuille(
                    $montant, 'Commande livrée', $this->id, $this->nomClientPourPortefeuille(), $this->localitePourPortefeuille()
                );
            });
        } catch (\Illuminate\Database\QueryException $e) {
            // Dernier filet : contrainte unique (commande_id, type) violée par
            // une requête concurrente qui a gagné la course — déjà crédité.
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
    }

    /**
     * "Commande annulée" — reprise de la commission déjà créditée (commande
     * validée, puis finalement annulée). Distinct de "Retrait effectué"
     * (Admin\RetraitController::valider()) : ce libellé-là est réservé au
     * vrai retrait Mobile Money demandé par le commercial — jamais utilisé
     * ici, pour ne pas laisser croire à un retrait réel. Pas de
     * double-reprise si déjà fait (même protection verrou + contrainte
     * unique qu'au crédit, voir crediterCommissionCommercialSiEligible()).
     */
    public function reprendreCommissionCommercialSiEligible(): void
    {
        if (! $this->commercial_id) {
            return;
        }

        $credit = TransactionPortefeuilleCommercial::where('commande_id', $this->id)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->first();
        if (! $credit) {
            return;
        }

        if (TransactionPortefeuilleCommercial::where('commande_id', $this->id)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->exists()) {
            return;
        }

        $this->loadMissing('client.user', 'livraison.adresse.localite');

        try {
            DB::transaction(function () use ($credit) {
                $commercial = Commercial::where('user_id', $this->commercial_id)->lockForUpdate()->first();
                if (! $commercial) {
                    return;
                }

                if (TransactionPortefeuilleCommercial::where('commande_id', $this->id)->where('type', TYPE_TRANSACTION_PORTEFEUILLE_DEBIT)->exists()) {
                    return;
                }

                // Montant réellement acquis : le crédit initial, corrigé des
                // éventuels ajustements de l'Admin (voir modifierCommissionCommercial()).
                $montant = $this->commission_commercial !== null ? (float) $this->commission_commercial : (float) $credit->montant;
                if ($montant <= 0) {
                    return;
                }

                $commercial->debiterPortefeuille($montant, 'Commande annulée', $this->id, $this->nomClientPourPortefeuille(), $this->localitePourPortefeuille());
            });
        } catch (\Illuminate\Database\QueryException $e) {
            if ($e->getCode() !== '23000') {
                throw $e;
            }
        }
    }

    /**
     * Détail commande (Admin) : où en est la commission du commercial.
     * - `montant` : montant figé (crédité ou fixé par l'Admin), sinon calculé ;
     * - `calculee` : ce que donnerait le barème (par produit vendu) ;
     * - `creditee` : déjà versée sur le portefeuille du commercial ;
     * - `reprise` : reprise après annulation/suppression (plus modifiable).
     */
    public function etatCommissionCommercial(): array
    {
        $commercial = $this->commercial_id ? Commercial::where('user_id', $this->commercial_id)->first() : null;
        $types = $this->commercial_id
            ? TransactionPortefeuilleCommercial::where('commande_id', $this->id)->pluck('type')->all()
            : [];
        $creditee = in_array(TYPE_TRANSACTION_PORTEFEUILLE_CREDIT, $types, true);
        $reprise = in_array(TYPE_TRANSACTION_PORTEFEUILLE_DEBIT, $types, true);

        $raison = match (true) {
            ! $commercial => 'Aucun commercial n\'est lié à cette commande.',
            $commercial->estAgentIa() => 'La commande a été prise par l\'agent IA : pas de commission.',
            $reprise => 'La commission a été reprise au commercial (commande annulée).',
            default => null,
        };

        return [
            'applicable' => $commercial !== null && ! $commercial->estAgentIa(),
            'montant' => $commercial && ! $commercial->estAgentIa() ? CommissionCommercial::montant($this, $commercial) : 0.0,
            'calculee' => $commercial && ! $commercial->estAgentIa() ? CommissionCommercial::calculer($this, $commercial) : 0.0,
            'manuelle' => (bool) $this->commission_commercial_manuelle,
            'creditee' => $creditee && ! $reprise,
            'reprise' => $reprise,
            'categorie_commercial' => $commercial?->categorie_commercial,
            'solde_portefeuille' => $commercial ? (float) $commercial->solde_portefeuille : null,
            'modifiable' => $raison === null,
            'raison' => $raison,
        ];
    }

    /**
     * L'Admin fixe la commission du commercial pour cette commande.
     * - Pas encore créditée : le montant est retenu et sera versé tel quel à
     *   la livraison (ou tout de suite si la commande est déjà livrée).
     * - Déjà créditée : le portefeuille du commercial est ajusté de la
     *   différence (écriture « Ajustement commission », hors contrainte
     *   unique commande/type) ; une baisse ne peut pas rendre le solde négatif.
     * - Reprise (annulée) ou agent IA : refusé.
     *
     * @return float écart appliqué au portefeuille (0 si rien n'était encore crédité)
     */
    public function modifierCommissionCommercial(float $montant): float
    {
        $montant = round($montant, 2);
        $etat = $this->etatCommissionCommercial();
        if (! $etat['modifiable']) {
            throw ValidationException::withMessages(['montant' => $etat['raison']]);
        }

        $this->loadMissing('client.user', 'livraison.adresse.localite');

        $ecart = DB::transaction(function () use ($montant) {
            $commercial = Commercial::where('user_id', $this->commercial_id)->lockForUpdate()->firstOrFail();
            $types = TransactionPortefeuilleCommercial::where('commande_id', $this->id)->pluck('type')->all();
            if (in_array(TYPE_TRANSACTION_PORTEFEUILLE_DEBIT, $types, true)) {
                throw ValidationException::withMessages(['montant' => 'La commission a été reprise au commercial (commande annulée).']);
            }

            $ecart = 0.0;
            if (in_array(TYPE_TRANSACTION_PORTEFEUILLE_CREDIT, $types, true)) {
                $ancien = (float) ($this->commission_commercial ?? TransactionPortefeuilleCommercial::where('commande_id', $this->id)
                    ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)->value('montant'));
                $ecart = round($montant - $ancien, 2);

                if ($ecart < 0 && (float) $commercial->solde_portefeuille + $ecart < 0) {
                    throw ValidationException::withMessages(['montant' => sprintf(
                        'Le portefeuille du commercial (%s F) ne permet pas de lui reprendre %s F : il a déjà retiré cet argent.',
                        number_format((float) $commercial->solde_portefeuille, 0, ',', ' '),
                        number_format(-$ecart, 0, ',', ' '),
                    )]);
                }

                // commande_id laissé vide : la contrainte unique (commande_id, type)
                // n'admet qu'un crédit et un débit par commande ; le numéro est dans le libellé.
                $libelle = "Ajustement commission commande n°{$this->id}";
                $ecriture = match (true) {
                    $ecart > 0 => $commercial->crediterPortefeuille($ecart, $libelle, null, $this->nomClientPourPortefeuille(), $this->localitePourPortefeuille()),
                    $ecart < 0 => $commercial->debiterPortefeuille(-$ecart, $libelle, null, $this->nomClientPourPortefeuille(), $this->localitePourPortefeuille()),
                    default => null,
                };
                // Rattachée à la commande pour la comptabilité (hors contrainte unique commande/type).
                $ecriture?->forceFill(['commande_ajustee_id' => $this->id])->save();
            }

            $this->forceFill(['commission_commercial' => $montant, 'commission_commercial_manuelle' => true])->saveQuietly();
            $this->repartirCommissionSurColisStock($montant);

            return $ecart;
        });

        // Déjà livrée mais rien n'avait été versé (commission à 0 au barème) :
        // le montant fixé est crédité maintenant.
        if ($this->statut_commande === STATUT_COMMISSION_COMMERCIAL_CREDITEE) {
            $this->crediterCommissionCommercialSiEligible();
        }

        return $ecart;
    }

    /** Module Stock : la marge réelle des colis de la commande suit la nouvelle commission. */
    private function repartirCommissionSurColisStock(float $total): void
    {
        $colis = \App\Models\Stock\StockColis::where('commande_id', $this->id)->orderBy('id')->get();
        if ($colis->isEmpty()) {
            return;
        }

        $part = floor($total / $colis->count() * 100) / 100;
        foreach ($colis->values() as $i => $c) {
            $nouvelle = $i === $colis->count() - 1 ? round($total - $part * ($colis->count() - 1), 2) : $part;
            $ancienne = (float) ($c->commission_commercial ?? 0);
            $c->commission_commercial = $nouvelle;
            if ($c->marge_reelle !== null) {
                $c->marge_reelle = round($c->marge_reelle - ($nouvelle - $ancienne), 2);
            }
            $c->save();
        }
    }

    private function nomClientPourPortefeuille(): ?string
    {
        $nom = trim(($this->client?->user?->prenom ?? '').' '.($this->client?->user?->nom ?? ''));

        return $nom !== '' ? $nom : null;
    }

    private function localitePourPortefeuille(): ?string
    {
        return $this->livraison?->adresse?->localite?->nom;
    }

    /**
     * Effets de bord partagés d'un changement de statut forcé — extrait de
     * l'override Admin (Api\Admin\CommandeController::changerStatut()) pour
     * être réutilisé par le nouveau point d'entrée Coordinateur (liberté
     * totale de statut, voir Api\CommandeController::changerStatut()).
     * `$coordinateurId` n'est attribué que si la cible est "validee" et que
     * l'appelant est réellement le responsable de cette validation — laissé
     * à `null` pour ne rien attribuer (ex: override admin sans lien direct).
     */
    /**
     * Suivi du client (Admin/Coordinateur) avant le changement de statut :
     * enregistre le motif (et la nouvelle date si la livraison est
     * reportée), décale la date de livraison prévue, et publie le motif dans
     * la discussion de la commande pour que le commercial le voie. À
     * appeler AVANT appliquerChangementStatut() : les notifications
     * (CommandeObserver) lisent motif et date sur la commande.
     */
    public function enregistrerSuiviClient(string $cible, ?string $motif, ?\Illuminate\Support\Carbon $dateReport, ?int $acteurId): void
    {
        $estSuivi = in_array($cible, STATUTS_COMMANDE_SUIVI_CLIENT, true);
        // « Client joint » : la commande sort du suivi (injoignable, numéro
        // incorrect, report) et revient en attente — le commercial doit le savoir.
        $clientJoint = $cible === STATUT_COMMANDE_EN_ATTENTE
            && in_array($this->statut_commande, STATUTS_COMMANDE_SUIVI_CLIENT, true);
        $motif = $motif !== null && trim($motif) !== '' ? trim($motif) : null;
        $dateReport = $cible === STATUT_COMMANDE_REPORTEE ? $dateReport : null;
        // Annulation motivée (panneau « Suivi du client » de l'Admin) : le
        // motif est gardé sur la commande et envoyé au commercial.
        $annulationMotivee = $cible === STATUT_COMMANDE_ANNULEE && $motif !== null;

        $this->forceFill([
            'motif_statut' => $estSuivi || $annulationMotivee ? $motif : null,
            'date_report' => $dateReport,
        ])->save();

        if ($dateReport && $this->livraison) {
            $this->livraison->update(['date_livraison_prevue' => $dateReport]);
        }

        if ($clientJoint) {
            // Publié dans la discussion : MessageObserver notifie le commercial.
            Message::create([
                'commande_id' => $this->id,
                'auteur_id' => $acteurId,
                'type' => TYPE_MESSAGE_TEXTE,
                'contenu' => 'Client joint : la commande revient en attente de traitement.'.($motif ? " Commentaire : {$motif}" : ''),
                'date_envoi' => now(),
            ]);

            return;
        }

        if (! $estSuivi && ! $annulationMotivee) {
            return;
        }

        $libelle = match ($cible) {
            STATUT_COMMANDE_ANNULEE => 'Commande annulée',
            STATUT_COMMANDE_REPORTEE => 'Livraison reportée'.($dateReport ? ' au '.$dateReport->locale('fr')->translatedFormat('l j F Y à H\\hi') : ''),
            STATUT_COMMANDE_CLIENT_INJOIGNABLE => 'Client injoignable',
            default => 'Numéro incorrect',
        };

        Message::create([
            'commande_id' => $this->id,
            'auteur_id' => $acteurId,
            'type' => TYPE_MESSAGE_TEXTE,
            'contenu' => $libelle.'.'.($motif ? " Motif : {$motif}" : ''),
            'date_envoi' => now(),
        ]);
    }

    public function appliquerChangementStatut(string $cible, ?int $livreurId = null, ?int $coordinateurId = null): void
    {
        $this->loadMissing('livraison.adresse.localite', 'lignes.produit', 'client.user');

        DB::transaction(function () use ($cible, $livreurId, $coordinateurId) {
            if ($cible === STATUT_COMMANDE_ANNULEE && $this->statut_commande !== STATUT_COMMANDE_ANNULEE) {
                foreach ($this->lignes as $ligne) {
                    $ligne->produit?->increment('quantite_stock', $ligne->quantite);
                }

                // Le livreur a déjà le colis en main (mission acceptée, en
                // route) : la livraison est marquée échouée et signalée pour
                // un retour physique au dépôt — cf. écran "Les Missions".
                if ($this->livraison?->livreur_id && $this->livraison->statut_livraison === STATUT_LIVRAISON_EN_COURS) {
                    $this->livraison->update([
                        'statut_livraison' => STATUT_LIVRAISON_ECHOUEE,
                        'retour_necessaire' => true,
                        'statut_retour' => STATUT_RETOUR_LIVRAISON_EN_COURS,
                    ]);
                }

                // "Commande annulée" ("Mes paiements", app Commercial) : la
                // commande avait déjà crédité une commission (validée avant
                // d'être annulée) — on la reprend, une seule fois.
                $this->reprendreCommissionCommercialSiEligible();
            }

            if ($cible === STATUT_COMMANDE_VALIDEE) {
                $this->update([
                    'coordinateur_id' => $this->coordinateur_id ?? $coordinateurId,
                    'date_validation' => $this->date_validation ?? now(),
                ]);
                // Pas de commission ici : elle est créditée à la livraison
                // (CommandeObserver, STATUT_COMMISSION_COMMERCIAL_CREDITEE).
            }

            if ($cible === STATUT_COMMANDE_EN_PREPARATION) {
                $this->livraison?->update(['statut_livraison' => STATUT_LIVRAISON_EN_ATTENTE_LIVREUR]);
            }

            if ($cible === STATUT_COMMANDE_EN_LIVRAISON) {
                // 'assignee' (pas 'en_cours' directement) : le livreur doit
                // accepter la mission avant qu'elle ne devienne active — voir
                // LivraisonController::accepter(). date_prise_en_charge n'est
                // posée qu'à ce moment-là, plus ici.
                $this->livraison?->update([
                    'livreur_id' => $livreurId,
                    'statut_livraison' => STATUT_LIVRAISON_ASSIGNEE,
                ]);
            }

            if ($cible === STATUT_COMMANDE_LIVREE) {
                $this->livraison?->update([
                    'statut_livraison' => STATUT_LIVRAISON_LIVREE,
                    'date_livraison_effective' => now(),
                ]);
                Garantie::genererPourCommande($this);
                $this->crediterParrainageSiEligible();
                $this->crediterFournisseursSiEligible();
            }

            $this->update(['statut_commande' => $cible]);
        });
    }

    /**
     * Instantané des infos affichables d'une commande (produit, client,
     * livraison, détail prix, bonus) — même forme que le payload figé dans
     * le message système "commande_creee" (voir CommandeController::
     * publierMessageCommandeCreee()), mais calculé à la demande pour
     * toujours refléter l'état courant (utilisé par show() pour l'écran
     * détail Coordinateur). Suppose `lignes.produit.images`, `client.user`
     * et `livraison.adresse.localite` déjà chargés par l'appelant.
     */
    public function versApercu(): array
    {
        $ligne = $this->lignes->first();
        $produit = $ligne?->produit;
        $adresse = $this->livraison?->adresse;

        return [
            'nom_produit' => $produit?->nom_produit,
            'photo' => $produit?->images->first()?->url_image,
            'prix_produit' => (float) $this->montant_total,
            'nom_client' => trim(($this->client?->user?->prenom ?? '').' '.($this->client?->user?->nom ?? '')),
            'telephone' => $this->client?->user?->telephone,
            'zone_livraison' => $adresse?->libelleZone(),
            'date_livraison_prevue' => $this->livraison?->date_livraison_prevue,
            'frais_livraison' => (float) $this->frais_livraison,
            'remise' => (float) $this->montant_remise,
            'total' => $this->montantNet(),
            'bonus_offerts' => $this->bonus_offerts,
            'notes' => $this->notes,
        ];
    }
}
