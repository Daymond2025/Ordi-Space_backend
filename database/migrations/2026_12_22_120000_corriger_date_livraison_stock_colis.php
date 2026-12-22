<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sur MySQL, la première colonne TIMESTAMP non nulle d'une table reçoit
 * implicitement « ON UPDATE CURRENT_TIMESTAMP » : la date de livraison d'un
 * colis serait réécrite à chaque modification de la ligne. On la fige.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'mysql' && Schema::hasTable('stock_colis')) {
            DB::statement('ALTER TABLE stock_colis MODIFY date_livraison TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP');
        }
    }

    public function down(): void
    {
        // Rien à rétablir : l'ancien comportement était un effet de bord.
    }
};
