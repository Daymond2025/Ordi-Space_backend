<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Présence « en ligne » : dernière requête API authentifiée de l'utilisateur
 * (MarquerActiviteUtilisateur), distincte de derniere_connexion (le login).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('derniere_activite')->nullable()->after('derniere_connexion')->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['derniere_activite']);
            $table->dropColumn('derniere_activite');
        });
    }
};
