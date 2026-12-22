<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\Stock\StockRepriseService;
use Illuminate\Console\Command;

/**
 * Reprise de l'existant dans le module stock (fiches produits depuis le catalogue,
 * historique des ventes livrées). Par défaut : aperçu seulement.
 *
 *   php artisan stock:reprise-existant              → aperçu, rien n'est écrit
 *   php artisan stock:reprise-existant --appliquer --auteur=1
 */
class RepriseExistantStock extends Command
{
    protected $signature = 'stock:reprise-existant {--appliquer : Écrit réellement les données} {--auteur= : Id de l’administrateur qui lance la reprise}';

    protected $description = 'Nourrit le module stock avec le catalogue et les ventes déjà livrées (aperçu par défaut).';

    public function handle(): int
    {
        $a = StockRepriseService::analyser();
        $this->info('Fiches produits à créer : '.count($a['produits']['a_creer']).' (déjà reliées : '.$a['produits']['deja_relies'].', produits numériques exclus : '.$a['produits']['exclus_numeriques'].')');
        $this->info('Ventes livrées à reprendre : '.$a['ventes']['unites'].' article(s) sur '.$a['ventes']['commandes'].' commande(s), dont '.$a['ventes']['sans_prix_achat'].' sans prix d’achat connu');
        $this->info('Quantité au catalogue non identifiée : '.$a['quantites_catalogue']['chez_fournisseurs'].' chez les fournisseurs, '.$a['quantites_catalogue']['ordispace'].' chez Ordi’Space');

        if (! $this->option('appliquer')) {
            $this->comment('Aperçu seulement. Relancez avec --appliquer --auteur=ID pour écrire.');

            return self::SUCCESS;
        }
        $auteur = User::find($this->option('auteur'));
        if (! $auteur || $auteur->type_utilisateur !== ROLE_ADMINISTRATEUR) {
            $this->error('Indiquez --auteur=ID d’un compte administrateur.');

            return self::FAILURE;
        }
        $r = StockRepriseService::appliquer($auteur);
        $this->info("Reprise faite : {$r['produits_crees']} fiche(s) produit, {$r['colis_crees']} colis d’historique.");

        return self::SUCCESS;
    }
}
