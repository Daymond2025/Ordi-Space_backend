<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Models\Stock\StockSousTraitance;
use App\Services\Stock\StockCommandeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/** Sous-traitance (§6) : le fournisseur garde le produit et livre lui-même. */
class StockSousTraitanceController extends StockBaseController
{
    private const ONGLETS = [
        'a_envoyer' => ['a_envoyer'],
        'en_attente' => ['envoyee', 'acceptee'],
        'livrees' => ['livree'],
        'annulees' => ['annulee', 'echouee'],
    ];

    public function index(Request $request): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('sous_traitance'));
        $f = $request->validate([
            'onglet' => ['nullable', Rule::in(array_keys(self::ONGLETS))],
            'fournisseur_id' => ['nullable', 'integer'],
        ]);
        $base = StockSousTraitance::query()->when($f['fournisseur_id'] ?? null, fn ($q, $v) => $q->where('fournisseur_id', $v));
        $compteurs = collect(self::ONGLETS)->map(fn ($statuts) => (clone $base)->whereIn('statut', $statuts)->count());

        $page = (clone $base)->whereIn('statut', self::ONGLETS[$f['onglet'] ?? 'a_envoyer'])
            ->with('stockProduit', 'fournisseur:user_id,nom_entreprise', 'commande.livraison.adresse.localite', 'commande.client.user:id,nom,prenom')
            ->orderByDesc('id')->paginate(25)
            ->through(fn (StockSousTraitance $s) => [
                'id' => $s->id,
                'commande_id' => $s->commande_id,
                'date' => $s->created_at,
                'produit' => $s->stockProduit?->nom,
                'quantite' => $s->quantite,
                'fournisseur' => $s->fournisseur?->nom_entreprise,
                'client' => self::nomUser($s->commande?->client?->user),
                'commune' => $s->commande?->livraison?->adresse?->localite?->nom,
                'prix_vente' => $s->prix_vente,
                'prix_fournisseur' => $droits->voitPrixAchat() ? $s->prix_fournisseur : null,
                'statut' => $s->statut,
            ]);

        return $this->success(['compteurs' => $compteurs, 'sous_traitances' => $page]);
    }

    /** Détail + fiche à envoyer au fournisseur (texte prêt à copier ou envoyer par WhatsApp). */
    public function show(Request $request, StockSousTraitance $st): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('sous_traitance'));
        $st->load('stockProduit', 'fournisseur.user', 'commande.livraison.adresse.localite', 'commande.client.user');
        $c = $st->commande;
        $adresse = $c?->livraison?->adresse;
        $montant = $c ? $c->montantNet() : $st->prix_vente * $st->quantite;
        $souhaitee = $c?->livraison?->date_livraison_prevue;

        $fiche = implode("\n", array_filter([
            "Commande Ordi'Space n°{$st->commande_id}",
            'Produit : '.$st->stockProduit?->nom.($st->quantite > 1 ? " × {$st->quantite}" : ''),
            'Client : '.self::nomUser($c?->client?->user),
            'Téléphone : '.($c?->client?->user?->telephone ?? '—'),
            'Adresse : '.trim(($adresse?->localite?->nom ?? $adresse?->ville ?? '').' – '.($adresse?->rue ?? '').' '.($adresse?->precision_lieu ?? '')),
            'Montant à encaisser : '.number_format($montant, 0, ',', ' ').' FCFA',
            $souhaitee ? 'Livraison souhaitée : '.$souhaitee->timezone('Africa/Abidjan')->format('d/m/Y H:i') : null,
        ]));
        $telFournisseur = preg_replace('/\D/', '', (string) ($st->fournisseur?->telephone_gerant ?: ($st->fournisseur?->contact_pro ?: $st->fournisseur?->user?->telephone)));

        return $this->success([
            'id' => $st->id,
            'commande_id' => $st->commande_id,
            'statut' => $st->statut,
            'produit' => self::produitCourt($st->stockProduit),
            'quantite' => $st->quantite,
            'fournisseur' => $st->fournisseur?->nom_entreprise,
            'prix_vente' => $st->prix_vente,
            'prix_fournisseur' => $droits->voitPrixAchat() ? $st->prix_fournisseur : null,
            'envoyee_le' => $st->envoyee_le,
            'acceptee_le' => $st->acceptee_le,
            'livree_le' => $st->livree_le,
            'numero_serie' => $st->numero_serie,
            'frais_livraison' => $st->frais_livraison,
            'frais_payes_par' => $st->frais_payes_par,
            'motif' => $st->motif,
            'fiche' => $fiche,
            'lien_whatsapp' => $telFournisseur ? 'https://wa.me/'.$telFournisseur.'?text='.rawurlencode($fiche) : null,
        ]);
    }

    /** Étapes du suivi : envoyée, acceptée, livrée (n° de série, frais), échec ou annulation (motif). */
    public function etape(Request $request, StockSousTraitance $st): JsonResponse
    {
        $droits = $this->droits($request);
        $droits->exiger($droits->peutVoir('sous_traitance'));
        $data = $request->validate([
            'etape' => ['required', Rule::in(['envoyee', 'acceptee', 'livree', 'echouee', 'annulee'])],
            'date' => ['nullable', 'date'],
            'numero_serie' => ['nullable', 'required_if:etape,livree', 'string', 'max:100'],
            'frais_livraison' => ['nullable', 'required_if:etape,livree', 'numeric', 'min:0'],
            'frais_payes_par' => ['nullable', 'required_if:etape,livree', Rule::in(['client', 'fournisseur', 'ordispace'])],
            'motif' => ['nullable', 'required_if:etape,echouee', 'required_if:etape,annulee', 'string', 'max:500'],
        ], [
            'numero_serie.required_if' => 'Le numéro de série livré est obligatoire.',
            'frais_payes_par.required_if' => 'Indiquez qui paie les frais de livraison.',
            'motif.required_if' => 'Le motif est obligatoire.',
        ]);
        $ordre = ['a_envoyer' => 0, 'envoyee' => 1, 'acceptee' => 2];
        abort_if(in_array($st->statut, ['livree', 'annulee', 'echouee'], true), 422, 'Cette sous-traitance est déjà clôturée.');

        DB::transaction(function () use ($st, $data, $ordre) {
            match ($data['etape']) {
                'envoyee' => $st->update(['statut' => 'envoyee', 'envoyee_le' => now()]),
                'acceptee' => $st->update(['statut' => 'acceptee', 'acceptee_le' => $data['date'] ?? now(), 'envoyee_le' => $st->envoyee_le ?? now()]),
                'livree' => StockCommandeService::livrerSousTraitance($st, [
                    'livree_le' => $data['date'] ?? now(),
                    'numero_serie' => $data['numero_serie'],
                    'frais_livraison' => (float) $data['frais_livraison'],
                    'frais_payes_par' => $data['frais_payes_par'],
                ]),
                default => $st->update(['statut' => $data['etape'], 'motif' => $data['motif']]),
            };
        });

        return $this->success(['statut' => $st->fresh()->statut]);
    }
}
