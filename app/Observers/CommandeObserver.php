<?php

namespace App\Observers;

use App\Models\Commande;
use App\Services\NotificationService as N;
use App\Services\Stock\StockCommandeService;
use Illuminate\Support\Facades\DB;

/**
 * Notifications liées au cycle de vie d'une commande, quel que soit le chemin
 * qui la crée ou la fait avancer (commercial, client, lien de vente, livreur,
 * coordinateur). Le changement est capturé tout de suite (une commande est
 * parfois ré-enregistrée dans la même transaction, ce qui effacerait
 * wasChanged), l'envoi n'a lieu qu'après commit (DB::afterCommit), jamais
 * pour une transaction annulée.
 */
class CommandeObserver
{
    public function created(Commande $commande): void
    {
        if ($commande->statut_commande !== STATUT_COMMANDE_EN_ATTENTE) {
            return;
        }

        // Commande programmée : la coordination sera prévenue à sa date de
        // transmission (NotificationService::transmettreCommandesProgrammees).
        if ($commande->date_transmission && $commande->date_transmission->isFuture()) {
            return;
        }

        DB::afterCommit(fn () => N::nouvelleCommandePourCoordination($commande));
    }

    public function updated(Commande $commande): void
    {
        if (! $commande->wasChanged('statut_commande')) {
            return;
        }

        $statut = $commande->statut_commande;

        // Commission du commercial : créditée quand la commande est livrée
        // (quel que soit le chemin : livreur, feuille de statut, Admin,
        // commande numérique livrée dès sa validation), jamais à la validation.
        if ($statut === STATUT_COMMISSION_COMMERCIAL_CREDITEE) {
            $commande->crediterCommissionCommercialSiEligible();
        }

        // Module Stock : réservation, sortie, vente, libération des unités (§6 du cahier des charges).
        StockCommandeService::surChangementStatut($commande);
        DB::afterCommit(fn () => N::sansEchec(fn () => $this->notifierStatut($commande, $statut)));
    }

    private function notifierStatut(Commande $commande, string $statut): void
    {
        $id = $commande->id;
        $lien = "/commande/{$id}";
        $commercial = N::commercialDe($commande);
        $client = $commande->client_id;

        // Commande traitée : l'alerte « à valider » ne sonne plus chez les
        // autres coordinateurs ; préparée/expédiée : plus chez le fournisseur.
        if ($statut !== STATUT_COMMANDE_EN_ATTENTE) {
            N::desamorcer('commande_nouvelle', $lien);
        }
        if (! in_array($statut, [STATUT_COMMANDE_EN_ATTENTE, STATUT_COMMANDE_VALIDEE], true)) {
            N::desamorcer('commande_a_preparer', $lien);
        }

        switch ($statut) {
            case STATUT_COMMANDE_VALIDEE:
                N::notifier($commercial, 'commande_validee', 'Commande confirmée', "La commande n°{$id} a été confirmée par la coordination.", $lien);
                N::notifier(N::fournisseursDe($commande), 'commande_a_preparer', 'Commande à préparer', "La commande n°{$id} contient vos produits : préparez le colis.", $lien, urgente: true);
                N::notifier($client, 'commande_validee', 'Commande confirmée', "Votre commande n°{$id} est confirmée. Nous préparons sa livraison.", "/mes-commandes/{$id}");
                break;

            case STATUT_COMMANDE_EN_LIVRAISON:
                N::notifier($commercial, 'commande_en_livraison', 'Commande en livraison', "Un livreur est en route pour la commande n°{$id}.", $lien);
                N::notifier($client, 'commande_en_livraison', 'Votre commande arrive', "Un livreur est en route avec votre commande n°{$id}.", "/mes-commandes/{$id}");
                break;

            case STATUT_COMMANDE_LIVREE:
                N::notifier($commercial, 'commande_livree', 'Commande livrée et payée', "La commande n°{$id} a été livrée et payée.", $lien);
                N::notifier($client, 'commande_livree', 'Commande livrée', "Votre commande n°{$id} a été livrée. Merci pour votre confiance !", "/mes-commandes/{$id}");
                N::notifier(N::coordinateursDe($commande), 'commande_livree', 'Commande livrée et payée', "La commande n°{$id} a été livrée et payée.", $lien);
                break;

            case STATUT_COMMANDE_ANNULEE:
                N::notifier(
                    $commercial,
                    'commande_annulee',
                    'Commande annulée',
                    "La commande n°{$id} a été annulée.".($commande->motif_statut ? " Motif : {$commande->motif_statut}" : ''),
                    $lien,
                    urgente: true,
                );
                N::notifier($client, 'commande_annulee', 'Commande annulée', "Votre commande n°{$id} a été annulée. Contactez-nous pour toute question.", "/mes-commandes/{$id}");
                break;

            case STATUT_COMMANDE_REPORTEE:
                $date = $commande->date_report?->locale('fr')->translatedFormat('l j F à H\\hi');
                $motifTexte = $commande->motif_statut ? " Motif : {$commande->motif_statut}" : '';
                N::notifier(
                    $commercial,
                    'commande_reportee',
                    'Commande reportée',
                    "La livraison de la commande n°{$id} est reportée".($date ? " au {$date}" : '').".{$motifTexte}",
                    $lien,
                );
                N::notifier(
                    $client,
                    'commande_reportee',
                    'Livraison reportée',
                    $date
                        ? "La livraison de votre commande n°{$id} est reportée au {$date}."
                        : "La livraison de votre commande n°{$id} est reportée. Nous vous recontactons.",
                    "/mes-commandes/{$id}",
                );
                break;

            case STATUT_COMMANDE_CLIENT_INJOIGNABLE:
            case STATUT_COMMANDE_NUMERO_INCORRECT:
                $motif = $statut === STATUT_COMMANDE_CLIENT_INJOIGNABLE ? 'client injoignable' : 'numéro incorrect';
                N::notifier(
                    array_filter([...N::coordinateursDe($commande), $commercial]),
                    'commande_probleme',
                    'Problème sur une commande',
                    "Commande n°{$id} : {$motif}.".($commande->motif_statut ? " Motif : {$commande->motif_statut}" : ' Une action est nécessaire.'),
                    $lien,
                    urgente: true,
                );
                break;
        }
    }
}
