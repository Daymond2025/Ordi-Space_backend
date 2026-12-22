<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module Stock (cahier des charges du 21/12/2026).
 *
 * Principe : le stock n'est jamais tapé à la main. Chaque article physique est
 * une ligne de `stock_unites` (un ordinateur = une unité identifiée par son
 * n° de série ; un accessoire en quantité = N unités sans numéro), et chaque
 * changement passe par une ligne de `stock_mouvements`, jamais modifiée ni
 * supprimée. Les quantités (physique / réservé / disponible) se calculent à
 * partir des unités.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_lieux', function (Blueprint $table) {
            $table->id();
            $table->string('nom', 120);
            $table->string('type', 20); // entrepot | point_relais
            $table->foreignId('localite_id')->nullable()->constrained('localites')->nullOnDelete();
            $table->string('commune', 80)->nullable(); // libellé (ou « Hors Abidjan »)
            $table->string('adresse', 255)->nullable();
            $table->decimal('latitude', 10, 7)->nullable();
            $table->decimal('longitude', 10, 7)->nullable();
            $table->foreignId('responsable_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('telephone', 30)->nullable();
            $table->string('commission_type', 12)->nullable(); // fixe | pourcentage
            $table->decimal('commission_valeur', 12, 2)->nullable();
            $table->string('statut', 12)->default('actif'); // actif | suspendu | ferme
            $table->timestamps();
        });

        Schema::create('stock_acces', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->unique()->constrained('users')->cascadeOnDelete();
            $table->string('role', 30); // gestionnaire | coordinateur | responsable_relais
            $table->foreignId('lieu_id')->nullable()->constrained('stock_lieux')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('stock_produits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('categorie_id')->nullable()->constrained('categories')->nullOnDelete();
            $table->string('marque', 60);
            $table->string('modele', 150);
            $table->string('processeur', 120)->nullable();
            $table->string('memoire_ram', 40)->nullable();
            $table->string('stockage', 60)->nullable();
            $table->string('ecran', 40)->nullable();
            $table->string('etat', 20); // neuf | reconditionne | occasion
            $table->boolean('suivi_serie')->default(true);
            $table->unsignedSmallInteger('garantie_mois')->default(0);
            $table->unsignedInteger('seuil_alerte')->default(1);
            $table->string('photo')->nullable();
            // Produit du catalogue de vente (table produits) : créé ou relié au premier « Publier ».
            $table->unsignedBigInteger('produit_id')->nullable()->index();
            $table->json('catalogues')->nullable(); // commerciaux, livreurs, client, site
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('stock_entrees', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 20)->unique()->nullable(); // ENT-2026-0001 (attribué à l'envoi)
            $table->unsignedBigInteger('fournisseur_id')->index(); // fournisseurs.user_id
            $table->string('type_transaction', 20); // achat_vente | depot_vente | sous_traitance
            $table->foreignId('lieu_id')->nullable()->constrained('stock_lieux')->nullOnDelete();
            $table->date('date_reception');
            $table->string('bon_livraison')->nullable();
            $table->string('reference_bon', 80)->nullable();
            $table->string('statut', 20)->default('brouillon'); // brouillon | a_valider | validee | refusee
            $table->text('motif_refus')->nullable();
            $table->foreignId('saisi_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('valide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('envoyee_le')->nullable();
            $table->timestamp('validee_le')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_lignes_entree', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entree_id')->constrained('stock_entrees')->cascadeOnDelete();
            $table->foreignId('stock_produit_id')->constrained('stock_produits');
            $table->string('numero_serie_fabricant', 100)->nullable();
            $table->string('numero_revendeur', 100)->nullable();
            $table->string('photo_etiquette')->nullable();
            $table->unsignedInteger('quantite')->default(1);
            $table->decimal('prix_achat', 12, 2);
            $table->decimal('prix_vente', 12, 2);
            $table->decimal('frais_approche', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::create('stock_unites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('stock_produit_id')->constrained('stock_produits');
            $table->foreignId('ligne_entree_id')->nullable()->constrained('stock_lignes_entree')->nullOnDelete();
            $table->foreignId('entree_id')->nullable()->constrained('stock_entrees')->nullOnDelete();
            $table->unsignedBigInteger('fournisseur_id')->nullable()->index();
            $table->string('type_transaction', 20);
            $table->string('numero_serie_fabricant', 100)->nullable()->unique();
            $table->string('numero_revendeur', 100)->nullable()->index();
            $table->string('photo_etiquette')->nullable();
            $table->decimal('prix_achat', 12, 2);
            $table->decimal('prix_vente', 12, 2);
            $table->decimal('frais_approche', 12, 2)->default(0);
            // Coûts déjà engagés sur l'unité (livraisons échouées, transport) : déduits à sa vente.
            $table->decimal('couts_anterieurs', 12, 2)->default(0);
            $table->string('statut', 20)->index();
            $table->foreignId('lieu_id')->nullable()->constrained('stock_lieux')->nullOnDelete();
            $table->boolean('publie')->default(false);
            $table->unsignedBigInteger('commande_id')->nullable()->index();
            $table->unsignedBigInteger('livreur_id')->nullable();
            $table->timestamp('date_entree')->nullable();
            $table->timestamp('date_vente')->nullable();
            $table->date('fin_garantie')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_mouvements', function (Blueprint $table) {
            $table->id();
            $table->string('type', 30)->index();
            $table->foreignId('stock_produit_id')->nullable()->constrained('stock_produits');
            $table->foreignId('stock_unite_id')->nullable()->constrained('stock_unites');
            $table->integer('quantite')->default(1);
            $table->foreignId('lieu_depart_id')->nullable()->constrained('stock_lieux');
            $table->foreignId('lieu_arrivee_id')->nullable()->constrained('stock_lieux');
            $table->decimal('valeur', 14, 2)->nullable();
            $table->unsignedBigInteger('commande_id')->nullable()->index();
            $table->string('reference', 30)->nullable()->index(); // ENT-…, TRF-…, DEC-…
            $table->text('motif')->nullable();
            $table->foreignId('fait_par')->nullable()->constrained('users');
            $table->foreignId('valide_par')->nullable()->constrained('users');
            $table->timestamp('created_at')->useCurrent()->index();
        });

        Schema::create('stock_transferts', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 20)->unique();
            $table->foreignId('lieu_depart_id')->constrained('stock_lieux');
            $table->foreignId('lieu_arrivee_id')->constrained('stock_lieux');
            $table->string('motif', 40);
            $table->string('transporte_par', 120);
            $table->decimal('cout_transport', 12, 2)->nullable();
            $table->string('statut', 20)->default('en_transit'); // en_transit | recu | recu_avec_ecart
            $table->foreignId('cree_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('recu_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('recu_le')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfert_unites', function (Blueprint $table) {
            $table->id();
            $table->foreignId('transfert_id')->constrained('stock_transferts')->cascadeOnDelete();
            $table->foreignId('stock_unite_id')->constrained('stock_unites');
            $table->string('etat_reception', 20)->nullable(); // recu | manquant | abime
            $table->text('motif_ecart')->nullable();
            $table->string('photo_ecart')->nullable();
        });

        Schema::create('stock_inventaires', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lieu_id')->constrained('stock_lieux');
            $table->string('statut', 20)->default('en_cours'); // en_cours | termine | envoye
            $table->json('comptage')->nullable(); // {unites: [ids], quantites: {stock_produit_id: n}}
            $table->json('resultat')->nullable();
            $table->foreignId('commence_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('termine_le')->nullable();
            $table->timestamp('envoye_le')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_declarations', function (Blueprint $table) {
            $table->id();
            $table->string('numero', 20)->unique();
            $table->string('type', 30); // casse | perte | vol | correction_plus | correction_moins | restitution
            $table->foreignId('lieu_id')->constrained('stock_lieux');
            $table->foreignId('stock_produit_id')->constrained('stock_produits');
            $table->json('unites')->nullable(); // ids des unités concernées (sorties)
            $table->unsignedInteger('quantite')->default(1);
            $table->decimal('prix_achat', 12, 2)->nullable(); // correction + : coût des unités ajoutées
            $table->string('numero_serie', 100)->nullable(); // correction + d'un produit suivi
            $table->text('motif');
            $table->string('photo')->nullable();
            $table->decimal('valeur', 14, 2)->nullable();
            $table->string('statut', 20)->default('a_valider'); // a_valider | validee | refusee
            $table->text('motif_refus')->nullable();
            $table->foreignId('inventaire_id')->nullable()->constrained('stock_inventaires')->nullOnDelete();
            $table->foreignId('transfert_id')->nullable()->constrained('stock_transferts')->nullOnDelete();
            $table->foreignId('declare_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('valide_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('validee_le')->nullable();
            $table->timestamps();
        });

        // Une ligne par commande passant par le stock (préparation → remise → livraison).
        Schema::create('stock_sorties', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('commande_id')->unique();
            $table->foreignId('lieu_id')->nullable()->constrained('stock_lieux')->nullOnDelete();
            $table->string('statut', 20)->default('a_preparer'); // a_preparer | prete | chez_livreur | livree | echouee | annulee
            $table->json('controles')->nullable();
            $table->boolean('sortie_sans_scan')->default(false);
            $table->text('motif_changement_lieu')->nullable();
            $table->unsignedBigInteger('livreur_id')->nullable();
            $table->decimal('frais_client', 12, 2)->nullable();
            $table->decimal('cout_livreur', 12, 2)->nullable();
            $table->string('motif_echec', 40)->nullable();
            $table->decimal('cout_course_echec', 12, 2)->nullable();
            $table->boolean('retour_confirme')->default(false);
            $table->foreignId('prete_par')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('remise_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reservee_le')->nullable();
            $table->timestamp('prete_le')->nullable();
            $table->timestamp('remise_le')->nullable();
            $table->timestamp('cloturee_le')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_retours_clients', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('commande_id')->index();
            $table->foreignId('stock_unite_id')->constrained('stock_unites');
            $table->string('motif', 30);
            $table->string('etat_constate', 20);
            $table->string('photo')->nullable();
            $table->string('decision', 30); // remettre_en_stock | sav | rendre_fournisseur
            $table->decimal('montant_rembourse', 12, 2)->default(0);
            $table->foreignId('lieu_id')->nullable()->constrained('stock_lieux')->nullOnDelete();
            $table->foreignId('fait_par')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('stock_sous_traitances', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('commande_id')->index();
            $table->foreignId('stock_produit_id')->constrained('stock_produits');
            $table->unsignedBigInteger('fournisseur_id')->index();
            $table->unsignedInteger('quantite')->default(1);
            $table->decimal('prix_vente', 12, 2);
            $table->decimal('prix_fournisseur', 12, 2);
            $table->string('statut', 20)->default('a_envoyer'); // a_envoyer | envoyee | acceptee | livree | echouee | annulee
            $table->timestamp('envoyee_le')->nullable();
            $table->timestamp('acceptee_le')->nullable();
            $table->timestamp('livree_le')->nullable();
            $table->string('numero_serie', 100)->nullable();
            $table->decimal('frais_livraison', 12, 2)->nullable();
            $table->string('frais_payes_par', 20)->nullable(); // client | fournisseur | ordispace
            $table->text('motif')->nullable();
            $table->timestamps();
        });

        // Fiche colis : la marge réelle de chaque article livré. Un coût inconnu reste NULL (« Non disponible »).
        Schema::create('stock_colis', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('commande_id')->index();
            $table->foreignId('stock_unite_id')->nullable()->constrained('stock_unites')->nullOnDelete();
            $table->foreignId('sous_traitance_id')->nullable()->constrained('stock_sous_traitances')->nullOnDelete();
            $table->foreignId('stock_produit_id')->constrained('stock_produits');
            $table->string('circuit', 30);
            $table->string('type_transaction', 20);
            $table->unsignedBigInteger('fournisseur_id')->nullable()->index();
            $table->unsignedBigInteger('commercial_id')->nullable();
            $table->foreignId('lieu_sortie_id')->nullable()->constrained('stock_lieux')->nullOnDelete();
            $table->unsignedBigInteger('livreur_id')->nullable();
            $table->decimal('prix_vente', 12, 2);
            $table->decimal('prix_achat', 12, 2);
            $table->decimal('commission_commercial', 12, 2)->nullable();
            $table->decimal('commission_point_relais', 12, 2)->nullable();
            $table->decimal('surcout_livraison', 12, 2)->nullable();
            $table->decimal('couts_anterieurs', 12, 2)->nullable();
            $table->decimal('marge_reelle', 12, 2);
            $table->timestamp('date_livraison')->index();
            $table->timestamps();
        });

        Schema::create('stock_dettes_fournisseurs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('fournisseur_id')->index();
            $table->string('origine', 30); // achat | vente_depot | vente_sous_traitance
            $table->foreignId('entree_id')->nullable()->constrained('stock_entrees')->nullOnDelete();
            $table->foreignId('stock_unite_id')->nullable()->constrained('stock_unites')->nullOnDelete();
            $table->unsignedBigInteger('commande_id')->nullable();
            $table->decimal('montant', 14, 2);
            $table->string('statut', 12)->default('due'); // due | payee
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach ([
            'stock_dettes_fournisseurs', 'stock_colis', 'stock_sous_traitances', 'stock_retours_clients',
            'stock_sorties', 'stock_declarations', 'stock_inventaires', 'stock_transfert_unites',
            'stock_transferts', 'stock_mouvements', 'stock_unites', 'stock_lignes_entree',
            'stock_entrees', 'stock_produits', 'stock_acces', 'stock_lieux',
        ] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
