<?php

namespace App\Mcp\Tools;

use App\Mcp\Support\OutilsMcp;
use App\Models\Commande;
use App\Services\CommissionCommercial;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsIdempotent;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[Name('detail_commande')]
#[IsReadOnly]
#[IsIdempotent]
#[Description("Détail complet d'une commande par son numéro : client, produits et prix, montants (remise, frais de livraison), commercial et sa commission, coordinateur, livraison (statut, livreur, localité) et paiement.")]
class DetailCommande extends Tool
{
    public function handle(Request $request): Response
    {
        $data = $request->validate(['commande_id' => ['required', 'integer']]);

        $commande = Commande::with([
            'client.user:id,nom,prenom,telephone', 'commercial.user:id,nom,prenom', 'coordinateur.user:id,nom,prenom',
            'lignes.produit:id,nom_produit,fournisseur_id', 'lignes.produit.fournisseur:user_id,nom_entreprise',
            'livraison.livreur.user:id,nom,prenom', 'livraison.adresse.localite', 'paiement',
        ])->find($data['commande_id']);

        if (! $commande) {
            return Response::error("Aucune commande n°{$data['commande_id']}.");
        }

        $livraison = $commande->livraison;
        $paiement = $commande->paiement;

        return Response::json([
            'id' => $commande->id,
            'date' => $commande->date_commande?->toDateTimeString(),
            'date_validation' => $commande->date_validation?->toDateTimeString(),
            'statut' => $commande->statut_commande,
            'client' => ['nom' => OutilsMcp::nom($commande->client?->user), 'telephone' => $commande->client?->user?->telephone],
            'commercial' => OutilsMcp::nom($commande->commercial?->user),
            'coordinateur' => OutilsMcp::nom($commande->coordinateur?->user),
            'produits' => $commande->lignes->map(fn ($l) => [
                'produit' => $l->produit?->nom_produit,
                'fournisseur' => $l->produit?->fournisseur?->nom_entreprise,
                'quantite' => (int) $l->quantite,
                'prix_unitaire' => OutilsMcp::montant($l->prix_unitaire),
                'sous_total' => OutilsMcp::montant($l->prix_unitaire * $l->quantite),
            ])->values(),
            'montants' => [
                'total' => OutilsMcp::montant($commande->montant_total),
                'remise' => OutilsMcp::montant($commande->montant_remise),
                'frais_livraison' => OutilsMcp::montant($commande->frais_livraison),
                'commission_commercial' => $commande->commercial_id ? CommissionCommercial::montant($commande) : 0,
                'devise' => 'FCFA',
            ],
            'livraison' => $livraison ? [
                'statut' => $livraison->statut_livraison,
                'livreur' => OutilsMcp::nom($livraison->livreur?->user),
                'localite' => $livraison->adresse?->localite?->nom,
                'prevue_le' => $livraison->date_livraison_prevue,
                'livree_le' => $livraison->date_livraison_effective,
            ] : null,
            'paiement' => $paiement ? [
                'mode' => $paiement->mode_paiement,
                'statut' => $paiement->statut_paiement,
                'montant' => OutilsMcp::montant($paiement->montant),
                'date' => $paiement->date_paiement,
            ] : null,
            'notes' => $commande->notes,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return ['commande_id' => $schema->integer()->required()->description('Numéro de la commande.')];
    }
}
