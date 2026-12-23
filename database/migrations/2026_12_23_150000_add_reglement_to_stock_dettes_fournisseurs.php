<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Règlement des dettes fournisseurs du module stock (achats, ventes en
 * dépôt-vente, sous-traitance) : quand, comment et par qui elles ont été
 * payées. Le paiement apparaît en sortie d'argent dans la comptabilité.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_dettes_fournisseurs', function (Blueprint $table) {
            $table->timestamp('payee_le')->nullable()->after('statut');
            $table->string('mode_paiement', 30)->nullable()->after('payee_le');
            $table->string('reference_paiement', 100)->nullable()->after('mode_paiement');
            $table->foreignId('payee_par')->nullable()->after('reference_paiement')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('stock_dettes_fournisseurs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payee_par');
            $table->dropColumn(['payee_le', 'mode_paiement', 'reference_paiement']);
        });
    }
};
