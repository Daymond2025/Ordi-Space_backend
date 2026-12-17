<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retrait d'un produit déjà commandé : il ne peut pas être effacé (les
 * commandes, commissions et garanties y renvoient), il est donc retiré de la
 * plateforme (deleted_at) — invisible de tous les catalogues et listes, mais
 * l'historique des commandes garde son nom et sa photo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produits', function (Blueprint $table) {
            $table->softDeletes();
        });
    }

    public function down(): void
    {
        Schema::table('produits', function (Blueprint $table) {
            $table->dropSoftDeletes();
        });
    }
};
