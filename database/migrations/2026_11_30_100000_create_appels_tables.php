<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Appels internes (audio dans l'app, WebRTC) depuis les discussions produit :
 * Commercial / Fournisseur <-> Coordinateur. Le backend n'a pas de temps réel :
 * l'état de l'appel et les signaux WebRTC (offre, réponse, candidats ICE)
 * transitent par ces tables, lues par interrogation régulière.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('appels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appelant_id')->constrained('users')->cascadeOnDelete();
            // Null tant qu'un appel « vers la coordination » n'est pas décroché :
            // il sonne chez tous les coordinateurs, le premier qui répond le prend.
            $table->foreignId('appele_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('vers_coordination')->default(false);
            $table->foreignId('produit_id')->nullable()->constrained('produits')->nullOnDelete();
            $table->string('statut', 20)->index();
            $table->timestamp('debut_at')->nullable();
            $table->timestamp('fin_at')->nullable();
            // Dernier signe de vie de chaque côté : un appel dont un participant a
            // fermé l'app (sans raccrocher) est clos au bout de APPEL_INACTIVITE_SECONDES.
            $table->timestamp('vu_appelant_at')->nullable();
            $table->timestamp('vu_appele_at')->nullable();
            $table->timestamps();
        });

        Schema::create('signaux_appel', function (Blueprint $table) {
            $table->id();
            $table->foreignId('appel_id')->constrained('appels')->cascadeOnDelete();
            $table->foreignId('emetteur_id')->constrained('users')->cascadeOnDelete();
            $table->string('type', 20);
            $table->longText('contenu');
            $table->timestamp('created_at')->nullable();
            $table->index(['appel_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('signaux_appel');
        Schema::dropIfExists('appels');
    }
};
