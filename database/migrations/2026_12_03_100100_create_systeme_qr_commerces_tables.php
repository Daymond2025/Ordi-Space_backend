<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Système QR Commerces (repris de Daymond) : le Recruteur scanne une affiche
 * QR vierge, l'associe au code de parrainage d'un commerçant (compte client
 * Ordi'Space), puis enregistre le commerce (photos, activité, GPS).
 *
 * Correspondances avec Daymond : agents_terrain → users (type recruteur) +
 * recruteurs (ville) ; agent_id → recruteur_id ; seller_id → client_id
 * (users.id du commerçant) ; affiliate_link → lien/code de parrainage.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruteurs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('ville', 100)->nullable();
            $table->timestamps();
        });

        Schema::create('recruteur_wallets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recruteur_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->integer('instant_balance')->default(0);
            $table->integer('weekly_balance')->default(0);
            $table->integer('total_earned')->default(0);
            $table->timestamps();
        });

        Schema::create('recruteur_wallet_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recruteur_wallet_id')->constrained('recruteur_wallets')->cascadeOnDelete();
            $table->enum('type', ['instant_commission', 'weekly_payment', 'withdrawal']);
            $table->integer('amount');
            $table->string('description')->nullable();
            $table->string('week_ref', 10)->nullable();
            $table->enum('status', ['pending', 'paid', 'processed'])->default('pending');
            $table->timestamps();
        });

        Schema::create('qr_templates', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('file_path');
            $table->integer('qr_x')->default(0);
            $table->integer('qr_y')->default(0);
            $table->integer('qr_width')->default(200);
            $table->integer('qr_height')->default(200);
            $table->integer('text_x')->default(0);
            $table->integer('text_y')->default(0);
            $table->integer('font_size')->default(20);
            $table->string('text_color', 10)->default('#000000');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('qr_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('template_id')->constrained('qr_templates')->restrictOnDelete();
            $table->integer('quantity');
            $table->string('prefix', 10)->default('ABJ');
            $table->enum('status', ['pending', 'processing', 'done', 'failed'])->default('pending');
            $table->string('zip_path')->nullable();
            $table->integer('generated_count')->default(0);
            $table->text('error_message')->nullable();
            $table->timestamps();
        });

        Schema::create('qr_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('batch_id')->constrained('qr_batches')->restrictOnDelete();
            $table->string('qr_identifier', 50)->unique();
            $table->enum('status', ['non_configure', 'configure', 'actif', 'desactive'])->default('non_configure');
            $table->foreignId('client_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recruteur_id')->nullable()->constrained('users')->nullOnDelete();
            $table->text('affiliate_link')->nullable();
            $table->integer('scan_count')->default(0);
            $table->timestamp('last_scanned_at')->nullable();
            $table->timestamps();
        });

        Schema::create('qr_posters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('qr_code_id')->constrained('qr_codes')->cascadeOnDelete();
            $table->string('file_path');
            $table->timestamps();
        });

        Schema::create('commerces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recruteur_id')->constrained('users')->restrictOnDelete();
            $table->foreignId('qr_code_id')->unique()->constrained('qr_codes')->restrictOnDelete();
            $table->foreignId('client_id')->constrained('users')->restrictOnDelete();
            $table->string('name');
            $table->string('manager_name');
            $table->string('phone', 20)->unique();
            $table->enum('activity', [
                'boutique', 'magasin', 'restaurant', 'mobile_money',
                'cybercafe', 'pharmacie', 'salon', 'librairie', 'autres',
            ]);
            $table->enum('status', ['actif', 'inactif', 'suspendu'])->default('actif');
            $table->integer('scan_count')->default(0);
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->timestamps();
        });

        Schema::create('commerce_photos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('commerce_id')->constrained('commerces')->cascadeOnDelete();
            $table->enum('type', ['facade', 'interior']);
            $table->string('file_path');
            $table->timestamps();
        });

        Schema::create('recruteur_weekly_progress', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recruteur_id')->constrained('users')->cascadeOnDelete();
            $table->date('week_start');
            $table->date('week_end');
            $table->json('daily_counts')->nullable();
            $table->integer('total_commerces')->default(0);
            $table->enum('status', ['in_progress', 'paid', 'closed'])->default('in_progress');
            $table->timestamp('paid_at')->nullable();
            $table->integer('payment_amount')->default(0);
            $table->timestamps();

            $table->unique(['recruteur_id', 'week_start']);
        });

        Schema::create('recruteur_withdrawal_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('recruteur_id')->constrained('users')->cascadeOnDelete();
            $table->integer('amount');
            $table->string('method', 50);
            $table->string('details', 255);
            $table->string('reference', 100)->nullable()->unique();
            $table->enum('status', ['enattente', 'valide', 'refuse', 'annule'])->default('enattente');
            $table->text('remarque')->nullable();
            $table->foreignId('admin_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('recruteur_withdrawal_requests');
        Schema::dropIfExists('recruteur_weekly_progress');
        Schema::dropIfExists('commerce_photos');
        Schema::dropIfExists('commerces');
        Schema::dropIfExists('qr_posters');
        Schema::dropIfExists('qr_codes');
        Schema::dropIfExists('qr_batches');
        Schema::dropIfExists('qr_templates');
        Schema::dropIfExists('recruteur_wallet_transactions');
        Schema::dropIfExists('recruteur_wallets');
        Schema::dropIfExists('recruteurs');
    }
};
