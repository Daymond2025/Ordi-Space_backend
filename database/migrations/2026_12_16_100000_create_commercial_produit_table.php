<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Produits assignés à un commercial par le Coordinateur ou l'Admin. Un
 * commercial sans aucune ligne ici voit tout le catalogue ; dès qu'il en a au
 * moins une, il ne voit et ne vend plus que ses produits assignés (voir
 * Commercial::produitsAutorises()). Un même produit peut être assigné à
 * plusieurs commerciaux.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('commercial_produit', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commercial_id')->constrained('commerciaux', 'user_id')->cascadeOnDelete();
            $table->foreignId('produit_id')->constrained('produits')->cascadeOnDelete();
            $table->foreignId('assigne_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['commercial_id', 'produit_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('commercial_produit');
    }
};
