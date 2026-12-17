<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Suivi du client par l'Admin/le Coordinateur (écran détail commande) : motif
 * saisi quand le client est injoignable, que le numéro est incorrect ou que
 * la livraison est reportée, et nouvelle date de livraison en cas de report.
 * Vidés dès que la commande quitte ces statuts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commandes', function (Blueprint $table) {
            $table->string('motif_statut', 500)->nullable()->after('statut_commande');
            $table->dateTime('date_report')->nullable()->after('motif_statut');
        });
    }

    public function down(): void
    {
        Schema::table('commandes', function (Blueprint $table) {
            $table->dropColumn(['motif_statut', 'date_report']);
        });
    }
};
