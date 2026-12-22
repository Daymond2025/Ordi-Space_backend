<?php

namespace App\Http\Controllers\Api\Admin\Stock;

use App\Http\Controllers\Controller;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockUnite;
use App\Models\User;
use App\Services\Stock\StockDroits;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

/** Outils communs aux écrans du module Stock. */
abstract class StockBaseController extends Controller
{
    /** Justificatifs (bons de livraison, étiquettes, photos de casse) : disque privé, jamais public. */
    public const DISQUE_PRIVE = 'local';

    protected function droits(Request $request): StockDroits
    {
        return StockDroits::pour($request->user());
    }

    protected function stockerPrive(?UploadedFile $fichier, string $dossier): ?string
    {
        return $fichier?->store('stock/'.$dossier, self::DISQUE_PRIVE);
    }

    protected static function nomUser(?User $u): ?string
    {
        return $u ? trim(($u->prenom ?? '').' '.($u->nom ?? '')) ?: ($u->email ?? null) : null;
    }

    protected static function lieuCourt(?StockLieu $l): ?array
    {
        return $l ? ['id' => $l->id, 'nom' => $l->nom, 'type' => $l->type] : null;
    }

    protected static function produitCourt(?StockProduit $p): ?array
    {
        return $p ? [
            'id' => $p->id, 'nom' => $p->nom, 'marque' => $p->marque, 'modele' => $p->modele,
            'etat' => $p->etat, 'suivi_serie' => $p->suivi_serie, 'photo_url' => $p->photo_url,
        ] : null;
    }

    protected static function uniteCourte(StockUnite $u, StockDroits $droits): array
    {
        return [
            'id' => $u->id,
            'identifiant' => $u->identifiant,
            'numero_serie_fabricant' => $u->numero_serie_fabricant,
            'numero_revendeur' => $u->numero_revendeur,
            'statut' => $u->statut,
            'publie' => $u->publie,
            'type_transaction' => $u->type_transaction,
            'lieu' => self::lieuCourt($u->lieu),
            'prix_achat' => $droits->voitPrixAchat() ? $u->prix_achat : null,
            'prix_vente' => $u->prix_vente,
            'couts_anterieurs' => $droits->voitPrixAchat() ? $u->couts_anterieurs + $u->frais_approche : null,
            'commande_id' => $u->commande_id,
            'date_entree' => $u->date_entree,
            'produit' => $u->relationLoaded('stockProduit') ? self::produitCourt($u->stockProduit) : null,
        ];
    }

    protected static function mouvementLigne(StockMouvement $m, StockDroits $droits): array
    {
        return [
            'id' => $m->id,
            'date' => $m->created_at,
            'type' => $m->type,
            'quantite' => $m->quantite,
            'produit' => $m->stockProduit ? ['id' => $m->stockProduit->id, 'nom' => $m->stockProduit->nom] : null,
            'unite' => $m->unite ? ['id' => $m->unite->id, 'identifiant' => $m->unite->identifiant] : null,
            'de' => self::lieuCourt($m->lieuDepart),
            'vers' => self::lieuCourt($m->lieuArrivee),
            'valeur' => $droits->voitPrixAchat() ? $m->valeur : null,
            'commande_id' => $m->commande_id,
            'reference' => $m->reference,
            'motif' => $m->motif,
            'fait_par' => self::nomUser($m->faitPar) ?? 'Automatique',
            'valide_par' => self::nomUser($m->validePar),
        ];
    }

    protected const RELATIONS_MOUVEMENT = ['stockProduit', 'unite', 'lieuDepart', 'lieuArrivee', 'faitPar:id,nom,prenom,email', 'validePar:id,nom,prenom,email'];
}
