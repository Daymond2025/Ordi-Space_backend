<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Produit\StoreProduitRequest;
use App\Http\Requests\Produit\ValiderProduitRequest;
use App\Models\AchatExterne;
use App\Models\Commande;
use App\Models\FraisLivraisonProduit;
use App\Models\ImageProduit;
use App\Models\Localite;
use App\Models\Produit;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Models\ValidationProduit;
use App\Services\FiltresCatalogue;
use App\Services\NotificationAdminService;
use App\Services\Stock\StockEntreeProduitService;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProduitController extends Controller
{
    /**
     * Catalogue : chaque rôle voit un sous-ensemble différent — c'est le
     * même endpoint pour les 6 apps, la donnée renvoyée s'adapte au jeton.
     */
    /**
     * Public (pas de compte requis) : navigation libre du catalogue. Un
     * visiteur anonyme ou un client ne voit que les produits validés ;
     * fournisseur/coordinateur/admin voient leur périmètre habituel.
     */
    public function index(Request $request): JsonResponse
    {
        // Route publique (hors auth:sanctum) : $request->user() ne résout
        // jamais le Bearer token ici (guard par défaut = web) — current_user()
        // force la résolution via le guard sanctum, sans rejeter les invités.
        $user = current_user();
        $query = Produit::with(['images', 'categorie']);

        if ($user?->type_utilisateur === ROLE_FOURNISSEUR) {
            $query->where('fournisseur_id', $user->id);
        } elseif (in_array($user?->type_utilisateur, [ROLE_COORDINATEUR, ROLE_ADMINISTRATEUR], true)) {
            // L'Admin bénéficie du même filtre ?statut= que le Coordinateur
            // (écran Catalogue de l'Espace Coordinateur côté Admin_Web) —
            // notamment ?statut=indisponible, qui ne dérive pas d'une simple
            // colonne mais du stock.
            $this->filtrerCatalogueCoordinateur($query, $request);
        } elseif (! in_array($user?->type_utilisateur, [ROLE_ADMINISTRATEUR], true)) {
            $query->where('statut_produit', STATUT_PRODUIT_VALIDE);
        }

        if ($request->filled('categorie_id')) {
            $query->where('categorie_id', $request->integer('categorie_id'));
        }

        // Écran "Catégorie" de la Boutique (Livreur) : marque, RAM, stockage, taille…
        FiltresCatalogue::appliquer($query, $request);

        if ($request->filled('booste')) {
            $query->where('est_booste', $request->boolean('booste'));
        }

        if ($request->filled('fournisseur_id')) {
            $query->where('fournisseur_id', $request->integer('fournisseur_id'));
        }

        if ($request->filled('recherche')) {
            $query->where('nom_produit', 'LIKE', '%'.$request->string('recherche').'%');
        }

        return $this->success($query->latest('date_ajout')->paginate(paginate_per_page($request)));
    }

    /**
     * Écran Catalogue (Espace Coordinateur) : total/boostés/indisponibles,
     * scopés comme index() (un fournisseur ne voit que ses propres compteurs).
     */
    public function statistiques(Request $request): JsonResponse
    {
        $user = $request->user();
        $base = Produit::query();

        if ($user->type_utilisateur === ROLE_FOURNISSEUR) {
            $base->where('fournisseur_id', $user->id);
        }

        return $this->success([
            'total' => (clone $base)->count(),
            'boostes' => (clone $base)->where('est_booste', true)->count(),
            'indisponibles' => (clone $base)->where('quantite_stock', '<=', 0)->count(),
        ]);
    }

    /**
     * "Centre de paiement des commissions" d'un produit (app Fournisseur) —
     * atteint depuis l'icône "Paiement" de la discussion produit. Réservé au
     * fournisseur propriétaire (pas encore de mockup pour une vue Coordinateur
     * de cet écran).
     *
     * `total_a_payer` NE VIENT PLUS des ventes in-app : pour une commande
     * normale du flux commande/livreur, la marge Ordi'Space est déjà retenue
     * en amont (écart prix_vente/prix décidé par le Coordinateur à la
     * publication) et le fournisseur est seulement crédité — jamais débité
     * (voir Commande::crediterFournisseursSiEligible()). Le vrai "reste à
     * payer" par le fournisseur ne peut donc venir que des ventes qu'il
     * déclare lui-même avoir faites HORS de l'app ("Ajouter un achat
     * Externe", voir declarerAchatExterne()) — un cas où il encaisse
     * réellement le client et doit ensuite sa commission à Ordi'Space.
     * Comme "Commission totale à payer" sur l'écran Space, ce reste-à-payer
     * n'est jamais borné à une période (`?periode=` ne filtre que la liste
     * `achats_externes`, pas ce total).
     */
    public function centrePaiement(Request $request, Produit $produit): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->type_utilisateur === ROLE_FOURNISSEUR && $produit->fournisseur_id === $user->id, 403);

        [$debut, $fin] = resoudre_periode($request);

        $creditsQuery = fn () => TransactionPortefeuilleFournisseur::where('fournisseur_id', $user->id)
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
            ->whereHas('commande.lignes', fn ($q) => $q->where('produit_id', $produit->id));

        $chiffreAffaires = (float) $creditsQuery()
            ->when($debut && $fin, fn ($q) => $q->whereBetween('date_transaction', [$debut, $fin]))
            ->sum('montant');

        $achatsExternesQuery = fn () => AchatExterne::where('produit_id', $produit->id)
            ->where('fournisseur_id', $user->id);

        $totalAPayer = (float) $achatsExternesQuery()
            ->where('statut', STATUT_ACHAT_EXTERNE_EN_ATTENTE)
            ->sum('commission_due');

        $commandesQuery = fn () => Commande::whereHas('lignes', fn ($q) => $q->where('produit_id', $produit->id))
            ->when($debut && $fin, fn ($q) => $q->whereBetween('date_commande', [$debut, $fin]));

        $compteurs = [
            'nouvelle' => (clone $commandesQuery())->where('statut_commande', STATUT_COMMANDE_EN_ATTENTE)->count(),
            'terminees' => (clone $commandesQuery())->where('statut_commande', STATUT_COMMANDE_LIVREE)->count(),
            'annulees' => (clone $commandesQuery())->where('statut_commande', STATUT_COMMANDE_ANNULEE)->count(),
        ];

        // Regroupées par jour civil + statut (pas par semaine pour les plus
        // anciennes — simplification volontaire, à ajuster si un futur mockup
        // le précise). `statut` ici décrit le versement Ordi'Space → fournisseur
        // (pending/déjà versé), pas une commission due par le fournisseur —
        // à ne pas confondre avec `achats_externes` ci-dessous.
        $transactions = $creditsQuery()
            ->when($debut && $fin, fn ($q) => $q->whereBetween('date_transaction', [$debut, $fin]))
            ->selectRaw('DATE(date_transaction) as jour, statut, COUNT(DISTINCT commande_id) as nombre_commandes, SUM(montant) as montant')
            ->groupBy('jour', 'statut')
            ->orderByDesc('jour')
            ->get()
            ->map(fn ($ligne) => [
                'date' => $ligne->jour,
                'statut' => $ligne->statut,
                'nombre_commandes' => (int) $ligne->nombre_commandes,
                'montant' => (float) $ligne->montant,
            ]);

        $achatsExternes = $achatsExternesQuery()
            ->when($debut && $fin, fn ($q) => $q->whereBetween('date_vente', [$debut, $fin]))
            ->orderByDesc('date_vente')
            ->get()
            ->map(fn (AchatExterne $achat) => [
                'id' => $achat->id,
                'date_vente' => $achat->date_vente->toDateString(),
                'montant_vente' => (float) $achat->montant_vente,
                'commission_due' => (float) $achat->commission_due,
                'statut' => $achat->statut,
                'note' => $achat->note,
                // "Modifier le montant" : `commission_due` ci-dessus reste
                // TOUJOURS le montant dû tant que `statut_modification` n'est
                // pas "approuvee" (pas encore possible, aucun endpoint
                // Coordinateur construit) — ces 3 champs ne servent qu'à
                // afficher qu'une demande de réduction est en attente.
                'montant_modifie_propose' => $achat->montant_modifie_propose !== null ? (float) $achat->montant_modifie_propose : null,
                'motif_modification' => $achat->motif_modification,
                'statut_modification' => $achat->statut_modification,
            ]);

        return $this->success([
            'chiffre_affaires' => $chiffreAffaires,
            'total_a_payer' => $totalAPayer,
            'compteurs' => $compteurs,
            'transactions' => $transactions,
            'achats_externes' => $achatsExternes,
        ]);
    }

    /**
     * Détail d'une ligne de `centrePaiement()::transactions` (une carte
     * "Aujourd'hui — 03 COMMANDES") — le fournisseur tape dessus pour voir
     * les commandes individuelles derrière l'agrégat du jour. `statut` ici
     * décrit toujours le versement Ordi'Space → fournisseur (comme dans
     * `transactions`), jamais une commission due par lui.
     */
    public function detailTransactionsJour(Request $request, Produit $produit): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->type_utilisateur === ROLE_FOURNISSEUR && $produit->fournisseur_id === $user->id, 403);

        $data = $request->validate([
            'date' => ['required', 'date'],
            'statut' => ['required', Rule::in([STATUT_TRANSACTION_PORTEFEUILLE_EN_ATTENTE, STATUT_TRANSACTION_PORTEFEUILLE_PAYE])],
        ]);

        $lignes = TransactionPortefeuilleFournisseur::where('fournisseur_id', $user->id)
            ->where('type', TYPE_TRANSACTION_PORTEFEUILLE_CREDIT)
            ->where('statut', $data['statut'])
            ->whereDate('date_transaction', $data['date'])
            ->whereHas('commande.lignes', fn ($q) => $q->where('produit_id', $produit->id))
            ->with(['commande.client.user', 'commande.livraison.adresse.localite', 'commande.lignes.produit.images'])
            ->orderBy('date_transaction')
            ->get()
            ->map(function (TransactionPortefeuilleFournisseur $transaction) {
                $commande = $transaction->commande;
                $apercu = $commande->versApercu();

                return [
                    'commande_id' => $commande->id,
                    'statut_commande' => $commande->statut_commande,
                    'heure' => $transaction->date_transaction->format('H:i'),
                    'zone_livraison' => $apercu['zone_livraison'],
                    'telephone' => $apercu['telephone'],
                    'photo' => $apercu['photo'],
                    'montant' => (float) $transaction->montant,
                    'statut' => $transaction->statut,
                ];
            });

        return $this->success($lignes);
    }

    /**
     * "Ajouter un achat Externe" (Centre de paiement des commissions) — le
     * fournisseur déclare une vente de CE produit faite hors du flux
     * commande in-app (il a encaissé le client lui-même). Le taux appliqué
     * est celui de son compte au moment de la déclaration (figé ensuite,
     * voir la migration) ; la commission n'est PAS créditée/déduite
     * automatiquement d'un portefeuille — elle reste "en attente" jusqu'à ce
     * qu'un Coordinateur/Admin confirme le règlement réel (fonctionnalité pas
     * encore demandée côté back-office, comme payerCreditsEnAttente() pour
     * le flux in-app).
     */
    public function declarerAchatExterne(Request $request, Produit $produit): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->type_utilisateur === ROLE_FOURNISSEUR && $produit->fournisseur_id === $user->id, 403);

        $data = $request->validate([
            'montant_vente' => ['required', 'numeric', 'min:0.01'],
            'date_vente' => ['required', 'date', 'before_or_equal:today'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $taux = (float) $user->fournisseur->taux_commission;

        $achat = AchatExterne::create([
            'produit_id' => $produit->id,
            'fournisseur_id' => $user->id,
            'montant_vente' => $data['montant_vente'],
            'taux_commission_applique' => $taux,
            'commission_due' => round($data['montant_vente'] * $taux / 100, 2),
            'statut' => STATUT_ACHAT_EXTERNE_EN_ATTENTE,
            'date_vente' => $data['date_vente'],
            'note' => $data['note'] ?? null,
        ]);

        return $this->success($achat, status: 201);
    }

    /**
     * "Modifier le montant" (Centre de paiement des commissions) — le
     * fournisseur propose un montant réduit pour la commission d'un achat
     * externe, avec un motif. Ça ne touche JAMAIS `commission_due` (le
     * montant original) : tant qu'un Coordinateur n'a pas approuvé
     * (fonctionnalité pas encore construite, futur mockup), l'original reste
     * le seul dû — voir la note sur STATUT_MODIFICATION_* dans
     * app/Helpers/const.php. Une demande déjà en attente est écrasée par une
     * nouvelle (le fournisseur peut changer d'avis avant validation).
     */
    public function demanderModificationAchatExterne(Request $request, Produit $produit, AchatExterne $achat): JsonResponse
    {
        $user = $request->user();
        abort_unless($user->type_utilisateur === ROLE_FOURNISSEUR && $produit->fournisseur_id === $user->id, 403);
        abort_unless($achat->produit_id === $produit->id && $achat->fournisseur_id === $user->id, 403);

        $data = $request->validate([
            'montant_propose' => ['required', 'numeric', 'min:0'],
            'motif' => ['required', 'string', 'max:500'],
        ]);

        // Une "modification" est toujours une réduction (voir l'exemple du
        // PDG : 10 000 → 5 000) — jamais une augmentation, qui n'aurait pas
        // de sens ici (le fournisseur ne demanderait pas à devoir plus).
        if ($data['montant_propose'] >= (float) $achat->commission_due) {
            throw ValidationException::withMessages([
                'montant_propose' => 'Le montant proposé doit être inférieur à la commission actuelle.',
            ]);
        }

        $achat->update([
            'montant_modifie_propose' => $data['montant_propose'],
            'motif_modification' => $data['motif'],
            'statut_modification' => STATUT_MODIFICATION_EN_ATTENTE,
        ]);

        return $this->success($achat->fresh());
    }

    /**
     * Vue catalogue du coordinateur : par défaut la file d'attente de
     * validation (inchangé) ; ?statut=tous lève la restriction (même
     * convention que CommandeController::filtrerPourCoordinateur()) ;
     * ?statut=indisponible filtre sur le stock (pas de colonne dédiée — la
     * disponibilité est dérivée de quantite_stock) ; sinon un statut précis.
     */
    private function filtrerCatalogueCoordinateur($query, Request $request): void
    {
        $statut = $request->string('statut')->toString();

        match (true) {
            $statut === '' => $query->whereIn('statut_produit', [STATUT_PRODUIT_EN_ATTENTE, STATUT_PRODUIT_CORRIGE]),
            $statut === 'tous' => null,
            $statut === 'indisponible' => $query->where('quantite_stock', '<=', 0),
            default => $query->where('statut_produit', $statut),
        };
    }

    public function show(Request $request, Produit $produit): JsonResponse
    {
        // "Livraison et Garantie" (fiche produit) — le barème frais_livraison
        // est un simple tarif public par localité, aucune donnée sensible.
        $produit->load(['images', 'categorie', 'fournisseur', 'fraisLivraison.localite']);

        // Route publique (hors auth:sanctum) : $request->user() ne résout
        // jamais le Bearer token ici (guard par défaut = web) — current_user()
        // force la résolution via le guard sanctum, sans rejeter les invités
        // qui consultent un produit déjà publié.
        $user = current_user();
        $peutVoirNonValide = $user && (
            $user->type_utilisateur === ROLE_ADMINISTRATEUR
            || $user->type_utilisateur === ROLE_COORDINATEUR
            || $produit->fournisseur_id === $user->id
        );

        if ($produit->statut_produit !== STATUT_PRODUIT_VALIDE && ! $peutVoirNonValide) {
            abort(404);
        }

        // Retiré de la plateforme : plus jamais visible des clients/invités —
        // seuls les acteurs internes le relisent depuis l'historique.
        if ($produit->trashed() && ! ($peutVoirNonValide || $user?->type_utilisateur === ROLE_COMMERCIAL)) {
            abort(404);
        }

        // Le téléphone du fournisseur n'est chargé (et donc exposé) que pour le
        // coordinateur/admin (bouton "Appeler" de la discussion produit) —
        // jamais pour les clients/invités qui consomment cette même route
        // publique.
        if ($user && in_array($user->type_utilisateur, [ROLE_ADMINISTRATEUR, ROLE_COORDINATEUR], true)) {
            $produit->fournisseur?->load('user');
        }

        // "Mes produits" (app Fournisseur) : le motif du rejet du Coordinateur
        // doit être visible par le fournisseur propriétaire pour qu'il sache
        // quoi corriger — jamais exposé aux autres (mêmes règles que
        // $peutVoirNonValide ci-dessus).
        // Dépôt-vente : numéros déclarés et lieu de dépôt, pour le propriétaire et la coordination seulement.
        if ($peutVoirNonValide) {
            $produit->makeVisible(['numeros_serie_depot', 'lieu_depot_id']);
            $produit->lieu_depot = $produit->lieu_depot_id ? \App\Models\Stock\StockLieu::find($produit->lieu_depot_id, ['id', 'nom', 'commune', 'adresse', 'telephone']) : null;
            // Entrée dépôt-vente reprise par la gestionnaire : le fournisseur n'en modifie plus le contenu.
            $produit->depot_pris_en_charge = \App\Models\Stock\StockEntree::where('produit_catalogue_id', $produit->id)
                ->where('type_transaction', \App\Services\Stock\StockConst::DEPOT_VENTE)
                ->where(fn ($q) => $q->whereNotNull('saisi_par')->orWhere('statut', '!=', 'brouillon'))->exists();
        }

        if ($produit->statut_produit === STATUT_PRODUIT_REJETE && $peutVoirNonValide) {
            $produit->motif_rejet = $produit->validations()->latest('date_validation')->value('motif_rejet');
        }

        // Badge "Négociation de prix" (fil distinct de la discussion générale,
        // voir ConsultationNegociationPrix) : true si l'AUTRE partie a posté un
        // message que CET utilisateur n'a pas encore consulté. Calculé pour le
        // fournisseur propriétaire (app Fournisseur, retour de test réel) ET
        // pour le Coordinateur/Admin (app Coordinateur — avant, seul le
        // fournisseur voyait ce badge alors que c'est le Coordinateur qui
        // démarre la négociation ; la rangée "Négociation de prix" de sa fiche
        // produit restait donc muette aux réponses du fournisseur) — sans objet
        // pour les autres rôles qui consultent cette même route publique.
        if ($user && ($produit->fournisseur_id === $user->id || in_array($user->type_utilisateur, [ROLE_ADMINISTRATEUR, ROLE_COORDINATEUR], true))) {
            $produit->negociation_a_lire = $produit->negociationALirePar($user);
        }

        return $this->success($produit);
    }

    /**
     * "Télécharger les images" (fiche produit, app Commercial — pour préparer
     * une publication) : l'image est déjà publique via /storage/**, cette
     * route ne fait que forcer le téléchargement (Content-Disposition) du
     * même fichier plutôt que l'affichage inline, en passant par api/* pour
     * bénéficier de CORS (voir routes/api.php). Même règle de visibilité que
     * show() : pas d'exposition d'un produit non publié à qui ne devrait pas
     * le voir.
     */
    public function telechargerImage(Request $request, Produit $produit, ImageProduit $image)
    {
        abort_unless($image->produit_id === $produit->id, 404);

        $user = current_user();
        $peutVoirNonValide = $user && ($produit->fournisseur_id === $user->id || in_array($user->type_utilisateur, [ROLE_ADMINISTRATEUR, ROLE_COORDINATEUR], true));
        if ($produit->statut_produit !== STATUT_PRODUIT_VALIDE && ! $peutVoirNonValide) {
            abort(404);
        }

        $chemin = $image->cheminStockage();
        abort_unless($chemin && Storage::disk(IMAGE_PRODUIT_DISQUE)->exists($chemin), 404);

        $nom = Str::slug($produit->nom_produit).'-'.($image->ordre_affichage + 1).'.'.pathinfo($chemin, PATHINFO_EXTENSION);

        return Storage::disk(IMAGE_PRODUIT_DISQUE)->download($chemin, $nom);
    }

    public function store(StoreProduitRequest $request): JsonResponse
    {
        // L'Admin et le Coordinateur publient directement (pas de fournisseur,
        // pas de cycle de validation — ils sont eux-mêmes les validateurs) ;
        // le Fournisseur reste soumis au cycle en_attente → coordinateur, inchangé.
        $estAutoPublie = in_array($request->user()->type_utilisateur, [ROLE_ADMINISTRATEUR, ROLE_COORDINATEUR], true);

        $produit = DB::transaction(function () use ($request, $estAutoPublie) {
            // Un Admin peut associer le produit à un vrai fournisseur (ex.
            // partenaire physique livrant ce stock) sans pour autant lui
            // transférer le cycle de validation — le produit reste publié
            // directement, voir statut_produit ci-dessous. Ignoré pour tout
            // autre rôle, qui garde le comportement habituel.
            $fournisseurId = $request->user()->type_utilisateur === ROLE_ADMINISTRATEUR && $request->filled('fournisseur_id')
                ? $request->integer('fournisseur_id')
                : ($estAutoPublie ? null : $request->user()->id);

            $produit = Produit::create([
                ...$request->safe()->except(['images', 'frais_livraison', 'images_cadeaux', 'fournisseur_id', 'entree_stock', 'bon_livraison_stock']),
                'fournisseur_id' => $fournisseurId,
                'statut_produit' => $estAutoPublie ? STATUT_PRODUIT_VALIDE : STATUT_PRODUIT_EN_ATTENTE,
                'date_ajout' => now(),
            ]);

            $this->stockerImages($produit, $request->file('images', []));
            $this->stockerImagesCadeaux($produit, $request->file('images_cadeaux', []));
            $this->stockerFraisLivraison($produit, $request->input('frais_livraison', []), estMiseAJour: false);

            // Produit d'Ordi'Space : prix d'achat + lieu + quantité → entrée de stock (comptabilité et stock suivis).
            if ($request->user()->type_utilisateur === ROLE_ADMINISTRATEUR && $request->filled('entree_stock')) {
                $entree = StockEntreeProduitService::creer($produit, $request->validated('entree_stock'), $request->file('bon_livraison_stock'), $request->user());
                $produit->setAttribute('entree_stock', ['id' => $entree->id, 'numero' => $entree->numero, 'statut' => $entree->statut]);
            }

            return $produit;
        });

        if (! $estAutoPublie) {
            NotificationAdminService::notifierTousLesAdmins(
                'produit_a_valider',
                'Nouveau produit à valider',
                "{$request->user()->nom} a soumis « {$produit->nom_produit} » — en attente de validation."
            );
        }

        return $this->success($produit->load('images'), status: 201);
    }

    public function update(StoreProduitRequest $request, Produit $produit): JsonResponse
    {
        $this->authorize('update', $produit);

        $produit->update([
            ...$request->safe()->except(['images', 'frais_livraison', 'images_cadeaux', 'entree_stock', 'bon_livraison_stock']),
            // Un produit corrigé après rejet repasse en file d'attente du coordinateur.
            'statut_produit' => $produit->statut_produit === STATUT_PRODUIT_REJETE ? STATUT_PRODUIT_CORRIGE : $produit->statut_produit,
        ]);

        $this->stockerImages($produit, $request->file('images', []));
        $this->stockerImagesCadeaux($produit, $request->file('images_cadeaux', []));

        // Remplacement complet, pas fusion : un barème est soumis comme un
        // tout (comme prix/quantite_stock) — s'il est omis, rien ne change.
        if ($request->has('frais_livraison')) {
            $this->stockerFraisLivraison($produit, $request->input('frais_livraison', []), estMiseAJour: true);
        }

        return $this->success($produit->fresh(['images', 'categorie']));
    }

    /**
     * Suppression définitive — refusée si le produit a déjà été commandé au
     * moins une fois (la ligne de commande doit conserver son historique).
     */
    public function destroy(Produit $produit): JsonResponse
    {
        $this->authorize('delete', $produit);

        // Déjà commandé : impossible d'effacer la ligne (commandes, commissions,
        // garanties y renvoient) — le produit est retiré de la plateforme
        // (soft delete) : invisible de tous les catalogues et listes, mais
        // l'historique des commandes garde son nom et ses photos.
        if ($produit->lignesCommande()->exists() || DB::table('lignes_commande_partenaire')->where('produit_id', $produit->id)->exists()) {
            DB::transaction(function () use ($produit) {
                DB::table('lignes_panier')->where('produit_id', $produit->id)->delete();
                DB::table('commercial_produit')->where('produit_id', $produit->id)->delete();
                DB::table('offres_partenaire')->where('produit_id', $produit->id)->update(['actif' => false]);
                $produit->forceFill(['est_booste' => false])->save();
                $produit->delete();
            });

            return $this->success(['message' => 'Produit retiré de la plateforme.', 'retire' => true]);
        }

        DB::transaction(function () use ($produit) {
            foreach ($produit->images as $image) {
                Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($image->cheminStockage());
            }

            $produit->forceDelete();
        });

        return $this->success(['message' => 'Produit supprimé.', 'retire' => false]);
    }

    /**
     * Ajoute des images à un produit déjà existant, sans toucher au reste
     * de la fiche (utile pour compléter un catalogue après coup).
     */
    public function ajouterImages(Request $request, Produit $produit): JsonResponse
    {
        abort_unless(Gate::forUser($request->user())->any(['update', 'modifierFiche'], $produit), 403);

        $request->validate([
            'images' => ['required', 'array', 'min:1', 'max:'.IMAGE_PRODUIT_MAX_PAR_ENVOI],
            'images.*' => ['file', 'image', 'mimes:'.IMAGE_MIMES_AUTORISES, 'max:'.IMAGE_MAX_POIDS_KO],
        ]);

        $this->stockerImages($produit, $request->file('images', []));

        return $this->success($produit->fresh('images'), status: 201);
    }

    public function supprimerImage(Request $request, Produit $produit, ImageProduit $image): JsonResponse
    {
        abort_unless(Gate::forUser($request->user())->any(['update', 'modifierFiche'], $produit), 403);
        abort_unless($image->produit_id === $produit->id, 404);

        Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($image->cheminStockage());
        $image->delete();

        return $this->success(['message' => 'Image supprimée.']);
    }

    /**
     * Décision du coordinateur — cœur du cycle de validation produit.
     */
    public function valider(ValiderProduitRequest $request, Produit $produit): JsonResponse
    {
        $this->authorize('valider', $produit);

        DB::transaction(function () use ($request, $produit) {
            ValidationProduit::create([
                'produit_id' => $produit->id,
                'coordinateur_id' => $request->user()->id,
                'decision' => $request->string('decision'),
                'motif_rejet' => $request->input('motif_rejet'),
                'date_validation' => now(),
            ]);

            $produit->update(['statut_produit' => $request->string('decision')->toString()]);
        });

        return $this->success($produit->fresh(['images', 'categorie']));
    }

    /**
     * Commissions des commerciaux par produit vendu (réglages du module stock) :
     * la marge estimée affichée à la publication utilise les mêmes montants que
     * le calcul réel (CommissionCommercial).
     */
    public function commissionsParDefaut(): JsonResponse
    {
        return $this->success([
            'commission_commercial_interne' => \App\Services\Stock\StockConst::reglage('stock_commission_interne'),
            'commission_commercial_independant' => \App\Services\Stock\StockConst::reglage('stock_commission_independant'),
        ]);
    }

    /**
     * Publication après négociation — fixe le prix de vente réel (distinct
     * du prix partenaire `prix`, jamais modifié ici) et la répartition de
     * commission, puis publie. Même acteurs/règle que valider() : coordinateur
     * ou admin, produit pas déjà valide.
     */
    public function publier(Request $request, Produit $produit): JsonResponse
    {
        $this->authorize('valider', $produit);

        $data = $request->validate([
            'prix_vente' => ['required', 'numeric', 'min:0'],
            // Ancien champ, plus utilisé par le calcul des commissions (voir CommissionCommercial) :
            // encore accepté pour les anciennes versions de l'app Coordinateur.
            'commission_agent' => ['nullable', 'numeric', 'min:0'],
            // Commission d'un commercial indépendant par produit vendu — vide = montant par défaut
            // (réglage stock_commission_independant). Le commercial interne touche toujours le forfait.
            'commission_commercial_independant' => ['nullable', 'numeric', 'min:0'],
            'commission_apporteur' => ['nullable', 'numeric', 'min:0'],
            // "Boutique" (Livreur) : prix de référence barré, réduction affichée
            // et état — facultatifs, absents = inchangés. Plus de commission de
            // revente dédiée : le livreur a rejoint le maintenancier comme
            // "apporteur d'affaire" (retour du PDG), c'est désormais la même
            // commission_apporteur que tout autre apporteur — voir
            // VenteBoutique::enregistrer().
            'prix_barre' => ['nullable', 'numeric', 'min:0'],
            'pourcentage_reduction' => ['nullable', 'integer', 'min:0', 'max:100'],
            'etat_produit' => ['nullable', Rule::in(ETATS_PRODUIT)],
        ]);

        DB::transaction(function () use ($request, $produit, $data) {
            ValidationProduit::create([
                'produit_id' => $produit->id,
                'coordinateur_id' => $request->user()->id,
                'decision' => DECISION_VALIDATION_VALIDE,
                'date_validation' => now(),
            ]);

            $produit->update([
                'prix_vente' => $data['prix_vente'],
                'commission_agent' => $data['commission_agent'] ?? 1000,
                'commission_apporteur' => $data['commission_apporteur'] ?? round(($data['prix_vente'] - $produit->prix) * 0.25, 2),
                'commission_commercial_independant' => $data['commission_commercial_independant'] ?? null,
                'statut_produit' => STATUT_PRODUIT_VALIDE,
                ...Arr::only($data, ['prix_barre', 'pourcentage_reduction', 'etat_produit']),
            ]);
        });

        return $this->success($produit->fresh(['images', 'categorie']));
    }

    /**
     * Produit "boosté" (Espace Coordinateur, Catalogue) — reçoit un booléen
     * explicite plutôt qu'un simple toggle, pour rester idempotent contre
     * un double-clic/double-soumission.
     */
    public function basculerBoost(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($request->user()->can(PERMISSION_PRODUITS_BOOSTER), 403);

        $data = $request->validate(['est_booste' => ['required', 'boolean']]);
        $produit->update(['est_booste' => $data['est_booste']]);

        return $this->success($produit->fresh(['images', 'categorie']));
    }

    /**
     * Gestion étroite du stock/disponibilité — Coordinateur (n'importe quel
     * produit) ou Fournisseur (le sien uniquement, cf. ProduitPolicy::gererStock()).
     * Volontairement plus restreint que update() : aucun autre champ n'est modifiable ici.
     */
    public function modifierStock(Request $request, Produit $produit): JsonResponse
    {
        $this->authorize('gererStock', $produit);

        $data = $request->validate(['quantite_stock' => ['required', 'integer', 'min:0']]);
        $produit->update($data);

        return $this->success($produit->fresh(['images', 'categorie']));
    }

    /**
     * Ajustement du prix par le Coordinateur pendant la revue — même
     * périmètre que valider() (ProduitPolicy::modifierPrix()) : uniquement
     * tant que le produit n'est pas encore publié.
     */
    public function modifierPrix(Request $request, Produit $produit): JsonResponse
    {
        $this->authorize('modifierPrix', $produit);

        $data = $request->validate(['prix' => ['required', 'numeric', 'min:0']]);
        $produit->update($data);

        return $this->success($produit->fresh(['images', 'categorie']));
    }

    /**
     * "Paramètres boutique" (prix de vente, commissions, prix barré,
     * réduction, état) d'un produit DÉJÀ publié — publier() ne s'applique
     * qu'une fois, à la première validation ; cette route couvre tout
     * ajustement après coup (changer une promotion, corriger une commission
     * oubliée…). Le fournisseur ne peut plus rien fixer ici depuis le
     * retrait de ces champs de son formulaire — c'est désormais
     * entièrement la main du Coordinateur. Chaque champ est facultatif et
     * indépendant : laissé absent de la requête, il garde sa valeur
     * actuelle (validate() n'inclut dans $data que ce qui a été envoyé).
     * Plus de `commission_revente` dédiée : le livreur a rejoint le
     * maintenancier comme "apporteur d'affaire" (retour du PDG), sa
     * commission de revente est désormais `commission_apporteur`.
     * `frais_livraison` ajouté (retour de test réel) : un produit déjà
     * publié sans barème bloquait toute commande vers une localité non
     * couverte avec un message invisible pour le Coordinateur (enveloppe
     * générique, voir CommandeController::store()) — ce champ répare le
     * vrai trou, pas seulement le message d'erreur côté front. Remplace
     * entièrement le barème existant quand il est envoyé, même sémantique
     * que update() (voir stockerFraisLivraison()) ; absent de la requête,
     * le barème actuel n'est pas touché.
     */
    public function modifierBoutique(Request $request, Produit $produit): JsonResponse
    {
        $this->authorize('modifierBoutique', $produit);

        $data = $request->validate([
            'prix_vente' => ['sometimes', 'numeric', 'min:0'],
            // nullable ajouté (retour de test réel) : FeuilleBoutiqueProduit.tsx
            // envoie explicitement `null` quand ces champs sont vidés (même
            // convention que prix_barre/pourcentage_reduction ci-dessous, et
            // que publier() pour ces deux mêmes champs) — sans ça, enregistrer
            // n'importe quel autre changement (ex. le barème de livraison)
            // échouait dès que l'un des deux était resté vide.
            'commission_agent' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'commission_commercial_independant' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'commission_apporteur' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'prix_barre' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'pourcentage_reduction' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100'],
            'etat_produit' => ['sometimes', 'nullable', Rule::in(ETATS_PRODUIT)],
            'frais_livraison' => ['sometimes', 'array'],
            'frais_livraison.*.localite_id' => ['required', 'distinct', 'exists:localites,id'],
            'frais_livraison.*.montant' => ['required', 'numeric', 'min:0'],
        ]);

        $produit->update(Arr::except($data, ['frais_livraison']));

        if ($request->has('frais_livraison')) {
            $this->stockerFraisLivraison($produit, $data['frais_livraison'] ?? [], estMiseAJour: true);
        }

        return $this->success($produit->fresh(['images', 'categorie', 'fraisLivraison.localite']));
    }

    /**
     * Correctifs de fiche par le Coordinateur (menu ☰ → "Modifier") — nom,
     * description, catégorie, caractéristiques, garantie, cadeaux.
     * Volontairement disjoint de update() : jamais de prix/stock ici (voir
     * ProduitPolicy::modifierFiche()).
     */
    public function modifierFiche(Request $request, Produit $produit): JsonResponse
    {
        $this->authorize('modifierFiche', $produit);

        $data = $request->validate([
            'nom_produit' => ['sometimes', 'string', 'max:150'],
            'description' => ['nullable', 'string'],
            'categorie_id' => ['sometimes', 'exists:categories,id'],
            'marque' => ['nullable', 'string', 'max:60'],
            'etat_produit' => ['nullable', Rule::in(ETATS_PRODUIT)],
            'processeur' => ['nullable', 'string', 'max:150'],
            'memoire_ram' => ['nullable', 'string', 'max:150'],
            'stockage' => ['nullable', 'string', 'max:150'],
            'taille' => ['nullable', 'string', 'max:150'],
            'systeme_exploitation' => ['nullable', 'string', 'max:150'],
            'carte_graphique' => ['nullable', 'string', 'max:150'],
            'duree_garantie_mois' => ['nullable', 'integer', 'min:0'],
            'cadeaux' => ['nullable', 'array'],
            'cadeaux.*' => ['string', 'max:100'],
            'contenu_pack' => ['nullable', 'array'],
            'contenu_pack.*' => ['string', 'max:100'],
        ]);

        $produit->update($data);

        return $this->success($produit->fresh(['images', 'categorie']));
    }

    /**
     * Prévisualise les frais de livraison d'un produit vers une localité,
     * avant de créer la commande — flux "création par copier-coller" (Espace
     * Coordinateur) : permet de découvrir l'absence de barème (même message
     * qu'à la création réelle, voir CommandeController::calculerFraisLivraison())
     * avant de faire saisir tout le reste au coordinateur.
     */
    public function previsualiserFraisLivraison(Request $request, Produit $produit): JsonResponse
    {
        abort_unless($request->user()->can(PERMISSION_COMMANDES_CREER), 403);

        $data = $request->validate(['localite_id' => ['required', 'exists:localites,id']]);

        if ($produit->estNumerique()) {
            return $this->success(['frais_livraison' => 0.0]);
        }

        $frais = FraisLivraisonProduit::where('produit_id', $produit->id)
            ->where('localite_id', $data['localite_id'])
            ->value('montant');

        if ($frais === null) {
            $localite = Localite::find($data['localite_id']);

            throw ValidationException::withMessages([
                'localite_id' => ["Aucun frais de livraison n'est défini pour « {$produit->nom_produit} » vers « {$localite?->nom} »."],
            ]);
        }

        return $this->success(['frais_livraison' => (float) $frais]);
    }

    /**
     * Enregistre les fichiers uploadés sur le disque local "public" et crée
     * les lignes IMAGE_PRODUIT correspondantes, en respectant le plafond
     * total d'images par produit (IMAGE_PRODUIT_MAX_TOTAL).
     *
     * @param  UploadedFile[]  $fichiers
     */
    private function stockerImages(Produit $produit, array $fichiers): void
    {
        if ($fichiers === []) {
            return;
        }

        $dejaPresentes = $produit->images()->count();

        if ($dejaPresentes + count($fichiers) > IMAGE_PRODUIT_MAX_TOTAL) {
            throw ValidationException::withMessages([
                'images' => ['Un produit ne peut pas avoir plus de '.IMAGE_PRODUIT_MAX_TOTAL.' images au total.'],
            ]);
        }

        foreach (array_values($fichiers) as $index => $fichier) {
            $chemin = $fichier->store(IMAGE_PRODUIT_DOSSIER, IMAGE_PRODUIT_DISQUE);

            ImageProduit::create([
                'produit_id' => $produit->id,
                'url_image' => $chemin,
                'ordre_affichage' => $dejaPresentes + $index,
            ]);
        }
    }

    /**
     * Enregistre une photo par cadeau fourni (clé = nom du cadeau, ex.
     * "images_cadeaux[Souris]") et fusionne avec la carte déjà en base —
     * contrairement à stockerImages() (galerie qui ne fait qu'ajouter), ici
     * une photo déjà présente pour le même cadeau est remplacée (et
     * l'ancien fichier supprimé) plutôt que dupliquée.
     *
     * @param  array<string, UploadedFile>  $fichiers
     */
    private function stockerImagesCadeaux(Produit $produit, array $fichiers): void
    {
        if ($fichiers === []) {
            return;
        }

        $brut = $produit->getRawOriginal('images_cadeaux');
        $carte = $brut ? json_decode($brut, true) : [];

        foreach ($fichiers as $nomCadeau => $fichier) {
            if (! $fichier instanceof \Illuminate\Http\UploadedFile) {
                continue;
            }

            if (! empty($carte[$nomCadeau])) {
                Storage::disk(IMAGE_PRODUIT_DISQUE)->delete($carte[$nomCadeau]);
            }

            $carte[$nomCadeau] = $fichier->store(IMAGE_PRODUIT_DOSSIER.'/cadeaux', IMAGE_PRODUIT_DISQUE);
        }

        $produit->update(['images_cadeaux' => $carte]);
    }

    /**
     * Enregistre le barème de frais de livraison par localité. Remplacement
     * complet en mise à jour (pas de fusion) — un barème est soumis comme un
     * tout, contrairement aux images qui ont un endpoint d'ajout dédié.
     *
     * @param  array<int, array{localite_id: int, montant: float}>  $lignesFrais
     */
    private function stockerFraisLivraison(Produit $produit, array $lignesFrais, bool $estMiseAJour): void
    {
        if ($lignesFrais === []) {
            return;
        }

        if ($produit->estNumerique()) {
            throw ValidationException::withMessages([
                'frais_livraison' => ['Un produit à livraison numérique ne peut pas avoir de frais de livraison.'],
            ]);
        }

        DB::transaction(function () use ($produit, $lignesFrais, $estMiseAJour) {
            if ($estMiseAJour) {
                $produit->fraisLivraison()->delete();
            }

            foreach ($lignesFrais as $ligne) {
                FraisLivraisonProduit::create([
                    'produit_id' => $produit->id,
                    'localite_id' => $ligne['localite_id'],
                    'montant' => $ligne['montant'],
                ]);
            }
        });
    }
}
