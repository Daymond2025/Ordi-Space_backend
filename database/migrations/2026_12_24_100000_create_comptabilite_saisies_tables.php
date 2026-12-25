<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Comptabilité, saisies à la main (fiche technique de la direction, 24/12/2026) :
 * comptes, opérations d'argent (dépenses, charges fixes payées, avances,
 * investissements, montants sécurisés, règlements, ajustements), charges fixes,
 * autres sommes à payer, investissements, objectifs, vérifications de caisse,
 * trace des changements et frais confirmés au passage « Livré et payé ».
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('compta_comptes', function (Blueprint $t) {
            $t->id();
            $t->string('nom', 80);
            $t->string('type', 30); // orange_money, wave, mtn, moov, especes, banque, autre
            $t->unsignedSmallInteger('ordre')->default(0);
            $t->boolean('actif')->default(true);
            $t->timestamps();
        });

        Schema::create('compta_charges_fixes', function (Blueprint $t) {
            $t->id();
            $t->string('libelle', 150);
            $t->string('type', 80)->nullable();
            $t->decimal('montant', 14, 2);
            $t->string('beneficiaire', 150)->nullable();
            $t->unsignedTinyInteger('jour_paiement')->nullable();
            $t->boolean('salaire')->default(false);
            $t->date('debut');
            $t->date('fin')->nullable();
            $t->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('compta_dettes', function (Blueprint $t) {
            $t->id();
            $t->string('libelle', 150);
            $t->string('type', 80)->nullable();
            $t->string('beneficiaire', 150)->nullable();
            $t->decimal('montant', 14, 2);
            $t->date('date_dette');
            $t->date('echeance')->nullable();
            $t->text('note')->nullable();
            $t->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('compta_investissements', function (Blueprint $t) {
            $t->id();
            $t->string('type', 80);
            $t->string('libelle', 150);
            $t->unsignedInteger('quantite')->nullable();
            $t->decimal('montant', 14, 2);
            $t->date('date_investissement');
            $t->foreignId('stock_produit_id')->nullable()->constrained('stock_produits')->nullOnDelete();
            $t->date('date_retour_prevue')->nullable();
            $t->decimal('montant_perdu', 14, 2)->default(0);
            $t->date('date_perte')->nullable();
            $t->boolean('termine')->default(false);
            $t->text('note')->nullable();
            $t->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('compta_operations', function (Blueprint $t) {
            $t->id();
            // depense, charge, avance, investissement, retour, securise, reglement, apport, ajustement
            $t->string('nature', 20)->index();
            $t->smallInteger('sens'); // 1 entrée, -1 sortie (0 : déplacement interne, ex. sécurisé)
            $t->string('type', 80)->nullable();
            $t->string('libelle', 190);
            $t->decimal('montant', 14, 2);
            $t->date('date_operation')->index();
            $t->foreignId('compte_id')->nullable()->constrained('compta_comptes')->nullOnDelete();
            $t->string('auteur', 120)->nullable();
            $t->foreignId('charge_fixe_id')->nullable()->constrained('compta_charges_fixes')->nullOnDelete();
            $t->string('periode', 7)->nullable(); // AAAA-MM d'une charge fixe
            $t->foreignId('dette_id')->nullable()->constrained('compta_dettes')->nullOnDelete();
            $t->foreignId('investissement_id')->nullable()->constrained('compta_investissements')->nullOnDelete();
            // Règlement d'une somme due par le système : commission, livraison…
            $t->string('objet', 40)->nullable();
            $t->unsignedBigInteger('commande_id')->nullable()->index();
            $t->string('beneficiaire', 150)->nullable();
            $t->boolean('deja_garde')->default(false);
            $t->string('recu')->nullable();
            $t->text('note')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('compta_objectifs', function (Blueprint $t) {
            $t->id();
            $t->string('sorte', 10); // vendre | gagner
            $t->string('libelle', 150);
            $t->decimal('montant', 14, 2);
            $t->date('debut');
            $t->unsignedTinyInteger('mois');
            $t->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
            $t->softDeletes();
        });

        Schema::create('compta_verifications', function (Blueprint $t) {
            $t->id();
            $t->dateTime('date_verification')->index();
            $t->json('lignes'); // [{compte_id, nom, montant}]
            $t->decimal('total_compte', 14, 2);
            $t->decimal('attendu', 14, 2)->nullable();
            $t->text('note')->nullable();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        Schema::create('compta_traces', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('action', 20); // creation, modification, suppression, paiement
            $t->string('objet', 40);
            $t->unsignedBigInteger('objet_id')->nullable();
            $t->string('libelle', 190);
            $t->decimal('ancien_montant', 14, 2)->nullable();
            $t->decimal('nouveau_montant', 14, 2)->nullable();
            $t->json('details')->nullable();
            $t->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('commande_frais', function (Blueprint $t) {
            $t->id();
            $t->foreignId('commande_id')->unique()->constrained('commandes')->cascadeOnDelete();
            $t->json('bonus')->nullable(); // [{nom, cout, livraison_offerte}]
            $t->decimal('livraison_client', 14, 2)->nullable();
            $t->decimal('cout_livreur', 14, 2)->nullable();
            $t->decimal('commission_relais', 14, 2)->nullable();
            $t->decimal('frais_mobile_money', 14, 2)->default(0);
            $t->decimal('carton', 14, 2)->default(0);
            $t->decimal('montant_plus', 14, 2)->default(0);
            $t->decimal('perte_annulation', 14, 2)->nullable();
            $t->string('raison_annulation', 255)->nullable();
            $t->foreignId('confirme_par')->nullable()->constrained('users')->nullOnDelete();
            $t->timestamps();
        });

        $maintenant = now();
        DB::table('compta_comptes')->insert(collect([
            ['Orange Money', 'orange_money'], ['Wave', 'wave'], ['MTN Money', 'mtn'],
            ['Moov Money', 'moov'], ['Espèces', 'especes'], ['Banque', 'banque'],
        ])->map(fn ($c, $i) => ['nom' => $c[0], 'type' => $c[1], 'ordre' => $i, 'actif' => true, 'created_at' => $maintenant, 'updated_at' => $maintenant])->all());

        // Date de départ : les commissions et livraisons des ventes livrées avant
        // cette date sont considérées comme déjà réglées (pas de rattrapage).
        if (Schema::hasTable('parametres') && ! DB::table('parametres')->where('cle', 'compta_date_depart')->exists()) {
            DB::table('parametres')->insert(['cle' => 'compta_date_depart', 'valeur' => $maintenant->toDateString(), 'created_at' => $maintenant, 'updated_at' => $maintenant]);
        }
    }

    public function down(): void
    {
        foreach (['commande_frais', 'compta_traces', 'compta_verifications', 'compta_objectifs', 'compta_operations', 'compta_investissements', 'compta_dettes', 'compta_charges_fixes', 'compta_comptes'] as $table) {
            Schema::dropIfExists($table);
        }
        if (Schema::hasTable('parametres')) {
            DB::table('parametres')->where('cle', 'compta_date_depart')->delete();
        }
    }
};
