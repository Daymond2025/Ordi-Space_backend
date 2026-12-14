<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Jetons d'accès au serveur MCP (connecteur Claude de l'Admin). Distincts des
 * jetons Sanctum : un jeton MCP n'ouvre que /mcp (lecture seule), jamais l'API
 * de l'application. Seule l'empreinte SHA-256 est stockée.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('jetons_mcp', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->string('nom', 100);
            $table->string('empreinte', 64)->unique();
            $table->string('fin_du_jeton', 8);
            $table->timestamp('derniere_utilisation')->nullable();
            $table->timestamp('revoque_le')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('jetons_mcp');
    }
};
