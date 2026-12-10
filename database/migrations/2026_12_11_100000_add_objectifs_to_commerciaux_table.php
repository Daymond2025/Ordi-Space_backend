<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Objectifs mensuels individuels d'un commercial (tableau de performance
 * Admin). Nuls = l'objectif par défaut de sa catégorie (interne /
 * indépendant, paramètre « objectifs_commerciaux ») s'applique.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commerciaux', function (Blueprint $table) {
            $table->unsignedInteger('objectif_ventes_mensuel')->nullable()->after('solde_portefeuille');
            $table->decimal('objectif_ca_mensuel', 14, 2)->nullable()->after('objectif_ventes_mensuel');
        });
    }

    public function down(): void
    {
        Schema::table('commerciaux', function (Blueprint $table) {
            $table->dropColumn(['objectif_ventes_mensuel', 'objectif_ca_mensuel']);
        });
    }
};
