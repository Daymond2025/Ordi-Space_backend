<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reprise des données existantes dans le module stock :
 * - stock_colis : le prix d'achat (donc la marge) d'une vente passée peut être
 *   inconnu → « Non disponible », jamais 0 ; `origine` distingue l'historique repris.
 * - stock_produits : quantité déjà présente au catalogue au moment de la reprise,
 *   pas encore identifiée par numéro de série. Elle est « absorbée » à la première
 *   publication des unités saisies, pour ne pas compter deux fois le même stock.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_colis', function (Blueprint $table) {
            $table->decimal('prix_achat', 12, 2)->nullable()->change();
            $table->decimal('marge_reelle', 12, 2)->nullable()->change();
            $table->string('origine', 20)->nullable()->after('date_livraison'); // null = module | reprise
        });
        Schema::table('stock_produits', function (Blueprint $table) {
            $table->unsignedInteger('quantite_catalogue_reprise')->default(0)->after('catalogues');
            $table->timestamp('repris_le')->nullable()->after('quantite_catalogue_reprise');
        });
    }

    public function down(): void
    {
        Schema::table('stock_produits', function (Blueprint $table) {
            $table->dropColumn(['quantite_catalogue_reprise', 'repris_le']);
        });
        Schema::table('stock_colis', function (Blueprint $table) {
            $table->dropColumn('origine');
        });
    }
};
