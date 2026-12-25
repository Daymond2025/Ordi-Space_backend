<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Ajustement de commission par l'Admin (détail commande) : l'écriture ne peut
 * pas porter commande_id (contrainte unique commande/type : un seul crédit et
 * une seule reprise par commande). commande_ajustee_id la rattache quand même
 * à sa commande, pour que la comptabilité l'impute à la bonne vente.
 * Les ajustements déjà passés sont retrouvés par leur libellé.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Nom de clé étrangère explicite : le nom généré dépasse la limite de 64 caractères de MySQL.
        if (! Schema::hasColumn('transactions_portefeuille_commerciaux', 'commande_ajustee_id')) {
            Schema::table('transactions_portefeuille_commerciaux', function (Blueprint $table) {
                $table->unsignedBigInteger('commande_ajustee_id')->nullable()->after('commande_id');
            });
        }
        Schema::table('transactions_portefeuille_commerciaux', function (Blueprint $table) {
            $table->foreign('commande_ajustee_id', 'tpc_commande_ajustee_id_foreign')->references('id')->on('commandes')->nullOnDelete();
        });

        DB::table('transactions_portefeuille_commerciaux')
            ->whereNull('commande_id')
            ->where('libelle', 'like', 'Ajustement commission commande n°%')
            ->get(['id', 'libelle'])
            ->each(function ($t) {
                $id = (int) preg_replace('/\D/', '', substr($t->libelle, strlen('Ajustement commission commande n°')));
                if ($id > 0 && DB::table('commandes')->where('id', $id)->exists()) {
                    DB::table('transactions_portefeuille_commerciaux')->where('id', $t->id)->update(['commande_ajustee_id' => $id]);
                }
            });
    }

    public function down(): void
    {
        Schema::table('transactions_portefeuille_commerciaux', function (Blueprint $table) {
            $table->dropForeign('tpc_commande_ajustee_id_foreign');
            $table->dropColumn('commande_ajustee_id');
        });
    }
};
