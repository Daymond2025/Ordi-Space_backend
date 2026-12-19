<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Message WhatsApp de bienvenue (lien de l'app client) envoyé automatiquement
 * au client créé par un admin, un commercial ou un coordinateur — voir
 * App\Services\Whatsapp\WhatsappBienvenueClient. null = jamais envoyé (Twilio
 * non configuré, échec, ou client créé avant cette fonctionnalité).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->timestamp('bienvenue_whatsapp_envoye_le')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('clients', function (Blueprint $table) {
            $table->dropColumn('bienvenue_whatsapp_envoye_le');
        });
    }
};
