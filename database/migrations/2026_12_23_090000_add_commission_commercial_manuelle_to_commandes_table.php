<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Détail commande (Admin) : l'administrateur peut fixer lui-même la
 * commission du commercial. Le montant saisi est rangé dans
 * commandes.commission_commercial et ce drapeau empêche qu'il soit
 * recalculé à partir des lignes au moment du crédit (livraison).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commandes', function (Blueprint $table) {
            $table->boolean('commission_commercial_manuelle')->default(false)->after('commission_commercial');
        });
    }

    public function down(): void
    {
        Schema::table('commandes', function (Blueprint $table) {
            $table->dropColumn('commission_commercial_manuelle');
        });
    }
};
