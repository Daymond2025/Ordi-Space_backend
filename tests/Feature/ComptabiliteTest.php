<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\Commercial;
use App\Models\DemandeRetrait;
use App\Models\Fournisseur;
use App\Models\Paiement;
use App\Models\Produit;
use App\Models\TransactionPortefeuilleFournisseur;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Gestionnaire de comptabilité : tout est calculé à partir des données de la
 * plateforme (ventes livrées, portefeuilles, paiements, retraits).
 */
class ComptabiliteTest extends TestCase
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

    private function venteLivree(Produit $produit, int $quantite, ?User $commercial = null): Commande
    {
        $commercial ??= $this->creerCommercial();
        Commercial::where('user_id', $commercial->id)->update(['categorie_commercial' => CATEGORIE_COMMERCIAL_INTERNE]);
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => $quantite]],
        ])->assertCreated()->json('data.id');
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$id}/statut", ['statut_commande' => STATUT_COMMANDE_LIVREE])->assertOk();

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    private function ligne(array $lignes, string $cle): float
    {
        return (float) collect($lignes)->firstWhere('cle', $cle)['montant'];
    }

    public function test_le_benefice_d_une_vente_deduit_la_part_fournisseur_et_les_commissions(): void
    {
        $laptop = $this->creerProduitPhysique(['prix' => 400000, 'prix_vente' => 450000]);
        $commande = $this->venteLivree($laptop, 2);
        $frais = (float) $commande->frais_livraison;
        $commission = (float) $commande->fresh()->commission_commercial;
        $this->assertGreaterThan(0, $commission);

        $s = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/synthese')->assertOk()->json('data');

        $this->assertSame(900000.0, $this->ligne($s['resultat'], 'ventes'));
        $this->assertSame(800000.0, $this->ligne($s['resultat'], 'part_fournisseurs'));
        $this->assertSame($commission, $this->ligne($s['resultat'], 'commissions_commerciaux'));
        $this->assertEquals(900000 + $frais, $s['chiffres']['chiffre_affaires_net']);
        // Le livreur garde les frais de livraison : revenu puis charge du même montant.
        $this->assertEquals($frais, $this->ligne($s['resultat'], 'cout_livraisons'));
        $this->assertEquals(900000 - 800000 - $commission, $s['chiffres']['benefice']);
        $this->assertSame(0, $s['chiffres']['parts_estimees']['commandes']);
        $this->assertCount(12, $s['evolution']);

        // Le détail par vente donne le même bénéfice, et la vente reste à encaisser.
        $v = $this->getJson('/api/v1/admin/comptabilite/ventes')->assertOk()->json('data');
        $this->assertEquals($s['chiffres']['benefice'], $v['totaux']['benefice']);
        $this->assertSame($commande->id, $v['liste']['data'][0]['commande_id']);
        $this->assertEquals(900000 + $frais, $v['liste']['data'][0]['reste_a_encaisser']);
        $this->assertEquals(800000, collect($this->getJson('/api/v1/admin/comptabilite/engagements')->json('data.a_payer'))->firstWhere('cle', 'fournisseurs')['montant']);
    }

    public function test_tresorerie_encaissements_paiements_fournisseurs_et_retraits(): void
    {
        $laptop = $this->creerProduitPhysique(['prix' => 300000]);
        $commande = $this->venteLivree($laptop, 1);
        $livreur = $this->creerLivreur();
        $paiement = Paiement::create([
            'commande_id' => $commande->id, 'livreur_id' => $livreur->id, 'montant' => $commande->montantNet(),
            'mode_paiement' => MODE_PAIEMENT_ESPECES, 'statut_paiement' => STATUT_PAIEMENT_CONFIRME, 'date_paiement' => now(),
        ]);

        $fournisseur = Fournisseur::findOrFail($laptop->fournisseur_id);
        $du = (float) $fournisseur->solde_portefeuille;
        $fournisseur->debiterPortefeuille(100000, 'Paiement partiel', $this->admin->id);

        $commercial = $this->creerCommercial();
        DemandeRetrait::create(['user_id' => $commercial->id, 'montant' => 5000, 'operateur' => 'Wave', 'telephone' => '0700000000', 'statut' => STATUT_RETRAIT_VALIDE, 'traite_le' => now()]);
        DemandeRetrait::create(['user_id' => $commercial->id, 'montant' => 3000, 'operateur' => 'Wave', 'telephone' => '0700000000', 'statut' => STATUT_RETRAIT_EN_ATTENTE]);

        $t = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/tresorerie')->assertOk()->json('data');
        $this->assertEquals($commande->montantNet(), $this->ligne($t['lignes'], 'encaissement_especes'));
        $this->assertSame(100000.0, $this->ligne($t['lignes'], 'paiement_fournisseurs'));
        $this->assertSame(5000.0, $this->ligne($t['lignes'], 'retraits_commerciaux'));
        $this->assertEquals($commande->montantNet() - 105000, $t['flux_net']);
        $this->assertEquals($commande->montantNet(), $t['en_attente']['especes_livreurs']['montant']);

        $e = $this->getJson('/api/v1/admin/comptabilite/engagements')->assertOk()->json('data');
        $this->assertEquals($du - 100000, collect($e['a_payer'])->firstWhere('cle', 'fournisseurs')['montant']);
        $this->assertSame(0.0, (float) collect($e['a_recevoir'])->firstWhere('cle', 'ventes_non_soldees')['montant']);
        $this->assertSame(3000.0, (float) $e['retraits_en_attente']);

        // Espèces déposées : plus rien chez le livreur.
        $paiement->update(['date_depot' => now()]);
        $e = $this->getJson('/api/v1/admin/comptabilite/engagements')->json('data');
        $this->assertSame(0.0, (float) collect($e['a_recevoir'])->firstWhere('cle', 'especes_livreurs')['montant']);

        // Journal : filtrable, exportable en entier.
        $j = $this->getJson('/api/v1/admin/comptabilite/journal?nature=decaissement&tout=1')->assertOk()->json('data');
        $this->assertSame(2, $j['liste']['total']);
        $this->assertSame(105000.0, (float) $j['totaux']['decaissements']);

        $c = $this->getJson('/api/v1/admin/comptabilite/commissions')->assertOk()->json('data');
        $commerciaux = collect($c['beneficiaires'])->firstWhere('cle', 'commerciaux');
        $this->assertSame(5000.0, (float) $commerciaux['retire']);
        $this->assertSame(3000.0, (float) $commerciaux['en_attente']);
        $this->assertSame(2, $c['retraits']['total']);
    }

    public function test_une_vente_livree_sans_credit_fournisseur_est_estimee_et_signalee(): void
    {
        $laptop = $this->creerProduitPhysique(['prix' => 300000, 'prix_vente' => 340000]);
        $commande = $this->venteLivree($laptop, 1);
        TransactionPortefeuilleFournisseur::where('commande_id', $commande->id)->delete();

        $v = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/ventes')->assertOk()->json('data.liste.data.0');
        $this->assertTrue($v['part_estimee']);
        $this->assertEquals(300000, $v['part_fournisseurs']);

        $s = $this->getJson('/api/v1/admin/comptabilite/synthese')->json('data.chiffres');
        $this->assertSame(1, $s['parts_estimees']['commandes']);
    }

    public function test_une_commande_livree_puis_annulee_ne_compte_plus_et_sa_commission_est_reprise(): void
    {
        $laptop = $this->creerProduitPhysique(['prix' => 300000]);
        $commande = $this->venteLivree($laptop, 1);
        $this->assertGreaterThan(0, (float) $commande->fresh()->commission_commercial);
        $this->en($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_ANNULEE])->assertOk();

        $s = $this->en($this->admin)->getJson('/api/v1/admin/comptabilite/synthese')->assertOk()->json('data');
        $this->assertSame(0.0, $this->ligne($s['resultat'], 'ventes'));
        $this->assertSame(0.0, $this->ligne($s['resultat'], 'commissions_commerciaux'));

        // La vente disparaît avec sa commission : crédit et reprise s'annulent, rien au journal.
        $j = $this->getJson('/api/v1/admin/comptabilite/journal?categorie=commissions_commerciaux')->assertOk()->json('data.liste.data');
        $this->assertCount(0, $j);
    }

    public function test_acces_reserve_a_l_espace_finance(): void
    {
        $this->en($this->creerAdminRestreint(['stock']))->getJson('/api/v1/admin/comptabilite/synthese')->assertForbidden();
        $this->en($this->creerAdminRestreint(['finance']))->getJson('/api/v1/admin/comptabilite/synthese')->assertOk();
        $this->en($this->creerCommercial())->getJson('/api/v1/admin/comptabilite/journal')->assertForbidden();
    }
}
