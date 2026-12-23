<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Entrée de stock saisie depuis la création d'un produit Ordi'Space par l'admin :
 * à sa validation par le DG, les unités sont publiées automatiquement sur ce produit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_entrees', function (Blueprint $table) {
            $table->foreignId('produit_catalogue_id')->nullable()->after('lieu_id')->constrained('produits')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_entrees', function (Blueprint $table) {
            $table->dropConstrainedForeignId('produit_catalogue_id');
        });
    }
};
