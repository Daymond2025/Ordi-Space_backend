<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mode de vente choisi par le fournisseur :
 * - sous_traitance (défaut, circuit historique) : il garde le produit et le fait livrer ;
 * - depot_vente : il dépose les appareils dans un lieu d'Ordi'Space (numéros de série
 *   déclarés) ; une entrée de stock « dépôt-vente » est préparée à la publication.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produits', function (Blueprint $table) {
            $table->string('mode_vente', 20)->default('sous_traitance')->after('type_livraison');
            $table->json('numeros_serie_depot')->nullable()->after('mode_vente');
            $table->foreignId('lieu_depot_id')->nullable()->after('numeros_serie_depot')->constrained('stock_lieux')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('produits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('lieu_depot_id');
            $table->dropColumn(['mode_vente', 'numeros_serie_depot']);
        });
    }
};
