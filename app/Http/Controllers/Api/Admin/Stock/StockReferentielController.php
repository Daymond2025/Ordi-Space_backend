<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Categorie;
use App\Models\Fournisseur;
use App\Models\Localite;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\Stock\StockAcces;
use App\Models\Stock\StockDeclaration;
use App\Models\Stock\StockEntree;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockTransfert;
use App\Models\User;
use App\Services\Stock\StockConst;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Once;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

/** Rôle de l'utilisateur, listes de choix, justificatifs, et Paramètres du stock (DG). */
class StockReferentielController extends StockBaseController
{
    /** Ce que l'utilisateur courant peut voir/faire + compteurs rouges du menu. */
    public function moi(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $limites = $droits->lieuxLimites();

        $compteurs = [
            'entrees' => $droits->estDG() ? StockEntree::where('statut', 'a_valider')->count()
                : StockEntree::where('statut', 'a_valider')->where('saisi_par', $request->user()->id)->count(),
            'transferts' => StockTransfert::where('statut', 'en_transit')
                ->when($limites !== null, fn ($q) => $q->whereIn('lieu_arrivee_id', $limites))->count(),
            'declarations' => StockDeclaration::where('statut', 'a_valider')
                ->when($limites !== null, fn ($q) => $q->whereIn('lieu_id', $limites))->count(),
        ];

        return $this->success($droits->versTableau() + [
            'compteurs' => $compteurs,
            'lieu' => $droits->lieuId ? self::lieuCourt(StockLieu::find($droits->lieuId)) : null,
        ]);
    }

    /** Listes des formulaires : lieux, fournisseurs actifs, livreurs, catégories, communes. */
    public function options(Request $request): JsonResponse
    {
        $droits = $this->droits($request);

        return $this->success([
            'lieux' => StockLieu::orderByRaw("CASE WHEN type = 'entrepot' THEN 0 ELSE 1 END")->orderBy('nom')->get()
                ->map(fn ($l) => self::lieuCourt($l) + ['statut' => $l->statut, 'commune' => $l->commune]),
            'fournisseurs' => Fournisseur::query()
                ->whereHas('user', fn ($q) => $q->where('statut_compte', '!=', 'supprime')->orWhereNull('statut_compte'))
                ->orderBy('nom_entreprise')->get(['user_id', 'nom_entreprise'])
                ->map(fn ($f) => ['id' => $f->user_id, 'nom' => $f->nom_entreprise]),
            'livreurs' => User::where('type_utilisateur', 'livreur')->orderBy('prenom')->get(['id', 'nom', 'prenom'])
                ->map(fn ($u) => ['id' => $u->id, 'nom' => self::nomUser($u)]),
            'categories' => Categorie::orderBy('nom_categorie')->get(['id', 'nom_categorie'])
                ->map(fn ($c) => ['id' => $c->id, 'nom' => $c->nom_categorie, 'impose_serie' => StockConst::categorieImposeSerie($c->nom_categorie)]),
            'communes' => Localite::where('type', TYPE_LOCALITE_COMMUNE_ABIDJAN)->orderBy('nom')->get(['id', 'nom']),
            'marques' => ['HP', 'DELL', 'LENOVO', 'APPLE', 'ASUS', 'ACER', 'TOSHIBA'],
            'role' => $droits->role,
        ]);
    }

    /** Produits du catalogue de vente, pour relier une fiche stock à un produit déjà publié. */
    public function catalogueVente(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));

        return $this->success(Produit::query()
            ->when($q !== '', fn ($r) => $r->where('nom_produit', 'like', "%{$q}%"))
            ->orderByDesc('id')->limit(15)->get(['id', 'nom_produit', 'prix_vente', 'quantite_stock'])
            ->map(fn ($p) => ['id' => $p->id, 'nom' => $p->nom_produit, 'prix_vente' => (float) $p->prix_vente, 'quantite_stock' => (int) $p->quantite_stock]));
    }

    /** Justificatif privé (bon de livraison, photo d'étiquette, photo d'écart). */
    public function fichier(Request $request): StreamedResponse
    {
        $chemin = (string) $request->query('chemin', '');
        abort_unless(str_starts_with($chemin, 'stock/') && ! str_contains($chemin, '..'), 404);
        abort_unless(Storage::disk(self::DISQUE_PRIVE)->exists($chemin), 404);

        return Storage::disk(self::DISQUE_PRIVE)->response($chemin);
    }

    // ------------------------------------------------------------ paramètres

    public function parametres(Request $request): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'Paramètres réservés au DG.');

        $acces = StockAcces::all()->keyBy('user_id');
        $admins = User::where('type_utilisateur', ROLE_ADMINISTRATEUR)->with('administrateur')->orderBy('prenom')->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'nom' => self::nomUser($u),
                'email' => $u->email,
                'est_dg' => (bool) ($u->administrateur?->est_super_admin ?? true),
                'a_espace_stock' => (bool) ($u->administrateur?->peutAccederEspace('stock') ?? true),
                'role' => ($u->administrateur?->est_super_admin ?? true) ? StockConst::ROLE_DG : ($acces[$u->id]->role ?? StockConst::ROLE_GESTIONNAIRE),
                'lieu_id' => $acces[$u->id]->lieu_id ?? null,
            ]);

        return $this->success([
            'lieux' => StockLieu::with('responsable:id,nom,prenom,email')->orderBy('nom')->get()->map(fn (StockLieu $l) => $l->toArray() + [
                'responsable_nom' => self::nomUser($l->responsable),
            ]),
            'reglages' => StockConst::reglages(),
            'utilisateurs' => $admins,
        ]);
    }

    public function enregistrerLieu(Request $request, ?StockLieu $lieu = null): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'Paramètres réservés au DG.');

        $data = $request->validate([
            'nom' => ['required', 'string', 'max:120'],
            'type' => ['required', Rule::in([StockConst::LIEU_ENTREPOT, StockConst::LIEU_POINT_RELAIS])],
            'localite_id' => ['nullable', 'integer', 'exists:localites,id'],
            'commune' => ['required', 'string', 'max:80'],
            'adresse' => ['required', 'string', 'max:255'],
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'responsable_id' => ['required', 'integer', 'exists:users,id'],
            'telephone' => ['required', 'string', 'max:30'],
            'commission_type' => ['nullable', 'required_if:type,point_relais', Rule::in(['fixe', 'pourcentage'])],
            'commission_valeur' => ['nullable', 'required_if:type,point_relais', 'numeric', 'min:0'],
            'statut' => ['required', Rule::in(['actif', 'suspendu', 'ferme'])],
        ]);
        if ($data['type'] === StockConst::LIEU_ENTREPOT) {
            $data['commission_type'] = null;
            $data['commission_valeur'] = null;
        }

        $lieu = $lieu?->exists ? tap($lieu)->update($data) : StockLieu::create($data);

        return $this->success($lieu->fresh(), [], $lieu->wasRecentlyCreated ? 201 : 200);
    }

    public function enregistrerReglages(Request $request): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'Paramètres réservés au DG.');

        $regles = collect(StockConst::REGLAGES)->mapWithKeys(fn ($d, $cle) => [$cle => ['required', 'numeric', 'min:0', 'max:10000000']])->all();
        $data = $request->validate($regles);
        foreach ($data as $cle => $valeur) {
            Parametre::ecrire($cle, (string) $valeur);
        }
        Once::flush();

        return $this->success(StockConst::reglages());
    }

    /** Reprise de l'existant : aperçu de ce qui serait créé à partir du catalogue et des ventes livrées. */
    public function reprise(Request $request): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'La reprise de l’existant est réservée au DG.');

        return $this->success(\App\Services\Stock\StockRepriseService::analyser());
    }

    public function appliquerReprise(Request $request): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'La reprise de l’existant est réservée au DG.');
        $resultat = \App\Services\Stock\StockRepriseService::appliquer($request->user());
        return $this->success($resultat + ['apercu' => \App\Services\Stock\StockRepriseService::analyser()]);
    }

    public function enregistrerAcces(Request $request, User $user): JsonResponse
    {
        $this->droits($request)->exiger($this->droits($request)->estDG(), 'Paramètres réservés au DG.');
        abort_unless($user->type_utilisateur === ROLE_ADMINISTRATEUR, 422, 'Seul un compte administrateur peut recevoir un rôle de stock.');

        $data = $request->validate([
            'role' => ['required', Rule::in(StockConst::ROLES_ATTRIBUABLES)],
            'lieu_id' => ['nullable', 'required_if:role,responsable_relais', 'integer', 'exists:stock_lieux,id'],
        ]);

        StockAcces::updateOrCreate(['user_id' => $user->id], [
            'role' => $data['role'],
            'lieu_id' => $data['lieu_id'] ?? null,
        ]);

        return $this->success(['user_id' => $user->id] + $data);
    }
}
