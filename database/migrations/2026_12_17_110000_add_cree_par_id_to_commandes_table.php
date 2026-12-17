<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Qui a saisi la commande (commercial, coordinateur, admin, client). Un
 * coordinateur qui vend depuis son application reste ainsi identifié comme
 * vendeur, alors que la commande est rattachée à l'agent IA (commercial_id)
 * et que coordinateur_id ne se remplit qu'à la validation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('commandes', function (Blueprint $table) {
            $table->foreignId('cree_par_id')->nullable()->after('coordinateur_id')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('commandes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cree_par_id');
        });
    }
};
