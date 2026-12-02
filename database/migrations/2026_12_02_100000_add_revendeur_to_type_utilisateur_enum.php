<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Nouveau rôle "revendeur" : apporteur d'affaire qui revend les produits du
 * catalogue Ordi'Space depuis sa propre app (même Boutique que le Livreur).
 */
return new class extends Migration
{
    private const ROLES = ['fournisseur', 'commercial', 'coordinateur', 'client', 'livreur', 'technicien_maintenance', 'administrateur', 'partenaire'];

    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('type_utilisateur', [...self::ROLES, 'revendeur'])->change();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->enum('type_utilisateur', self::ROLES)->change();
        });
    }
};
