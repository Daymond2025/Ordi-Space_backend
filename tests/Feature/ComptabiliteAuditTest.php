<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\Fournisseur;
use App\Models\Paiement;
use App\Models\Produit;
use App\Models\Stock\StockColis;
use App\Models\Stock\StockLieu;
use App\Models\Stock\StockProduit;
use App\Models\Stock\StockSortie;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Audit de la comptabilité sur un scénario complet : chaque montant est
 * vérifié au franc près, et les différentes vues (synthèse, détail par
 * vente, journal, commissions, trésorerie) doivent donner les mêmes totaux.
 */
class ComptabiliteAuditTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = $this->creerAdmin();
    }

    private function en(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function venteLivree(Produit $produit, User $commercial): Commande
    {
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');
        $this->en($this->admin)->patchJson("/api/v1/admin/commandes/{$id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    private function ligne(array $lignes, string $cle): float
    {
        return (float) collect($lignes)->firstWhere('cle', $cle)['montant'];
    }

    public function test_scenario_complet_benefice_commissions_couts_et_soldes(): void
    {
        $commercial = $this->creerCommercial();
        Commercial::where('user_id', $commercial->id)->update(['categorie_commercial' => CATEGORIE_COMMERCIAL_INTERNE]);
        $laptop = $this->creerProduitPhysique(['prix' => 400000, 'prix_vente' => 450000]);

        // 1. Vente livrée : commission au barème (1 000), puis l'admin la monte à 1 500 et la baisse à 700.
        $commande = $this->venteLivree($laptop, $commercial);
        $frais = (float) $commande->frais_livraison;
        $this->en($this->admin)->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => 1500])->assertOk();
        $this->patchJson("/api/v1/admin/commandes/{$commande->id}/commission", ['montant' => 700])->assertOk();

        // 2. Une autre vente livrée puis supprimée : sa commission est reprise, rien ne doit rester en charge.
        $supprimee = $this->venteLivree($this->creerProduitPhysique(['prix' => 100000, 'prix_vente' => 120000]), $commercial);
        $supprimee->forceFill(['commissions_fournisseurs_versees' => false])->saveQuietly(); // commande de test, fournisseur non payé
        $this->en($this->admin)->deleteJson("/api/v1/admin/commandes/{$supprimee->id}", ['confirmation' => (string) $supprimee->id])->assertOk();

        // 3. Coûts relevés par le module stock sur la vente : course du livreur, point relais, frais d'approche.
        $lieu = StockLieu::create(['nom' => 'Relais Cocody', 'type' => 'point_relais', 'commission_type' => 'fixe', 'commission_valeur' => 3000]);
        $sp = StockProduit::create(['marque' => 'HP', 'modele' => 'EliteBook', 'etat' => 'neuf', 'produit_id' => $laptop->id]);
        StockSortie::create(['commande_id' => $commande->id, 'lieu_id' => $lieu->id, 'statut' => 'livree', 'frais_client' => $frais, 'cout_livreur' => 4000]);
        StockColis::create([
            'commande_id' => $commande->id, 'stock_produit_id' => $sp->id, 'circuit' => 'commercial_relais', 'type_transaction' => 'depot_vente',
            'lieu_sortie_id' => $lieu->id, 'prix_vente' => 450000, 'prix_achat' => 400000, 'commission_commercial' => 700,
            'commission_point_relais' => 3000, 'surcout_livraison' => 0, 'couts_anterieurs' => 2000, 'marge_reelle' => 0, 'date_livraison' => now(),
        ]);

        // 4. Trésorerie : le client paie, le fournisseur est payé, le commercial retire 200.
        Paiement::create([
            'commande_id' => $commande->id, 'montant' => $commande->montantNet(),
            'mode_paiement' => MODE_PAIEMENT_MOBILE_MONEY, 'statut_paiement' => STATUT_PAIEMENT_CONFIRME, 'date_paiement' => now(),
        ]);
        Fournisseur::findOrFail($laptop->fournisseur_id)->debiterPortefeuille(400000, 'Paiement', $this->admin->id);
        DemandeRetrait::create(['user_id' => $commercial->id, 'montant' => 200, 'operateur' => 'Wave', 'telephone' => '0700000000', 'statut' => STATUT_RETRAIT_VALIDE, 'traite_le' => now()]);
        Commercial::where('user_id', $commercial->id)->first()->debiterPortefeuille(200, LIBELLE_RETRAIT_COMMERCIAL, null, null, null);

        $beneficeAttendu = 450000 + $frais - 400000 - 4000 - 2000 - 700 - 3000;

        // Synthèse (compte de résultat).
        $s = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/synthese')->assertOk()->json('data');
        $this->assertEquals(700, $this->ligne($s['resultat'], 'commissions_commerciaux'), 'Commission nette : 1 000 + 500 − 800, et la vente supprimée s\'annule.');
        $this->assertEquals(4000, $this->ligne($s['resultat'], 'cout_livraisons'));
        $this->assertEquals(2000, $this->ligne($s['resultat'], 'frais_stock'));
        $this->assertEquals(3000, $this->ligne($s['resultat'], 'commissions_points_relais'));
        $this->assertEquals(450000, $this->ligne($s['resultat'], 'ventes'));
        $this->assertEquals($beneficeAttendu, $s['chiffres']['benefice']);
        $this->assertEquals(450000 + $frais - 400000 - 4000 - 2000, $s['chiffres']['marge_ventes']);

        // Détail par vente : même bénéfice, commission imputée à sa commande.
        $v = $this->getJson('/api/v1/admin/comptabilite/ventes')->assertOk()->json('data');
        $this->assertSame(1, $v['totaux']['commandes']);
        $this->assertEquals(700, $v['liste']['data'][0]['commission_commercial']);
        $this->assertEquals($beneficeAttendu, $v['liste']['data'][0]['benefice']);
        $this->assertEquals($s['chiffres']['benefice'], $v['totaux']['benefice']);

        // Journal : la commission (ajustements compris) est imputée à sa vente ; la commande supprimée
        // garde son crédit et sa reprise, qui s'annulent ; le retrait n'est pas une commission.
        $j = $this->getJson('/api/v1/admin/comptabilite/journal?categorie=commissions_commerciaux&tout=1')->assertOk()->json('data.liste.data');
        $this->assertEqualsCanonicalizing([700, 1000, -1000], array_map('floatval', array_column($j, 'montant')));
        $this->assertSame($commande->id, collect($j)->firstWhere('montant', 700)['commande_id']);

        // Commissions : gagné net 700, repris = baisse 800 + reprise 1 000, retiré 200.
        $c = collect($this->getJson('/api/v1/admin/comptabilite/commissions')->json('data.beneficiaires'))->firstWhere('cle', 'commerciaux');
        $this->assertEquals(700, $c['gagne']);
        $this->assertEquals(1800, $c['repris']);
        $this->assertEquals(200, $c['retire']);
        $this->assertEquals(500, $c['solde'], 'Solde du portefeuille : 700 − 200.');

        // Soldes courants : trésorerie après chaque mouvement, résultat cumulé = bénéfice.
        $tout = $this->getJson('/api/v1/admin/comptabilite/journal?tout=1')->assertOk()->json('data');
        $fluxNet = $commande->montantNet() - 400000 - 200;
        $this->assertEquals(0, $tout['soldes']['tresorerie_ouverture']);
        $this->assertEquals($fluxNet, $tout['soldes']['tresorerie_cloture']);
        $lignes = collect($tout['liste']['data']);
        $this->assertEquals($fluxNet, $lignes->firstWhere('solde_tresorerie', '!==', null)['solde_tresorerie'], 'La dernière opération porte le solde de clôture.');
        $this->assertEquals($beneficeAttendu, $lignes->firstWhere('resultat_cumule', '!==', null)['resultat_cumule']);

        $t = $this->getJson('/api/v1/admin/comptabilite/tresorerie')->assertOk()->json('data');
        $this->assertEquals($fluxNet, $t['solde_cloture']);
        $this->assertEquals($fluxNet, collect($t['points'])->last()['solde']);
    }

    public function test_la_commission_boutique_compte_a_la_livraison_et_le_livreur_garde_les_frais(): void
    {
        $commercial = $this->creerCommercial();
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $this->creerProduitPhysique(['prix' => 200000, 'prix_vente' => 230000])->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');
        \App\Models\VenteBoutique::create(['livreur_id' => $this->creerLivreur()->id, 'commande_id' => $id, 'source' => 'boutique', 'commission' => 5000]);

        // Validée seulement : ni vente, ni commission Boutique.
        $this->en($this->admin)->patchJson("/api/v1/admin/commandes/{$id}/statut", ['statut_commande' => STATUT_COMMANDE_VALIDEE])->assertOk();
        $s = $this->getJson('/api/v1/admin/comptabilite/synthese')->assertOk()->json('data');
        $this->assertEquals(0, $this->ligne($s['resultat'], 'commissions_livreurs'));

        // Livrée : la commission compte le même jour que la vente, et les frais de livraison vont au livreur.
        $this->patchJson("/api/v1/admin/commandes/{$id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();
        $commande = Commande::withoutGlobalScopes()->findOrFail($id);
        $frais = (float) $commande->frais_livraison;
        $s = $this->getJson('/api/v1/admin/comptabilite/synthese')->json('data');
        $this->assertEquals(5000, $this->ligne($s['resultat'], 'commissions_livreurs'));
        $this->assertEquals($frais, $this->ligne($s['resultat'], 'cout_livraisons'));
        $commission = (float) $commande->commission_commercial;
        $this->assertEquals(230000 - 200000 - $commission - 5000, $s['chiffres']['benefice']);
        $this->assertEquals($s['chiffres']['benefice'], $this->getJson('/api/v1/admin/comptabilite/ventes')->json('data.totaux.benefice'));
    }

    public function test_vente_en_depot_vente_d_un_produit_ordispace_coute_et_se_regle(): void
    {
        // Produit publié depuis le stock (aucun fournisseur au catalogue), unité confiée en dépôt-vente.
        $fournisseur = $this->creerFournisseur();
        $produit = $this->creerProduitPhysique(['fournisseur_id' => null, 'prix' => 300000, 'prix_vente' => 350000]);
        $commande = $this->venteLivree($produit, $this->creerCommercial());
        $sp = StockProduit::create(['marque' => 'Dell', 'modele' => 'Latitude', 'etat' => 'neuf', 'produit_id' => $produit->id]);
        StockColis::create([
            'commande_id' => $commande->id, 'stock_produit_id' => $sp->id, 'circuit' => 'commercial_entrepot', 'type_transaction' => 'depot_vente',
            'fournisseur_id' => $fournisseur->id, 'prix_vente' => 350000, 'prix_achat' => 300000, 'marge_reelle' => 0, 'date_livraison' => now(),
        ]);
        $dette = \App\Models\Stock\StockDetteFournisseur::create(['fournisseur_id' => $fournisseur->id, 'origine' => 'vente_depot', 'commande_id' => $commande->id, 'montant' => 300000]);

        // La part du fournisseur est déduite du bénéfice et figure dans les dettes.
        $s = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/synthese')->assertOk()->json('data');
        $this->assertEquals(300000, $this->ligne($s['resultat'], 'cout_achat'));
        $commission = (float) $commande->fresh()->commission_commercial;
        $this->assertEquals(350000 - 300000 - $commission, $s['chiffres']['benefice']);
        $this->assertEquals(300000, collect($s['engagements']['a_payer'])->firstWhere('cle', 'achats_stock')['montant']);
        $this->getJson('/api/v1/admin/comptabilite/dettes-stock')->assertOk()
            ->assertJsonPath('data.total', 300000)
            ->assertJsonPath('data.fournisseurs.0.dettes.0.id', $dette->id);

        // Règlement : la dette disparaît et le paiement sort de la trésorerie.
        $this->postJson('/api/v1/admin/comptabilite/dettes-stock/regler', ['dette_ids' => [$dette->id], 'mode_paiement' => 'Wave', 'reference_paiement' => 'WV-123'])
            ->assertOk()->assertJsonPath('data.montant', 300000);
        $this->assertEquals(0, collect($this->getJson('/api/v1/admin/comptabilite/engagements')->json('data.a_payer'))->firstWhere('cle', 'achats_stock')['montant']);
        $t = $this->getJson('/api/v1/admin/comptabilite/tresorerie')->json('data');
        $this->assertEquals(300000, $this->ligne($t['lignes'], 'paiement_fournisseurs_stock'));
        $this->getJson('/api/v1/admin/comptabilite/dettes-stock?statut=payee')->assertJsonPath('data.fournisseurs.0.dettes.0.reference_paiement', 'WV-123');

        // Déjà réglée : refusée.
        $this->postJson('/api/v1/admin/comptabilite/dettes-stock/regler', ['dette_ids' => [$dette->id], 'mode_paiement' => 'Wave'])->assertStatus(422);
    }

    public function test_une_vente_deja_au_portefeuille_du_fournisseur_ne_se_regle_pas_depuis_le_stock(): void
    {
        // Produit relié à son fournisseur au catalogue : sa part est créditée sur son portefeuille.
        $produit = $this->creerProduitPhysique(['prix' => 200000, 'prix_vente' => 240000]);
        $commande = $this->venteLivree($produit, $this->creerCommercial());
        $dette = \App\Models\Stock\StockDetteFournisseur::create(['fournisseur_id' => $produit->fournisseur_id, 'origine' => 'vente_depot', 'commande_id' => $commande->id, 'montant' => 200000]);

        $s = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/synthese')->json('data');
        $this->assertEquals(200000, $this->ligne($s['resultat'], 'part_fournisseurs'));
        $this->assertEquals(0, $this->ligne($s['resultat'], 'cout_achat'), 'Pas de double comptage avec le portefeuille.');
        $this->assertEquals(0, collect($s['engagements']['a_payer'])->firstWhere('cle', 'achats_stock')['montant']);
        $this->getJson('/api/v1/admin/comptabilite/dettes-stock')->assertJsonPath('data.total', 0);
        $this->postJson('/api/v1/admin/comptabilite/dettes-stock/regler', ['dette_ids' => [$dette->id], 'mode_paiement' => 'Wave'])->assertStatus(422);
    }

    public function test_le_solde_d_ouverture_reprend_l_argent_des_periodes_precedentes(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->venteLivree($this->creerProduitPhysique(['prix' => 100000]), $commercial);
        Paiement::create([
            'commande_id' => $commande->id, 'montant' => 50000,
            'mode_paiement' => MODE_PAIEMENT_MOBILE_MONEY, 'statut_paiement' => STATUT_PAIEMENT_CONFIRME, 'date_paiement' => now()->subMonths(2),
        ]);

        $t = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/tresorerie')->assertOk()->json('data');
        $this->assertEquals(50000, $t['solde_ouverture']);
        $this->assertEquals(50000, $t['solde_cloture']);
    }
}
