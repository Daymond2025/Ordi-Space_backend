<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\AcompteConfirmation;
use App\Models\Commande;
use App\Models\Coordinateur;
use App\Models\JournalAudit;
use App\Models\Localite;
use App\Models\Produit;
use App\Models\User;
use App\Services\NotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CommandeController extends Controller
{
    /**
     * Onglet "Commandes" de l'Admin : TOUTES les commandes de la plateforme,
     * quelle que soit leur origine (app client, commercial, Espace
     * Coordinateur, lien/vitrine/QR d'un livreur), plus récentes d'abord.
     *
     * Filtres : `statut` (n'importe quel statut de commande), `origine`
     * ("boutique" = apportée par un livreur, "directe" = toutes les autres) et
     * `q` (numéro de commande, nom ou téléphone du client, nom du produit).
     * Les compteurs par statut portent sur l'ensemble, pas sur la liste
     * filtrée, pour alimenter les onglets.
     */
    public function index(Request $request): JsonResponse
    {
        $statuts = [
            STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_VALIDEE, STATUT_COMMANDE_EN_PREPARATION, STATUT_COMMANDE_EN_LIVRAISON,
            STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE, STATUT_COMMANDE_REPORTEE, STATUT_COMMANDE_CLIENT_INJOIGNABLE,
            STATUT_COMMANDE_NUMERO_INCORRECT,
        ];

        $data = $request->validate([
            'statut' => ['nullable', Rule::in($statuts)],
            'origine' => ['nullable', Rule::in(['boutique', 'directe'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $parStatut = array_fill_keys($statuts, 0);
        foreach (Commande::selectRaw('statut_commande, count(*) as nombre')->groupBy('statut_commande')->pluck('nombre', 'statut_commande') as $statut => $nombre) {
            $parStatut[$statut] = (int) $nombre;
        }

        $terme = trim($data['q'] ?? '');

        $commandes = Commande::with(['client.user', 'lignes.produit.images', 'commercial.user:id,nom,prenom', 'creePar:id,nom,prenom,type_utilisateur', 'canalVente', 'venteBoutique.livreur:id,nom,prenom', 'livraison.livreur.user:id,nom,prenom', 'livraison.adresse.localite', 'paiement', 'acompte'])
            ->when($data['statut'] ?? null, fn ($q, $statut) => $q->where('statut_commande', $statut))
            ->when(($data['origine'] ?? null) === 'boutique', fn ($q) => $q->whereHas('venteBoutique'))
            ->when(($data['origine'] ?? null) === 'directe', fn ($q) => $q->whereDoesntHave('venteBoutique'))
            ->when($terme !== '', function ($q) use ($terme) {
                $q->where(function ($q) use ($terme) {
                    if (ctype_digit($terme)) {
                        $q->orWhere('id', (int) $terme);
                    }
                    $q->orWhereHas('client.user', fn ($u) => $u->where('nom', 'like', "%{$terme}%")
                        ->orWhere('prenom', 'like', "%{$terme}%")
                        ->orWhere('telephone', 'like', "%{$terme}%"))
                        ->orWhereHas('lignes.produit', fn ($p) => $p->where('nom_produit', 'like', "%{$terme}%"));
                });
            })
            ->latest('id')
            ->paginate(paginate_per_page($request))
            ->through(function (Commande $commande) {
                $client = $commande->client?->user;
                $vente = $commande->venteBoutique;
                $livreurLivraison = $commande->livraison?->livreur?->user;
                $adresse = $commande->livraison?->adresse;

                return [
                    'id' => $commande->id,
                    'date' => $commande->date_commande,
                    'statut_commande' => $commande->statut_commande,
                    'client' => trim(($client?->prenom ?? '').' '.($client?->nom ?? '')),
                    'client_telephone' => $client?->telephone,
                    'nom_produit' => $commande->lignes->first()?->produit?->nom_produit,
                    // Photo du premier produit : vignette de la liste des commandes.
                    'photo' => $commande->lignes->first()?->produit?->images->first()?->url_image,
                    'quantite' => (int) $commande->lignes->sum('quantite'),
                    'nombre_lignes' => $commande->lignes->count(),
                    'commercial' => $commande->commercial?->user
                        ? trim(($commande->commercial->user->prenom ?? '').' '.($commande->commercial->user->nom ?? ''))
                        : null,
                    // Vendue par un coordinateur (ou un admin) depuis son application.
                    'vendue_par' => in_array($commande->creePar?->type_utilisateur, [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR], true)
                        ? ['nom' => trim(($commande->creePar->prenom ?? '').' '.$commande->creePar->nom), 'role' => $commande->creePar->type_utilisateur]
                        : null,
                    'montant_total' => (float) $commande->montant_total,
                    // Suivi du client : motif (injoignable, report…) et nouvelle date de livraison.
                    'motif_statut' => $commande->motif_statut,
                    'date_report' => $commande->date_report,
                    'total_a_payer' => $commande->montantNet(),
                    'canal' => $commande->canalVente?->nom_canal,
                    'origine' => $vente ? 'boutique' : 'directe',
                    // Vendeur (livreur qui a apporté la vente) et canal d'arrivée : manuelle, lien ou QR.
                    'vendeur' => $vente ? trim(($vente->livreur->prenom ?? '').' '.($vente->livreur->nom ?? '')) : null,
                    'vendeur_id' => $vente?->livreur_id,
                    'source' => $vente?->source,
                    // Date et lieu de livraison, visibles dès la liste (sans ouvrir le détail).
                    'livraison' => $commande->livraison ? [
                        'date_prevue' => $commande->livraison->date_livraison_prevue,
                        'date_effective' => $commande->livraison->date_livraison_effective,
                        'localite' => $lieu = $adresse?->localite?->nom ?? $adresse?->ville,
                        // La rue reprend souvent le nom de la commune : pas de doublon.
                        'precision' => trim(implode(', ', array_filter([
                            $adresse?->rue && mb_strtolower(trim($adresse->rue)) !== mb_strtolower((string) $lieu) ? $adresse->rue : null,
                            $adresse?->precision_lieu,
                        ]))) ?: null,
                    ] : null,
                    'livreur' => $livreurLivraison ? trim(($livreurLivraison->prenom ?? '').' '.($livreurLivraison->nom ?? '')) : null,
                    'statut_paiement' => $commande->paiement?->statut_paiement,
                    // Confirmation payée en ligne (page acheteur) : montant non remboursable, déduit du reliquat du client.
                    'confirmation' => $commande->acompte ? [
                        'montant' => $commande->acompte->montant,
                        'statut' => $commande->acompte->statut,
                        'date' => $commande->acompte->date_paiement,
                    ] : null,
                    'reliquat' => $commande->reliquat(),
                ];
            });

        return $this->success([
            'stats' => [
                'par_statut' => $parStatut,
                'total' => array_sum($parStatut),
            ],
            'commandes' => $commandes,
        ]);
    }

    /**
     * Suivi des paiements de confirmation (page acheteur) : ceux qui ont abouti (et donné une
     * commande), ceux qui attendent Wave, ceux qui ont échoué ou ont été abandonnés, et les
     * anomalies — payés mais commande impossible à créer (stock épuisé entre-temps), à traiter
     * à la main puisque l'argent est déjà encaissé et non remboursable.
     * Filtre `statut` : en_attente, confirme, echoue, anomalie ; `q` : nom, téléphone ou n° de commande.
     */
    public function confirmations(Request $request): JsonResponse
    {
        $data = $request->validate([
            'statut' => ['nullable', Rule::in([STATUT_PAIEMENT_EN_ATTENTE, STATUT_PAIEMENT_CONFIRME, STATUT_PAIEMENT_ECHOUE, 'anomalie'])],
            'q' => ['nullable', 'string', 'max:100'],
        ]);

        $anomalie = fn ($q) => $q->where('statut', STATUT_PAIEMENT_CONFIRME)->whereNull('commande_id');

        $stats = [
            'en_attente' => AcompteConfirmation::where('statut', STATUT_PAIEMENT_EN_ATTENTE)->count(),
            'confirme' => AcompteConfirmation::where('statut', STATUT_PAIEMENT_CONFIRME)->count(),
            'echoue' => AcompteConfirmation::where('statut', STATUT_PAIEMENT_ECHOUE)->count(),
            'anomalie' => AcompteConfirmation::where($anomalie)->count(),
            'encaisse' => (int) AcompteConfirmation::where('statut', STATUT_PAIEMENT_CONFIRME)->sum('montant'),
        ];

        $terme = trim($data['q'] ?? '');

        $page = AcompteConfirmation::query()
            ->when(($data['statut'] ?? null) === 'anomalie', $anomalie)
            ->when($data['statut'] ?? null, fn ($q, $statut) => $statut === 'anomalie' ? $q : $q->where('statut', $statut))
            ->when($terme !== '', function ($q) use ($terme) {
                $q->where(function ($q) use ($terme) {
                    if (ctype_digit($terme)) {
                        $q->orWhere('commande_id', (int) $terme);
                    }
                    $q->orWhere('donnees', 'like', "%{$terme}%");
                });
            })
            ->latest('id')
            ->paginate(paginate_per_page($request));

        $produits = Produit::whereIn('id', $page->pluck('donnees.produit_id'))->pluck('nom_produit', 'id');
        $vendeurs = User::whereIn('id', $page->pluck('donnees.vendeur_id'))->get(['id', 'nom', 'prenom'])->keyBy('id');
        $localites = Localite::whereIn('id', $page->pluck('donnees.acheteur.localite_id'))->pluck('nom', 'id');

        $lignes = $page->through(function (AcompteConfirmation $acompte) use ($produits, $vendeurs, $localites) {
            $donnees = $acompte->donnees;
            $acheteur = $donnees['acheteur'];
            $vendeur = $vendeurs[$donnees['vendeur_id']] ?? null;

            return [
                'id' => $acompte->id,
                'date' => $acompte->created_at,
                'statut' => $acompte->statut,
                'montant' => $acompte->montant,
                'date_paiement' => $acompte->date_paiement,
                'anomalie' => $acompte->estAnomalie(),
                'erreur' => $acompte->erreur,
                'commande_id' => $acompte->commande_id,
                'client' => trim(($acheteur['prenom'] ?? '').' '.$acheteur['nom']),
                'client_telephone' => $acheteur['telephone'],
                'nom_produit' => $produits[$donnees['produit_id']] ?? null,
                'quantite' => (int) $donnees['quantite'],
                'localite' => $localites[$acheteur['localite_id']] ?? null,
                'vendeur' => $vendeur ? trim(($vendeur->prenom ?? '').' '.($vendeur->nom ?? '')) : null,
                'source' => $donnees['source'],
            ];
        });

        return $this->success(['stats' => $stats, 'confirmations' => $lignes]);
    }

    /**
     * Fiche complète d'une commande pour la page "Détails commande" de
     * l'admin : produit, statut, paiement et les 3 acteurs du parcours
     * (commercial, fournisseur(s), livreur).
     */
    public function show(Commande $commande): JsonResponse
    {
        $commande->load([
            'client.user',
            'commercial.user',
            'coordinateur.user',
            'creePar:id,nom,prenom,telephone,type_utilisateur',
            'canalVente',
            'lignes.produit.images',
            'lignes.produit.categorie',
            'lignes.produit.fournisseur.user',
            'lignes.garantie',
            'livraison.livreur.user',
            'livraison.adresse.localite',
            'paiement',
            'acompte',
            'privilege',
            'parrain.user',
        ]);
        $commande->setAttribute('reliquat', $commande->reliquat());

        // Détail complet pour l'Admin : total net, lieu lisible, photo de
        // preuve et historique des actions (journal), en un seul appel.
        $commande->setAttribute('montant_net', $commande->montantNet());
        $commande->setAttribute('zone_livraison', $commande->livraison?->adresse?->libelleZone());
        $preuve = $commande->livraison?->preuve_livraison;
        $commande->setAttribute('preuve_livraison_url', $preuve ? Storage::disk(IMAGE_PRODUIT_DISQUE)->url($preuve) : null);
        $commande->setAttribute('commission', $commande->etatCommissionCommercial());
        $commande->setAttribute('historique', JournalAudit::where('commande_id', $commande->id)
            ->with('acteur:id,nom,prenom,type_utilisateur')
            ->orderBy('date_heure')
            ->get(['id', 'action', 'details', 'date_heure', 'acteur_id']));

        return $this->success($commande);
    }

    /**
     * Détail commande : l'Admin voit et corrige la commission du commercial.
     * Le portefeuille du commercial est ajusté si elle était déjà créditée
     * (voir Commande::modifierCommissionCommercial()) et il en est notifié.
     */
    public function modifierCommission(Request $request, Commande $commande): JsonResponse
    {
        $data = $request->validate([
            'montant' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'motif' => ['nullable', 'string', 'max:500'],
        ]);

        $avant = $commande->etatCommissionCommercial()['montant'];
        $ecart = $commande->modifierCommissionCommercial((float) $data['montant']);
        $apres = (float) $commande->commission_commercial;
        $motif = trim((string) ($data['motif'] ?? ''));
        $f = fn (float $v) => number_format($v, 0, ',', ' ').' F';

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_COMMISSION_MODIFIEE,
            'commande',
            "Commission du commercial sur la commande n°{$commande->id} : {$f($avant)} → {$f($apres)} (administrateur)."
                .($motif !== '' ? " Motif : {$motif}." : ''),
            commandeId: $commande->id,
            donnees: ['commission_avant' => $avant, 'commission_apres' => $apres, 'ecart_portefeuille' => $ecart],
        );

        if ($avant !== $apres) {
            $contenu = "Votre commission sur la commande n°{$commande->id} passe de {$f($avant)} à {$f($apres)}."
                .($ecart > 0 ? " {$f($ecart)} ont été ajoutés à votre portefeuille." : '')
                .($ecart < 0 ? " {$f(-$ecart)} ont été retirés de votre portefeuille." : '')
                .($motif !== '' ? " Motif : {$motif}" : '');
            NotificationService::notifier(
                NotificationService::commercialDe($commande),
                'commission_modifiee',
                'Commission modifiée',
                $contenu,
                "/commande/{$commande->id}",
            );
        }

        return $this->success(['commission' => $commande->fresh()->etatCommissionCommercial(), 'ecart_portefeuille' => $ecart]);
    }

    /**
     * Override admin : force une transition de statut sans passer par
     * l'acteur normalement responsable (coordinateur/fournisseur/livreur).
     * Utile pour débloquer une commande quand cet acteur n'a pas agi.
     * Rejoue les mêmes effets de bord que le flux normal (génération de
     * garantie, crédit de parrainage, restockage à l'annulation) pour ne
     * pas laisser les données incohérentes.
     */
    public function changerStatut(Request $request, Commande $commande): JsonResponse
    {
        $data = $request->validate([
            'statut_commande' => ['required', Rule::in([
                STATUT_COMMANDE_EN_ATTENTE,
                STATUT_COMMANDE_VALIDEE,
                STATUT_COMMANDE_EN_PREPARATION,
                STATUT_COMMANDE_EN_LIVRAISON,
                STATUT_COMMANDE_LIVREE,
                STATUT_COMMANDE_ANNULEE,
                // Suivi du client (joindre le client, prendre sa disponibilité).
                STATUT_COMMANDE_REPORTEE,
                STATUT_COMMANDE_CLIENT_INJOIGNABLE,
                STATUT_COMMANDE_NUMERO_INCORRECT,
            ])],
            'livreur_id' => ['required_if:statut_commande,'.STATUT_COMMANDE_EN_LIVRAISON, 'nullable', 'exists:livreurs,user_id'],
            'motif' => ['nullable', 'string', 'max:500'],
            'date_report' => ['nullable', 'date', 'after:now'],
            ...\App\Services\Comptabilite\FraisCommande::REGLES,
        ]);

        $nouveauStatut = $data['statut_commande'];

        // coordinateur_id référence la table coordinateurs : on ne l'attribue
        // à l'admin que s'il est lui-même coordinateur, sinon on le laisse
        // tel quel (override sans acteur assigné).
        $adminEstCoordinateur = Coordinateur::where('user_id', $request->user()->id)->exists();

        DB::transaction(function () use ($commande, $nouveauStatut, $data, $request, $adminEstCoordinateur) {
            $commande->enregistrerSuiviClient(
                $nouveauStatut,
                $data['motif'] ?? null,
                isset($data['date_report']) ? \Illuminate\Support\Carbon::parse($data['date_report']) : null,
                $request->user()->id,
            );
            $commande->appliquerChangementStatut(
                $nouveauStatut,
                livreurId: $data['livreur_id'] ?? null,
                coordinateurId: $adminEstCoordinateur ? $request->user()->id : null,
            );
            // Frais confirmés pour la comptabilité (« Livré et payé » ou annulation).
            if (! empty($data['frais']) && in_array($nouveauStatut, [STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE], true)) {
                \App\Services\Comptabilite\FraisCommande::enregistrer($commande, $data['frais']);
            }
        });

        JournalAudit::enregistrer(
            $commande->client_id,
            ACTION_COMMANDE_STATUT_MODIFIE,
            'commande',
            "Statut de la commande n°{$commande->id} changé à « {$nouveauStatut} » par un administrateur."
                .(($data['motif'] ?? null) ? " Motif : {$data['motif']}." : ''),
            commandeId: $commande->id,
            donnees: ['statut_apres' => $nouveauStatut],
        );

        return $this->success($commande->fresh(['livraison.livreur.user', 'lignes.garantie']));
    }

    /**
     * Suppression DÉFINITIVE d'une commande par l'Admin (commandes de test,
     * d'étude…) : la commande et tout ce qui lui est rattaché — lignes,
     * livraison, paiement, garanties, discussion, vente boutique — ainsi que
     * les notifications qui pointent vers elle. Irréversible.
     *
     * - `confirmation` doit reprendre le numéro de la commande (garde-fou
     *   contre un clic malheureux) ;
     * - le stock encore réservé (commande ni livrée ni annulée) est rendu ;
     * - la commission déjà créditée au commercial lui est reprise (comme pour
     *   une annulation) : il ne garde pas d'argent pour une commande effacée ;
     * - refusée si de l'argent a circulé ailleurs (fournisseur payé, prime de
     *   parrainage versée, paiement de confirmation encaissé) : ces écritures
     *   restent nécessaires à la comptabilité.
     */
    public function supprimer(Request $request, int $commande): JsonResponse
    {
        $commande = Commande::withoutGlobalScopes()->with(['lignes.produit', 'acompte'])->findOrFail($commande);

        $request->validate([
            'confirmation' => ['required', 'in:'.$commande->id],
        ], [
            'confirmation.in' => 'Saisissez le numéro de la commande pour confirmer la suppression.',
        ]);

        $bloquants = array_filter([
            $commande->commissions_fournisseurs_versees ? 'le fournisseur a déjà été payé' : null,
            $commande->parrainage_recompense_versee ? 'la prime de parrainage a déjà été versée' : null,
            $commande->acompte?->statut === 'confirme' ? 'le client a payé sa confirmation en ligne' : null,
        ]);
        if ($bloquants !== []) {
            throw ValidationException::withMessages([
                'commande' => ['Suppression impossible : '.implode(', ', $bloquants).'. Cette commande reste nécessaire à la comptabilité ; annulez-la plutôt.'],
            ]);
        }

        $id = $commande->id;
        $resume = trim(($commande->lignes->first()?->produit?->nom_produit ?? 'commande').' — '.$commande->statut_commande);

        DB::transaction(function () use ($commande, $id) {
            // Stock réservé par une commande en cours : rendu au catalogue.
            if (! in_array($commande->statut_commande, [STATUT_COMMANDE_LIVREE, STATUT_COMMANDE_ANNULEE], true)) {
                $commande->lignes->each(fn ($ligne) => $ligne->produit?->increment('quantite_stock', $ligne->quantite));
            }

            $commande->reprendreCommissionCommercialSiEligible();

            // Tables en RESTRICT d'abord, le reste part en cascade (lignes,
            // livraison, paiement, garanties, messages, vente boutique…).
            DB::table('abonnements_garantix')->whereIn('ligne_commande_id', $commande->lignes->pluck('id'))->delete();
            DB::table('notifications_ordispace')->whereIn('lien', ["/commande/{$id}", "/commandes/{$id}", "/mes-commandes/{$id}"])->delete();

            $commande->delete();
        });

        JournalAudit::enregistrer(
            $request->user()->id,
            'commande_supprimee',
            'commande',
            "Commande n°{$id} ({$resume}) supprimée définitivement par un administrateur.",
            acteurId: $request->user()->id,
        );
        Log::info("Commande #{$id} supprimée définitivement par l'administrateur #{$request->user()->id}.");

        return $this->success(['id' => $id]);
    }
}
