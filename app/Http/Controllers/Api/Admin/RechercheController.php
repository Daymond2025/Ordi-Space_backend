<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Commande;
use App\Models\Fournisseur;
use App\Models\Produit;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Recherche globale de l'Admin (barre du haut, sur tous les écrans) : un seul
 * terme cherché dans les commandes, clients, produits et comptes partenaires.
 * Chaque groupe n'apparaît que si l'admin a accès à l'espace correspondant
 * (un admin restreint ne découvre pas par la recherche ce qu'il ne peut pas ouvrir).
 */
class RechercheController extends Controller
{
    private const LIMITE = 6;

    public function globale(Request $request): JsonResponse
    {
        $data = $request->validate(['q' => ['required', 'string', 'min:2', 'max:100']]);
        $terme = trim($data['q']);
        $admin = $request->user()->administrateur;
        $peut = fn (string $espace) => $admin?->peutAccederEspace($espace) ?? true;

        $groupes = [];

        if ($peut('commandes')) {
            $groupes['commandes'] = Commande::with(['client.user:id,nom,prenom,telephone', 'lignes.produit:id,nom_produit'])
                ->where(function ($q) use ($terme) {
                    $numero = ltrim($terme, '#nN°o ');
                    if ($numero !== '' && ctype_digit($numero)) {
                        $q->orWhere('id', (int) $numero);
                    }
                    $q->orWhereHas('client.user', fn ($u) => $this->filtrePersonne($u, $terme))
                        ->orWhereHas('lignes.produit', fn ($p) => $p->where('nom_produit', 'like', "%{$terme}%"));
                })
                ->latest('id')->limit(self::LIMITE)->get()
                ->map(fn (Commande $c) => [
                    'id' => $c->id,
                    'titre' => "Commande n°{$c->id}",
                    'sous_titre' => trim(implode(' · ', array_filter([
                        trim(($c->client?->user?->prenom ?? '').' '.($c->client?->user?->nom ?? '')),
                        $c->lignes->first()?->produit?->nom_produit,
                    ]))),
                    'statut' => $c->statut_commande,
                    'montant' => $c->montantNet(),
                    'lien' => "/clients/commandes/{$c->id}",
                ])->all();
        }

        if ($peut('clients')) {
            $groupes['clients'] = $this->personnes(ROLE_CLIENT, $terme, fn (User $u) => "/clients/consultation/{$u->id}");
        }

        if ($peut('operations')) {
            $groupes['produits'] = Produit::with('fournisseur:user_id,nom_entreprise')
                ->where('nom_produit', 'like', "%{$terme}%")
                ->latest('id')->limit(self::LIMITE)->get()
                ->map(fn (Produit $p) => [
                    'id' => $p->id,
                    'titre' => $p->nom_produit,
                    'sous_titre' => trim(implode(' · ', array_filter([
                        $p->fournisseur?->nom_entreprise ?? "Ordi'Space",
                        'Stock '.(int) $p->quantite_stock,
                    ]))),
                    'statut' => $p->statut_produit,
                    'montant' => (float) $p->prix,
                    'lien' => "/operations/produits/{$p->id}",
                ])->all();
        }

        if ($peut('commerciaux')) {
            $groupes['commerciaux'] = $this->personnes(ROLE_COMMERCIAL, $terme, fn (User $u) => "/commerciaux/{$u->id}");
        }

        if ($peut('fournisseurs')) {
            $groupes['fournisseurs'] = Fournisseur::with('user:id,nom,prenom,telephone,email')
                ->where(function ($q) use ($terme) {
                    $q->where('nom_entreprise', 'like', "%{$terme}%")
                        ->orWhere('nom_gerant', 'like', "%{$terme}%")
                        ->orWhereHas('user', fn ($u) => $this->filtrePersonne($u, $terme));
                })
                ->limit(self::LIMITE)->get()
                ->map(fn (Fournisseur $f) => [
                    'id' => $f->user_id,
                    'titre' => $f->nom_entreprise ?: trim(($f->user?->prenom ?? '').' '.($f->user?->nom ?? '')),
                    'sous_titre' => $f->user?->telephone,
                    'statut' => null,
                    'montant' => null,
                    'lien' => "/fournisseurs/{$f->user_id}",
                ])->all();
        }

        if ($peut('livreurs')) {
            $groupes['livreurs'] = $this->personnes(ROLE_LIVREUR, $terme, fn (User $u) => "/livreurs/{$u->id}");
        }

        if ($peut('coordinateurs')) {
            $groupes['coordinateurs'] = $this->personnes(ROLE_COORDINATEUR, $terme, fn (User $u) => "/coordinateurs/{$u->id}");
        }

        if ($peut('revendeurs')) {
            $groupes['revendeurs'] = $this->personnes(ROLE_REVENDEUR, $terme, fn (User $u) => '/revendeurs?recherche='.urlencode((string) $u->telephone));
        }

        if ($peut('recruteurs')) {
            $groupes['recruteurs'] = $this->personnes(ROLE_RECRUTEUR, $terme, fn (User $u) => '/recruteurs/comptes?recherche='.urlencode((string) $u->telephone));
        }

        $groupes = array_filter($groupes, fn ($liste) => count($liste) > 0);

        return $this->success([
            'terme' => $terme,
            'total' => array_sum(array_map('count', $groupes)),
            'groupes' => $groupes,
        ]);
    }

    private function filtrePersonne(Builder $q, string $terme): Builder
    {
        $chiffres = preg_replace('/\D/', '', $terme);

        $mots = array_values(array_filter(preg_split('/\s+/', $terme)));

        return $q->where(function ($q) use ($terme, $chiffres, $mots) {
            $q->where('nom', 'like', "%{$terme}%")
                ->orWhere('prenom', 'like', "%{$terme}%")
                ->orWhere('email', 'like', "%{$terme}%");
            // « Prénom Nom » ou « Nom Prénom » : chaque mot doit figurer dans le nom ou le prénom.
            if (count($mots) > 1) {
                $q->orWhere(function ($q) use ($mots) {
                    foreach ($mots as $mot) {
                        $q->where(fn ($q) => $q->where('nom', 'like', "%{$mot}%")->orWhere('prenom', 'like', "%{$mot}%"));
                    }
                });
            }
            // Téléphone : on compare sur les chiffres seuls (« 07 05 12 » trouve « +225070512… »).
            if (strlen($chiffres) >= 4) {
                $q->orWhere('telephone', 'like', "%{$chiffres}%");
            }
        });
    }

    private function personnes(string $type, string $terme, callable $lien): array
    {
        return User::where('type_utilisateur', $type)
            ->where(fn ($q) => $this->filtrePersonne($q, $terme))
            ->latest('id')->limit(self::LIMITE)
            ->get(['id', 'nom', 'prenom', 'telephone', 'email', 'statut_compte'])
            ->map(fn (User $u) => [
                'id' => $u->id,
                'titre' => trim(($u->prenom ?? '').' '.($u->nom ?? '')) ?: ($u->telephone ?? "Compte n°{$u->id}"),
                'sous_titre' => $u->telephone ?: $u->email,
                'statut' => $u->statut_compte,
                'montant' => null,
                'lien' => $lien($u),
            ])->all();
    }
}
