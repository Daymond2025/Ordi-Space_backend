<?php

namespace Tests\Feature;

use App\Models\Categorie;
use App\Models\Commande;
use App\Models\FraisLivraisonProduit;
use App\Models\Localite;
use App\Models\Produit;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockDetteFournisseur;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockMouvement;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockSortie;
use App\Models\Stock\StockUnite;
use App\Models\User;
use App\Services\Stock\StockConst;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use LogicException;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Module Stock — les cinq tests de recette du cahier des charges (§10),
 * plus les droits par rôle et le circuit transfert / déclaration.
 */
class ModuleStockTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private User $dg;

    private User $gestionnaire;

    private User $fournisseur;

    private StockLieu $entrepot;

    private StockLieu $relais;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        Storage::fake('local');
        Storage::fake('public');

        $this->dg = $this->creerAdmin();
        $this->gestionnaire = $this->creerAdminRestreint(['stock']);
        $this->fournisseur = $this->creerFournisseur();

        $cocody = Localite::where('nom', 'Cocody')->firstOrFail();
        $this->entrepot = StockLieu::create([
            'nom' => 'Entrepôt principal', 'type' => 'entrepot', 'commune' => 'Plateau', 'adresse' => 'Plateau',
            'latitude' => 5.32, 'longitude' => -4.02, 'responsable_id' => $this->dg->id, 'telephone' => '0000', 'statut' => 'actif',
        ]);
        $this->relais = StockLieu::create([
            'nom' => 'Point relais Cocody', 'type' => 'point_relais', 'localite_id' => $cocody->id, 'commune' => 'Cocody',
            'adresse' => 'Angré', 'latitude' => 5.39, 'longitude' => -3.98, 'responsable_id' => $this->dg->id,
            'telephone' => '0000', 'commission_type' => 'fixe', 'commission_valeur' => 1500, 'statut' => 'actif',
        ]);
    }

    private function en(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function photo(): UploadedFile
    {
        // PNG 1×1 valide (l'extension GD n'est pas requise).
        return UploadedFile::fake()->createWithContent('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+ip1sAAAAASUVORK5CYII='));
    }

    private function produitOrdinateur(): StockProduit
    {
        $id = $this->en($this->gestionnaire)->post('/api/v1/admin/stock/produits', [
            'categorie_id' => Categorie::firstOrCreate(['nom_categorie' => 'Ordinateurs portables'])->id,
            'marque' => 'HP', 'modele' => 'EliteBook 840 G6', 'processeur' => 'Intel Core i5 8e gén.',
            'memoire_ram' => '8 Go', 'stockage' => '256 Go SSD', 'etat' => 'reconditionne',
            'suivi_serie' => 0, 'garantie_mois' => 6, 'seuil_alerte' => 2, 'photo' => $this->photo(),
        ], ['Accept' => 'application/json'])->assertCreated()->json('data.id');

        $produit = StockProduit::findOrFail($id);
        $this->assertTrue($produit->suivi_serie, 'Le suivi par n° de série est imposé pour un ordinateur.');

        return $produit;
    }

    /** Entrée envoyée puis validée par le DG ; renvoie les unités créées. */
    private function entreeValidee(StockProduit $produit, string $type, array $numeros, StockLieu $lieu, float $prixAchat = 130000, float $prixVente = 150000)
    {
        $lignes = array_map(fn ($n) => [
            'stock_produit_id' => $produit->id, 'numero_serie_fabricant' => $n, 'quantite' => 1,
            'prix_achat' => $prixAchat, 'prix_vente' => $prixVente,
        ], $numeros);
        $id = $this->en($this->gestionnaire)->post('/api/v1/admin/stock/entrees', [
            'fournisseur_id' => $this->fournisseur->id, 'type_transaction' => $type, 'lieu_id' => $lieu->id,
            'date_reception' => now()->toDateString(), 'bon_livraison' => $this->photo(),
            'lignes' => json_encode($lignes), 'envoyer' => 1,
        ], ['Accept' => 'application/json'])->assertCreated()->assertJsonPath('data.statut', 'a_valider')->json('data.id');

        // La gestionnaire ne valide pas ; le DG oui.
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/entrees/{$id}/valider")->assertForbidden();
        $this->en($this->dg)->postJson("/api/v1/admin/stock/entrees/{$id}/valider")->assertOk();

        return StockUnite::where('entree_id', $id)->get();
    }

    /** Publie le produit, puis une commande d'un commercial est passée et validée. */
    private function commandeValidee(StockProduit $produit, ?User $commercial = null): Commande
    {
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/produits/{$produit->id}/distribuer", [
            'publier' => true, 'catalogues' => ['commerciaux', 'client'],
        ])->assertOk();
        $produit->refresh();
        $catalogue = Produit::findOrFail($produit->produit_id);
        FraisLivraisonProduit::firstOrCreate(['produit_id' => $catalogue->id, 'localite_id' => Localite::where('nom', 'Cocody')->value('id')], ['montant' => 1000]);

        $commercial ??= $this->creerCommercial();
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $catalogue->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');

        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$id}/statut", ['statut_commande' => STATUT_COMMANDE_VALIDEE])->assertOk();

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    private function preparerEtRemettre(StockSortie $sortie, string $code, float $coutLivreur): void
    {
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/sorties/{$sortie->id}/preparer", [
            'codes' => ['MAUVAIS-NUMERO'], 'controles' => ['teste' => true, 'chargeur' => true, 'logiciels' => true, 'emballage' => true],
        ])->assertStatus(422);
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/sorties/{$sortie->id}/preparer", [
            'codes' => [$code], 'controles' => ['teste' => true, 'chargeur' => true, 'logiciels' => true, 'emballage' => true],
        ])->assertOk();
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/sorties/{$sortie->id}/remettre", [
            'livreur_id' => $this->creerLivreur()->id, 'cout_livreur' => $coutLivreur,
        ])->assertOk();
    }

    // ------------------------------------------------------------- recette §10

    public function test_recette_1_une_entree_incomplete_est_refusee(): void
    {
        $produit = $this->produitOrdinateur();
        $base = [
            'fournisseur_id' => $this->fournisseur->id, 'type_transaction' => 'achat_vente', 'lieu_id' => $this->entrepot->id,
            'date_reception' => now()->toDateString(), 'bon_livraison' => $this->photo(), 'envoyer' => 1,
        ];
        $ligne = ['stock_produit_id' => $produit->id, 'numero_serie_fabricant' => '5CG1234XYZ', 'quantite' => 1, 'prix_achat' => 130000, 'prix_vente' => 150000];
        $post = fn (array $data) => $this->en($this->gestionnaire)->post('/api/v1/admin/stock/entrees', $data, ['Accept' => 'application/json']);

        // Sans prix d'achat
        $post(array_merge($base, ['lignes' => json_encode([array_diff_key($ligne, ['prix_achat' => 1])])]))->assertStatus(422);
        // Sans fournisseur
        $post(array_merge(array_diff_key($base, ['fournisseur_id' => 1]), ['bon_livraison' => $this->photo(), 'lignes' => json_encode([$ligne])]))->assertStatus(422)
            ->assertJsonValidationErrors(['fournisseur_id'], 'error.fields');
        // Ordinateur sans aucun identifiant
        $post(array_merge($base, ['bon_livraison' => $this->photo(), 'lignes' => json_encode([array_diff_key($ligne, ['numero_serie_fabricant' => 1])])]))->assertStatus(422);
        // Sans bon de livraison
        $post(array_merge(array_diff_key($base, ['bon_livraison' => 1]), ['lignes' => json_encode([$ligne])]))->assertStatus(422);

        // Numéro déjà connu : refusé à la seconde entrée.
        $this->entreeValidee($produit, 'achat_vente', ['5CG1234XYZ'], $this->entrepot);
        $post(array_merge($base, ['bon_livraison' => $this->photo(), 'lignes' => json_encode([$ligne])]))->assertStatus(422);

        $this->assertSame(1, StockUnite::count());
    }

    public function test_recette_2_le_depot_vente_compte_a_part_et_sa_dette_nait_a_la_vente(): void
    {
        $produit = $this->produitOrdinateur();
        $this->entreeValidee($produit, 'depot_vente', ['DEPOT-001'], $this->relais);

        $cartes = $this->en($this->dg)->getJson('/api/v1/admin/stock/tableau-de-bord')->assertOk()->json('data.cartes');
        $this->assertEquals(130000, $cartes['stock_depot']['valeur']);
        $this->assertSame(1, $cartes['stock_depot']['unites']);
        $this->assertEquals(0, $cartes['stock_propre']['valeur']);
        $this->assertSame(0, StockDetteFournisseur::count(), 'Aucune dette avant la vente en dépôt-vente.');

        $commande = $this->commandeValidee($produit);
        $sortie = StockSortie::where('commande_id', $commande->id)->firstOrFail();
        $this->preparerEtRemettre($sortie, 'DEPOT-001', 1000);
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();

        $dette = StockDetteFournisseur::sole();
        $this->assertSame('vente_depot', $dette->origine);
        $this->assertEquals(130000, $dette->montant);
    }

    public function test_recette_3_commande_commercial_sortie_d_un_point_relais_avec_surcout(): void
    {
        $produit = $this->produitOrdinateur();
        $this->entreeValidee($produit, 'achat_vente', ['ENT-PC-1'], $this->entrepot);
        $this->entreeValidee($produit, 'achat_vente', ['RELAIS-PC-1'], $this->relais);
        $this->assertSame(2, StockDetteFournisseur::where('origine', 'achat')->count(), 'Achat-vente : dette créée à la validation.');

        $commande = $this->commandeValidee($produit);

        // Réservée au point relais de la commune du client (Cocody).
        $sortie = StockSortie::where('commande_id', $commande->id)->firstOrFail();
        $this->assertSame($this->relais->id, $sortie->lieu_id);
        $this->assertSame(StockConst::U_RESERVE, StockUnite::where('numero_serie_fabricant', 'RELAIS-PC-1')->value('statut'));

        // Frais payés par le client : 1 000 ; coût réel du livreur : 2 000 → surcoût 1 000.
        $this->preparerEtRemettre($sortie, 'relais-pc-1', 2000);
        $this->assertSame(StockConst::U_CHEZ_LIVREUR, StockUnite::where('numero_serie_fabricant', 'RELAIS-PC-1')->value('statut'));
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/sorties/{$sortie->id}/livree")->assertOk();

        $colis = StockColis::sole();
        $prixVente = (float) $commande->lignes()->value('prix_unitaire');
        $this->assertSame('commercial_relais', $colis->circuit);
        $this->assertEquals(1000, $colis->commission_commercial);  // commercial interne
        $this->assertEquals(1500, $colis->commission_point_relais); // barème du point relais
        $this->assertEquals(1000, $colis->surcout_livraison);
        $this->assertEquals($prixVente - 130000 - 1000 - 1500 - 1000, $colis->marge_reelle);
        $this->assertSame(StockConst::U_VENDU, StockUnite::where('numero_serie_fabricant', 'RELAIS-PC-1')->value('statut'));
        $this->assertSame(STATUT_COMMANDE_LIVREE, $commande->fresh()->statut_commande);

        $fiche = $this->en($this->dg)->getJson("/api/v1/admin/stock/colis/{$colis->id}")->assertOk()->json('data');
        $this->assertEquals($prixVente - 130000, $fiche['marge_entree']);
        $this->en($this->gestionnaire)->getJson("/api/v1/admin/stock/colis/{$colis->id}")->assertForbidden();
    }

    public function test_recette_4_le_cout_d_une_livraison_echouee_est_deduit_a_la_vente_suivante(): void
    {
        $produit = $this->produitOrdinateur();
        $this->entreeValidee($produit, 'achat_vente', ['ECHEC-1'], $this->relais);
        $commande = $this->commandeValidee($produit);
        $sortie = StockSortie::where('commande_id', $commande->id)->firstOrFail();
        $this->preparerEtRemettre($sortie, 'ECHEC-1', 1000);

        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/sorties/{$sortie->id}/echec", ['motif' => 'client_absent', 'cout_course' => 2000])->assertOk();
        $unite = StockUnite::where('numero_serie_fabricant', 'ECHEC-1')->first();
        $this->assertSame(StockConst::U_RETOUR_ATTENDU, $unite->statut);
        $this->assertEquals(2000, $unite->couts_anterieurs);

        // Retour confirmé par scan : l'unité est de nouveau réservée pour la commande.
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/sorties/{$sortie->id}/retour", ['codes' => ['AUTRE']])->assertStatus(422);
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/sorties/{$sortie->id}/retour", ['codes' => ['ECHEC-1']])->assertOk();
        $this->assertSame(StockConst::U_RESERVE, $unite->fresh()->statut);

        $this->preparerEtRemettre($sortie->fresh(), 'ECHEC-1', 1000);
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();

        $colis = StockColis::sole();
        $this->assertEquals(2000, $colis->couts_anterieurs);
        $this->assertEquals(0, $colis->surcout_livraison);
        $prixVente = (float) $commande->lignes()->value('prix_unitaire');
        $this->assertEquals($prixVente - 130000 - 1000 - 1500 - 2000, $colis->marge_reelle);
    }

    public function test_recette_5_aucune_quantite_sans_mouvement_et_chaque_mouvement_a_son_auteur(): void
    {
        $produit = $this->produitOrdinateur();
        $this->entreeValidee($produit, 'achat_vente', ['MVT-1'], $this->entrepot);

        $mouvement = StockMouvement::firstOrFail();
        $this->assertSame($this->gestionnaire->id, $mouvement->fait_par);
        $this->assertSame($this->dg->id, $mouvement->valide_par);

        $this->expectException(LogicException::class);
        $mouvement->update(['quantite' => 5]);
    }

    public function test_le_journal_montre_l_auteur_et_aucun_mouvement_ne_se_supprime(): void
    {
        $produit = $this->produitOrdinateur();
        $this->entreeValidee($produit, 'achat_vente', ['MVT-2'], $this->entrepot);

        $ligne = $this->en($this->dg)->getJson('/api/v1/admin/stock/journal?q=MVT-2')->assertOk()->json('data.mouvements.data.0');
        $this->assertSame('entree', $ligne['type']);
        $this->assertNotEmpty($ligne['fait_par']);
        $this->assertNotEmpty($ligne['valide_par']);
        $this->en($this->gestionnaire)->getJson('/api/v1/admin/stock/journal')->assertForbidden();

        $this->expectException(LogicException::class);
        StockMouvement::firstOrFail()->delete();
    }

    // ---------------------------------------------------------------- circuits

    public function test_transfert_scanne_puis_ecart_declare_et_valide_par_le_dg(): void
    {
        $produit = $this->produitOrdinateur();
        $unites = $this->entreeValidee($produit, 'achat_vente', ['TRF-A', 'TRF-B'], $this->entrepot);

        // Unité non scannée : départ refusé.
        $this->en($this->gestionnaire)->postJson('/api/v1/admin/stock/transferts', [
            'lieu_depart_id' => $this->entrepot->id, 'lieu_arrivee_id' => $this->relais->id, 'motif' => 'reapprovisionnement',
            'transporte_par' => 'Koffi', 'unites' => $unites->pluck('id')->all(), 'codes' => ['TRF-A'],
        ])->assertStatus(422);

        $id = $this->en($this->gestionnaire)->postJson('/api/v1/admin/stock/transferts', [
            'lieu_depart_id' => $this->entrepot->id, 'lieu_arrivee_id' => $this->relais->id, 'motif' => 'reapprovisionnement',
            'transporte_par' => 'Koffi', 'cout_transport' => 1000, 'unites' => $unites->pluck('id')->all(), 'codes' => ['TRF-A', 'TRF-B'],
        ])->assertCreated()->json('data.id');
        $this->assertSame(2, StockUnite::where('statut', StockConst::U_EN_TRANSIT)->count());

        // Réception : seule TRF-A arrive ; TRF-B est déclarée manquante (motif + photo).
        $b = $unites->firstWhere('numero_serie_fabricant', 'TRF-B');
        $this->en($this->gestionnaire)->post("/api/v1/admin/stock/transferts/{$id}/recevoir", [
            'codes' => ['TRF-A'], 'ecarts' => [$b->id => ['etat' => 'manquant', 'motif' => 'Carton ouvert à l’arrivée']],
            'photos_ecart' => [$b->id => $this->photo()],
        ], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.statut', 'recu_avec_ecart');

        $this->assertSame(StockConst::U_EN_STOCK, StockUnite::where('numero_serie_fabricant', 'TRF-A')->value('statut'));
        $this->assertSame($this->relais->id, StockUnite::where('numero_serie_fabricant', 'TRF-A')->value('lieu_id'));
        $this->assertEquals(500, StockUnite::where('numero_serie_fabricant', 'TRF-A')->value('couts_anterieurs'));

        $declaration = \App\Models\Stock\StockDeclaration::sole();
        $this->assertSame('perte', $declaration->type);
        $this->en($this->gestionnaire)->postJson("/api/v1/admin/stock/declarations/{$declaration->id}/valider")->assertForbidden();
        $this->en($this->dg)->postJson("/api/v1/admin/stock/declarations/{$declaration->id}/valider")->assertOk();
        $this->assertSame(StockConst::U_PERDU, $b->fresh()->statut);
    }

    public function test_un_responsable_de_point_relais_ne_voit_ni_prix_d_achat_ni_autre_lieu(): void
    {
        $produit = $this->produitOrdinateur();
        $this->entreeValidee($produit, 'achat_vente', ['ROLE-1'], $this->entrepot);
        $responsable = $this->creerAdminRestreint(['stock']);
        $this->en($this->dg)->putJson("/api/v1/admin/stock/parametres/acces/{$responsable->id}", ['role' => 'responsable_relais', 'lieu_id' => $this->relais->id])->assertOk();

        $moi = $this->en($responsable)->getJson('/api/v1/admin/stock/moi')->assertOk()->json('data');
        $this->assertSame('responsable_relais', $moi['role']);
        $this->assertFalse($moi['voit_prix_achat']);
        $this->assertNotContains('entrees', $moi['pages']);

        $this->en($responsable)->getJson('/api/v1/admin/stock/entrees')->assertForbidden();
        $this->en($responsable)->getJson("/api/v1/admin/stock/unites/disponibles?lieu_id={$this->entrepot->id}")->assertForbidden();
        $this->en($responsable)->getJson('/api/v1/admin/stock/produits')->assertOk()->assertJsonCount(0, 'data');

        // Un admin sans l'espace « stock » n'entre pas.
        $this->en($this->creerAdminRestreint(['clients']))->getJson('/api/v1/admin/stock/moi')->assertForbidden();
    }

    /** Tableau de bord enrichi : tendance, flux, préparation, alertes, meilleurs produits, valeur et dormants. */
    public function test_le_tableau_de_bord_donne_la_vue_complete_du_gestionnaire(): void
    {
        $vendu = $this->produitOrdinateur();
        $vendu->update(['seuil_alerte' => 5]);
        $this->entreeValidee($vendu, 'achat_vente', ['TDB-1', 'TDB-2'], $this->entrepot);

        $commande = $this->commandeValidee($vendu);
        $sortie = StockSortie::where('commande_id', $commande->id)->firstOrFail();
        $this->preparerEtRemettre($sortie, 'TDB-1', 1000);
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();

        $d = $this->en($this->dg)->getJson('/api/v1/admin/stock/tableau-de-bord')->assertOk()->json('data');

        $this->assertSame(1, collect($d['tendance']['points'])->sum('colis'));
        $this->assertEquals(150000, $d['tendance']['panier_moyen']);
        $this->assertSame(2, $d['flux']['entrees']);
        $this->assertSame(1, $d['flux']['livraisons']);
        $this->assertSame(0, $d['preparation']['a_preparer']);
        // Il reste 1 unité pour un seuil de 5 : stock faible, pas rupture.
        $this->assertSame(1, $d['alertes']['stock_faible_total']);
        $this->assertSame(1, $d['alertes']['stock_faible'][0]['disponible']);
        $this->assertSame($vendu->id, $d['top_produits'][0]['id']);
        $this->assertSame(1, $d['top_produits'][0]['unites']);
        $this->assertSame(1, $d['valeur']['unites_en_garde']);
        $this->assertEquals(150000, $d['valeur']['vente']);
        $this->assertEquals(20000, $d['valeur']['marge_attendue']);
        $this->assertSame(0, $d['dormants']['unites']);
        $this->assertNotNull($d['dettes_fournisseurs']);

        // Sans accès aux prix d'achat : ni valeur des dormants, ni marge attendue, ni dettes.
        $responsable = $this->creerAdminRestreint(['stock']);
        $this->en($this->dg)->putJson("/api/v1/admin/stock/parametres/acces/{$responsable->id}", ['role' => 'gestionnaire'])->assertOk();
        $moi = $this->en($responsable)->getJson('/api/v1/admin/stock/moi')->json('data');
        $vue = $this->en($responsable)->getJson('/api/v1/admin/stock/tableau-de-bord')->assertOk()->json('data');
        if (! $moi['voit_marges']) {
            $this->assertNull($vue['valeur']['marge_attendue']);
            $this->assertNull($vue['dettes_fournisseurs']);
        }
        if (! $moi['voit_prix_achat']) {
            $this->assertNull($vue['dormants']['valeur']);
        }
    }
}
