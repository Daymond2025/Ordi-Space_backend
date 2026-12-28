<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suppression définitive d'un fournisseur (SuppressionFournisseur) : les écritures
 * financières passées (portefeuille, commissions externes, retours) et les produits
 * déjà commandés restent pour la comptabilité et l'historique des commandes, sans
 * lien vers un fournisseur qui n'existe plus. Les clés étrangères qui bloquaient
 * (ou effaçaient en cascade) ces lignes sont retirées ; les colonnes restent indexées.
 */
return new class extends Migration
{
    private const CLES = [
        'produits' => ['fournisseur_id'],
        'transactions_portefeuille_fournisseurs' => ['fournisseur_id'],
        'achats_externes' => ['fournisseur_id', 'produit_id'],
        'retours' => ['fournisseur_id'],
    ];

    public function up(): void
    {
        foreach (self::CLES as $table => $colonnes) {
            Schema::table($table, function (Blueprint $t) use ($colonnes) {
                foreach ($colonnes as $colonne) {
                    $t->dropForeign([$colonne]);
                }
            });
        }
    }

    public function down(): void
    {
        Schema::table('produits', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('user_id')->on('fournisseurs')->cascadeOnDelete());
        Schema::table('transactions_portefeuille_fournisseurs', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('user_id')->on('fournisseurs')->restrictOnDelete());
        Schema::table('achats_externes', function (Blueprint $t) {
            $t->foreign('produit_id')->references('id')->on('produits')->cascadeOnDelete();
            $t->foreign('fournisseur_id')->references('id')->on('users')->cascadeOnDelete();
        });
        Schema::table('retours', fn (Blueprint $t) => $t->foreign('fournisseur_id')->references('user_id')->on('fournisseurs')->restrictOnDelete());
    }
};
