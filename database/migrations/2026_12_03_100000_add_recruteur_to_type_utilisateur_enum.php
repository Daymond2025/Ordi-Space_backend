<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nouveau rôle "recruteur" (ex-« agent terrain » Daymond) : recrute des
 * commerces sur le terrain, leur pose une affiche QR Ordi'Space et touche une
 * commission par commerce + une rémunération hebdomadaire.
 */
return new class extends Migration
{
    private const ROLES = ['fournisseur', 'commercial', 'coordinateur', 'client', 'livreur', 'technicien_maintenance', 'administrateur', 'partenaire', 'revendeur'];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('type_utilisateur', [...self::ROLES, 'recruteur'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('type_utilisateur', self::ROLES)->change();
        });
    }
};
