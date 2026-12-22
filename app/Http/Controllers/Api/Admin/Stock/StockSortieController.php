<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Commande;
use App\Models\Stock\StockRetourClient;
use App\Models\Stock\StockSortie;
use App\Models\Stock\StockUnite;
use App\Services\Stock\StockCommandeService;
use App\Services\Stock\StockConst;
use App\Services\Stock\StockService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/** Sorties et retours (§5) : commandes à préparer, remise au livreur, livraison, échec, retour client. */
class StockSortieController extends StockBaseController
{
    private const ONGLETS = ['a_preparer', 'prete', 'chez_livreur', 'livree', 'echouee'];

    public function index(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $f = $request->validate([
            'onglet' => ['nullable', Rule::in(self::ONGLETS)],
            'lieu_id' => ['nullable', 'integer'],
            'q' => ['nullable', 'string', 'max:60'],
        ]);
        $limites = $droits->lieuxLimites();

        $base = StockSortie::query()
            ->when($limites !== null, fn ($q) => $q->whereIn('lieu_id', $limites))
            ->when($f['lieu_id'] ?? null, fn ($q, $v) => $q->where('lieu_id', $v))
            ->when($f['q'] ?? null, fn ($q, $v) => $q->where('commande_id', (int) ltrim($v, '#nN°o ')));

        $compteurs = (clone $base)->selectRaw('statut, COUNT(*) as n')->groupBy('statut')->pluck('n', 'statut');
        $onglet = $f['onglet'] ?? 'a_preparer';
        $delai = StockConst::reglage('stock_delai_preparation_min');

        $page = (clone $base)->where('statut', $onglet)
            ->with('lieu', 'commande.commercial.user:id,nom,prenom', 'commande.livraison.adresse.localite', 'unites.stockProduit')
            ->orderBy($onglet === 'a_preparer' ? 'reservee_le' : 'updated_at', $onglet === 'a_preparer' ? 'asc' : 'desc')
            ->paginate(25)
            ->through(fn (StockSortie $s) => $this->ligne($s, $delai));

        return $this->success(['compteurs' => $compteurs, 'sorties' => $page]);
    }

    private function ligne(StockSortie $s, float $delai): array
    {
        $c = $s->commande;
        $commercial = $c?->commercial && ! $c->commercial->estAgentIa() ? $c->commercial : null;
        $depuis = $c?->date_validation ?? $s->reservee_le;
        $minutes = $depuis ? (int) $depuis->diffInMinutes($s->prete_le ?? now()) : null;

        return [
            'id' => $s->id,
            'commande_id' => $s->commande_id,
            'heure_validation' => $depuis,
            'minutes_ecoulees' => $minutes,
            'en_retard' => $s->statut === 'a_preparer' && $minutes !== null && $minutes >= $delai,
            'produits' => $s->unites->groupBy('stock_produit_id')->map(fn ($g) => ['nom' => $g->first()->stockProduit->nom, 'quantite' => $g->count()])->values(),
            'lieu' => self::lieuCourt($s->lieu),
            'commune_client' => $c?->livraison?->adresse?->localite?->nom ?? $c?->livraison?->adresse?->ville,
            'circuit' => $commercial ? 'commercial' : 'direct',
            'commercial' => $commercial ? self::nomUser($commercial->user) : null,
            'statut' => $s->statut,
            'sortie_sans_scan' => $s->sortie_sans_scan,
            'retour_confirme' => $s->retour_confirme,
        ];
    }

    public function show(Request $request, StockSortie $sortie): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($sortie->lieu_id));
        $sortie->load('lieu', 'livreur:id,nom,prenom', 'commande.commercial.user:id,nom,prenom', 'commande.client.user:id,nom,prenom,telephone', 'commande.livraison.adresse.localite');
        $c = $sortie->commande;
        $unites = StockUnite::with('stockProduit', 'lieu')->where('commande_id', $sortie->commande_id)
            ->whereIn('statut', [StockConst::U_RESERVE, StockConst::U_CHEZ_LIVREUR, StockConst::U_RETOUR_ATTENDU, StockConst::U_VENDU])->get();

        return $this->success($this->ligne($sortie->setRelation('unites', $unites), StockConst::reglage('stock_delai_preparation_min')) + [
            'statut_commande' => $c?->statut_commande,
            'client' => self::nomUser($c?->client?->user),
            'adresse' => $c?->livraison?->adresse ? trim(($c->livraison->adresse->rue ?? '').' '.($c->livraison->adresse->precision_lieu ?? '')) : null,
            'frais_client' => $sortie->frais_client ?? (float) $c?->frais_livraison,
            'cout_livreur' => $sortie->cout_livreur,
            'livreur' => self::nomUser($sortie->livreur),
            'livreur_id' => $sortie->livreur_id ?? $c?->livraison?->livreur_id,
            'controles' => $sortie->controles,
            'motif_echec' => $sortie->motif_echec,
            'cout_course_echec' => $sortie->cout_course_echec,
            'motif_changement_lieu' => $sortie->motif_changement_lieu,
            'unites' => $unites->map(fn ($u) => self::uniteCourte($u, $droits)),
            'prete_le' => $sortie->prete_le,
            'remise_le' => $sortie->remise_le,
            'peut_changer_lieu' => $sortie->statut === 'a_preparer' && in_array($droits->role, [StockConst::ROLE_DG, StockConst::ROLE_COORDINATEUR, StockConst::ROLE_GESTIONNAIRE], true),
        ]);
    }

    /** « Changer de lieu » (coordinateur) : la réservation passe dans un autre lieu, motif obligatoire. */
    public function changerLieu(Request $request, StockSortie $sortie): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger(! $droits->estResponsableRelais(), 'Le changement de lieu est réservé au coordinateur.');
        $data = $request->validate([
            'lieu_id' => ['required', 'integer', Rule::exists('stock_lieux', 'id')->where('statut', 'actif')],
            'motif' => ['required', 'string', 'min:5', 'max:500'],
        ], ['motif.required' => 'Le motif du changement de lieu est obligatoire.']);
        abort_unless($sortie->statut === 'a_preparer', 422, 'Seule une commande à préparer peut changer de lieu de sortie.');

        DB::transaction(function () use ($sortie, $data, $request) {
            $reservees = StockUnite::with('stockProduit')->where('commande_id', $sortie->commande_id)->where('statut', StockConst::U_RESERVE)->lockForUpdate()->get();
            foreach ($reservees->groupBy('stock_produit_id') as $produitId => $groupe) {
                $remplacantes = StockUnite::where('stock_produit_id', $produitId)->where('lieu_id', $data['lieu_id'])
                    ->where('statut', StockConst::U_EN_STOCK)->orderByDesc('publie')->orderBy('date_entree')
                    ->limit($groupe->count())->lockForUpdate()->get();
                if ($remplacantes->count() < $groupe->count()) {
                    throw ValidationException::withMessages(['lieu_id' => ['« '.$groupe->first()->stockProduit->nom.' » n’est pas disponible en quantité suffisante dans ce lieu.']]);
                }
                foreach ($groupe->values() as $i => $ancienne) {
                    $nouvelle = $remplacantes->values()[$i];
                    $ancienne->update(['statut' => StockConst::U_EN_STOCK, 'commande_id' => null]);
                    $nouvelle->update(['statut' => StockConst::U_RESERVE, 'commande_id' => $sortie->commande_id]);
                    StockService::mouvementUnite(StockConst::M_CHANGEMENT_LIEU, $nouvelle, [
                        'quantite' => 0, 'lieu_depart_id' => $ancienne->lieu_id, 'lieu_arrivee_id' => $nouvelle->lieu_id,
                        'commande_id' => $sortie->commande_id, 'reference' => 'CMD-'.$sortie->commande_id,
                        'motif' => 'Changement de lieu de sortie : '.$data['motif'], 'fait_par' => $request->user()->id,
                    ]);
                }
            }
            $sortie->update(['lieu_id' => $data['lieu_id'], 'motif_changement_lieu' => $data['motif']]);
        });

        return $this->success(['lieu_id' => (int) $data['lieu_id']]);
    }

    public function preparer(Request $request, StockSortie $sortie): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($sortie->lieu_id), 'Seul le responsable du lieu de sortie prépare cette commande.');
        $data = $request->validate([
            'codes' => ['array'],
            'codes.*' => ['string', 'max:100'],
            'controles' => ['required', 'array'],
            'controles.*' => ['boolean'],
        ]);
        StockCommandeService::preparer($sortie, $data['codes'] ?? [], $data['controles'], $request->user());

        return $this->success(['statut' => 'prete']);
    }

    public function remettre(Request $request, StockSortie $sortie): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($sortie->lieu_id), 'Seul le responsable du lieu de sortie remet le colis.');
        $data = $request->validate([
            'livreur_id' => ['required', 'integer', Rule::exists('users', 'id')->where('type_utilisateur', 'livreur')],
            'frais_client' => ['nullable', 'numeric', 'min:0'],
            'cout_livreur' => ['required', 'numeric', 'min:0'],
        ], ['cout_livreur.required' => 'Le coût réel demandé par le livreur est obligatoire.']);
        StockCommandeService::remettreAuLivreur($sortie, (int) $data['livreur_id'], isset($data['frais_client']) ? (float) $data['frais_client'] : null, (float) $data['cout_livreur'], $request->user());

        return $this->success(['statut' => 'chez_livreur']);
    }

    /** « Livrée » : la commande passe livrée par le circuit normal (commissions, garantie, notifications). */
    public function livree(Request $request, StockSortie $sortie): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger(! $droits->estResponsableRelais() || $droits->peutAgirSurLieu($sortie->lieu_id));
        abort_unless($sortie->statut === 'chez_livreur', 422, 'La commande n’est pas chez le livreur.');
        $commande = Commande::findOrFail($sortie->commande_id);
        if ($commande->statut_commande !== STATUT_COMMANDE_LIVREE) {
            $commande->appliquerChangementStatut(STATUT_COMMANDE_LIVREE);
        }

        return $this->success(['statut' => $sortie->fresh()->statut]);
    }

    public function echec(Request $request, StockSortie $sortie): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger(! $droits->estResponsableRelais() || $droits->peutAgirSurLieu($sortie->lieu_id));
        $data = $request->validate([
            'motif' => ['required', Rule::in(StockConst::MOTIFS_ECHEC)],
            'cout_course' => ['required', 'numeric', 'min:0'],
        ], ['motif.required' => 'Le motif de l’échec est obligatoire.', 'cout_course.required' => 'Indiquez le coût de la course non payée (0 si aucun).']);
        StockCommandeService::echecLivraison($sortie, $data['motif'], (float) $data['cout_course'], $request->user());

        return $this->success(['statut' => 'echouee']);
    }

    public function confirmerRetour(Request $request, StockSortie $sortie): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutAgirSurLieu($sortie->lieu_id), 'Seul le responsable du lieu d’origine confirme le retour.');
        $data = $request->validate(['codes' => ['array'], 'codes.*' => ['string', 'max:100']]);
        StockCommandeService::confirmerRetour($sortie, $data['codes'] ?? [], $request->user());

        return $this->success(['statut' => $sortie->fresh()->statut]);
    }

    /** Retour client après livraison : rétractation, défaut, erreur de produit. */
    public function retourClient(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $data = $request->validate([
            'commande_id' => ['required', 'integer', 'exists:commandes,id'],
            'code' => ['required', 'string', 'max:100'],
            'motif' => ['required', Rule::in(['retractation', 'defaut', 'erreur_produit', 'autre'])],
            'etat_constate' => ['required', Rule::in(['bon_etat', 'abime', 'en_panne'])],
            'photo' => ['required', 'image', 'max:10240'],
            'decision' => ['required', Rule::in(['remettre_en_stock', 'sav', 'rendre_fournisseur'])],
            'lieu_id' => ['required', 'integer', Rule::exists('stock_lieux', 'id')->where('statut', 'actif')],
            'montant_rembourse' => ['required', 'numeric', 'min:0'],
        ], ['photo.required' => 'La photo de l’état constaté est obligatoire.']);
        $droits->exiger($droits->peutAgirSurLieu((int) $data['lieu_id']));

        $unites = StockUnite::with('stockProduit')->where('commande_id', $data['commande_id'])->where('statut', StockConst::U_VENDU)->get();
        $unite = StockService::trouverUnite($data['code'], $unites);
        if (! $unite) {
            throw ValidationException::withMessages(['code' => ['Ce numéro de série ne correspond à aucun article livré de cette commande.']]);
        }

        DB::transaction(function () use ($unite, $data, $request) {
            $photo = $this->stockerPrive($request->file('photo'), 'retours');
            [$statut, $mvt, $motif] = match ($data['decision']) {
                'remettre_en_stock' => [StockConst::U_EN_STOCK, StockConst::M_RETOUR_CLIENT, 'Retour client remis en stock'],
                'sav' => [StockConst::U_SAV, StockConst::M_SAV, 'Retour client envoyé au SAV'],
                default => [StockConst::U_RESTITUE, StockConst::M_RESTITUTION, 'Retour client rendu au fournisseur'],
            };
            $publie = $statut === StockConst::U_EN_STOCK && $unite->stockProduit->produit_id !== null;
            $unite->update([
                'statut' => $statut, 'lieu_id' => $statut === StockConst::U_RESTITUE ? null : $data['lieu_id'],
                'commande_id' => null, 'publie' => $publie, 'date_vente' => null, 'fin_garantie' => null,
            ]);
            StockService::mouvementUnite($mvt, $unite, [
                'quantite' => $statut === StockConst::U_RESTITUE ? 0 : 1, 'lieu_arrivee_id' => $data['lieu_id'],
                'commande_id' => $data['commande_id'], 'reference' => 'CMD-'.$data['commande_id'],
                'motif' => $motif.' ('.str_replace('_', ' ', $data['motif']).', '.str_replace('_', ' ', $data['etat_constate']).'), remboursé : '.number_format((float) $data['montant_rembourse'], 0, ',', ' ').' FCFA',
                'fait_par' => $request->user()->id,
            ]);
            if ($publie) {
                StockService::ajouterAuCatalogue($unite->stockProduit, 1);
            }
            StockRetourClient::create([
                'commande_id' => $data['commande_id'], 'stock_unite_id' => $unite->id, 'motif' => $data['motif'],
                'etat_constate' => $data['etat_constate'], 'photo' => $photo, 'decision' => $data['decision'],
                'montant_rembourse' => $data['montant_rembourse'], 'lieu_id' => $data['lieu_id'], 'fait_par' => $request->user()->id,
            ]);
        });

        return $this->success(['unite_id' => $unite->id], [], 201);
    }
}
