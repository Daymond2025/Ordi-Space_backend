<?php

namespace App\Http\Requests\Produit;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreProduitRequest extends FormRequest
{
    /**
     * L'autorisation fine (permission + propriété du produit) est déjà
     * gérée par le middleware de route (création) et ProduitPolicy (mise à
     * jour) — cf. routes/api.php et app/Policies/ProduitPolicy.php.
     */
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'categorie_id' => ['required', 'exists:categories,id'],
            'nom_produit' => ['required', 'string', 'max:150'],
            // Association à un vrai fournisseur — Admin uniquement (voir
            // ProduitController::store()) ; ignoré pour tout autre rôle, qui
            // garde son comportement habituel (null pour un produit
            // auto-publié, soi-même pour un Fournisseur).
            'fournisseur_id' => ['nullable', 'exists:fournisseurs,user_id'],
            // Facultative : à défaut, déduite du nom (HP, Dell…) — voir Produit::booted().
            'marque' => ['nullable', 'string', 'max:60'],
            'description' => ['nullable', 'string'],
            'prix' => ['required', 'numeric', 'min:0'],
            // Prix public réel : fixé par l'Admin/le Coordinateur (le fournisseur ne fixe que
            // son prix partenaire `prix`). Sans lui, la boutique affiche "Prix à venir".
            'prix_vente' => ['nullable', 'numeric', 'min:0', Rule::prohibitedIf(fn () => $this->user()?->type_utilisateur === ROLE_FOURNISSEUR)],
            'quantite_stock' => ['required', 'integer', 'min:0'],
            // Numérique = licence/logiciel livré sans passer par un livreur.
            'type_livraison' => ['nullable', Rule::in([TYPE_LIVRAISON_PHYSIQUE, TYPE_LIVRAISON_NUMERIQUE])],
            'duree_garantie_mois' => ['nullable', 'integer', 'min:0', 'max:120'],
            'processeur' => ['nullable', 'string', 'max:150'],
            'memoire_ram' => ['nullable', 'string', 'max:150'],
            'stockage' => ['nullable', 'string', 'max:150'],
            'taille' => ['nullable', 'string', 'max:150'],
            'systeme_exploitation' => ['nullable', 'string', 'max:150'],
            'carte_graphique' => ['nullable', 'string', 'max:150'],
            'couleur' => ['nullable', 'string', 'max:100'],
            'cadeaux' => ['nullable', 'array'],
            'cadeaux.*' => ['string', 'max:100'],
            // Photo facultative par cadeau sélectionné — clé = un des noms
            // envoyés dans `cadeaux[]` (ex. "images_cadeaux[Souris]"), stockée
            // par ProduitController::stockerImagesCadeaux(). Exclue du mass-
            // assignment direct comme `images` (voir store()/update()).
            'images_cadeaux' => ['nullable', 'array'],
            'images_cadeaux.*' => ['file', 'image', 'mimes:'.IMAGE_MIMES_AUTORISES, 'max:'.IMAGE_MAX_POIDS_KO],
            // "Pack complet" (fiche produit) — texte libre (ce qui est
            // matériellement inclus), distinct de `cadeaux` (liste prédéfinie
            // marketing) — voir la migration contenu_pack.
            'contenu_pack' => ['nullable', 'array'],
            'contenu_pack.*' => ['string', 'max:100'],
            // "Boutique" — commission de l'apporteur d'affaire (maintenancier
            // OU livreur revendant via son lien affilié, même commission
            // depuis qu'ils sont tous deux "apporteurs d'affaire" — retour du
            // PDG, voir VenteBoutique::enregistrer()), état déclaratif,
            // réduction marketing et prix de référence barré. `prix_barre`
            // reste indépendant de `prix` (coût fournisseur, jamais montré au
            // revendeur) et `prix_vente` (prix public réel).
            'commission_apporteur' => ['nullable', 'numeric', 'min:0'],
            // Commission d'un commercial INDÉPENDANT par produit vendu — vide =
            // COMMISSION_COMMERCIAL_INDEPENDANT_DEFAUT (voir CommissionCommercial).
            // Fixée par l'Admin/le Coordinateur, jamais par le fournisseur.
            'commission_commercial_independant' => ['nullable', 'numeric', 'min:0', Rule::prohibitedIf(fn () => $this->user()?->type_utilisateur === ROLE_FOURNISSEUR)],
            'etat_produit' => ['nullable', Rule::in(ETATS_PRODUIT)],
            'pourcentage_reduction' => ['nullable', 'integer', 'min:0', 'max:100'],
            'prix_barre' => ['nullable', 'numeric', 'min:0'],
            // Vrais fichiers uploadés (multipart/form-data), stockés localement
            // par ProduitController — voir IMAGE_MAX_POIDS_KO / IMAGE_MIMES_AUTORISES.
            'images' => ['nullable', 'array', 'max:'.IMAGE_PRODUIT_MAX_PAR_ENVOI],
            'images.*' => ['file', 'image', 'mimes:'.IMAGE_MIMES_AUTORISES, 'max:'.IMAGE_MAX_POIDS_KO],
            // Barème de frais de livraison par localité — voir
            // ProduitController::stockerFraisLivraison().
            'frais_livraison' => ['nullable', 'array'],
            'frais_livraison.*.localite_id' => ['required_with:frais_livraison', 'exists:localites,id'],
            'frais_livraison.*.montant' => ['required_with:frais_livraison', 'numeric', 'min:0'],
            // Création d'un produit d'Ordi'Space par l'admin : entrée de stock
            // « achat-vente » générée avec le prix d'achat (`prix`) et la quantité
            // (`quantite_stock`) — voir StockEntreeProduitService. Ignoré en modification.
            // Mode de vente d'un produit fournisseur : dépôt-vente (appareils déposés
            // chez Ordi'Space, numéros déclarés) ou sous-traitance (il garde le produit).
            'mode_vente' => ['nullable', Rule::in([MODE_VENTE_DEPOT, MODE_VENTE_SOUS_TRAITANCE])],
            'lieu_depot_id' => ['nullable', 'integer', Rule::exists('stock_lieux', 'id')->where('statut', 'actif')],
            'numeros_serie_depot' => ['nullable', 'array', 'max:500'],
            'numeros_serie_depot.*' => ['nullable', 'string', 'max:100'],
            'entree_stock' => ['nullable', 'array'],
            'entree_stock.fournisseur_id' => ['required_with:entree_stock', 'integer', 'exists:fournisseurs,user_id'],
            'entree_stock.lieu_id' => ['required_with:entree_stock', 'integer', Rule::exists('stock_lieux', 'id')->where('statut', 'actif')],
            'entree_stock.frais_approche' => ['nullable', 'numeric', 'min:0'],
            'entree_stock.reference_bon' => ['nullable', 'string', 'max:80'],
            'entree_stock.numeros_serie' => ['nullable', 'array', 'max:500'],
            'entree_stock.numeros_serie.*' => ['nullable', 'string', 'max:100'],
            'bon_livraison_stock' => ['nullable', 'file', 'mimes:jpg,jpeg,png,pdf', 'max:10240'],
        ];
    }

    public function messages(): array
    {
        return [
            'entree_stock.fournisseur_id.required_with' => 'Le fournisseur d’achat est obligatoire pour l’entrée de stock.',
            'entree_stock.lieu_id.required_with' => 'Le lieu de stockage est obligatoire pour l’entrée de stock.',
            'lieu_depot_id.exists' => 'Ce lieu de dépôt n’existe pas ou n’est plus actif.',
            'entree_stock.lieu_id.exists' => 'Ce lieu de stockage n’existe pas ou n’est plus actif.',
        ];
    }

    public function withValidator(Validator $validator): void
    {
        $validator->after(function (Validator $validator) {
            $numeros = collect($this->input('numeros_serie_depot', []))
                ->map(fn ($n) => \App\Services\Stock\StockConst::normaliserCode((string) $n))->filter();
            if ($numeros->count() !== $numeros->unique()->count()) {
                $validator->errors()->add('numeros_serie_depot', 'Un même numéro de série est saisi deux fois.');
            }

            $lignes = collect($this->input('frais_livraison', []));
            $localiteIds = $lignes->pluck('localite_id')->filter();

            if ($localiteIds->count() !== $localiteIds->unique()->count()) {
                $validator->errors()->add('frais_livraison', 'Une même localité ne peut apparaître qu\'une seule fois dans le barème.');
            }
        });
    }
}
