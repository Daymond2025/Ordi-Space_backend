<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tutoriels', function (Blueprint $table) {
            // Vidéo téléversée depuis l'appareil de l'Admin (chemin relatif sur
            // le disque public) — alternative au lien YouTube (url_video).
            $table->string('fichier_video')->nullable()->after('url_video');
        });
    }

    public function down(): void
    {
        Schema::table('tutoriels', function (Blueprint $table) {
            $table->dropColumn('fichier_video');
        });
    }
};
