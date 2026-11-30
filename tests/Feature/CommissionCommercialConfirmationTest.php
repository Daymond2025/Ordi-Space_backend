<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\TransactionPortefeuilleCommercial;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * « Mes paiements » (app Commercial) : la commission est versée dès que la
 * commande est confirmée, même si le coordinateur saute l'étape « Validée »
 * (feuille de statut : directement en livraison, terminée…). Avant, seule la
 * validation créditait : le portefeuille restait vide alors que le tableau de
 * bord comptait les commandes livrées.
 */
class CommissionCommercialConfirmationTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function commande(User $commercial): Commande
    {
        $produit = $this->creerProduitPhysique();
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);

        $id = $this->actingAs($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');

        return Commande::findOrFail($id);
    }

    private function changerStatut(User $coordinateur, Commande $commande, string $statut): void
    {
        $this->actingAs($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => $statut])->assertOk();
    }

    public function test_passer_directement_a_terminee_verse_la_commission(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commande($commercial);

        $this->changerStatut($this->creerCoordinateur(), $commande, STATUT_COMMANDE_LIVREE);

        $portefeuille = $this->actingAs($commercial)->getJson('/api/v1/commercial/espace/portefeuille?periode=tout')->assertOk();
        $this->assertSame(1000, (int) $portefeuille->json('data.solde'));
        $this->assertSame('credit', $portefeuille->json('data.transactions.0.type'));
        $this->assertSame($commande->id, $portefeuille->json('data.transactions.0.commande_id'));

        // Cohérent avec le tableau de bord (commandes livrées).
        $this->actingAs($commercial)->getJson('/api/v1/commercial/espace/statistiques?periode=tout')
            ->assertOk()->assertJsonPath('data.commission_totale', 1000);
    }

    public function test_la_commission_n_est_versee_qu_une_fois_sur_tout_le_parcours(): void
    {
        $commercial = $this->creerCommercial();
        $coordinateur = $this->creerCoordinateur();
        $commande = $this->commande($commercial);

        $this->actingAs($coordinateur)->postJson("/api/v1/commandes/{$commande->id}/valider")->assertOk();
        $this->changerStatut($coordinateur, $commande, STATUT_COMMANDE_REPORTEE);
        $this->changerStatut($coordinateur, $commande, STATUT_COMMANDE_LIVREE);

        $this->assertSame(1, TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->where('type', 'credit')->count());
        $this->assertDatabaseHas('commerciaux', ['user_id' => $commercial->id, 'solde_portefeuille' => 1000]);
    }

    public function test_une_commande_jamais_confirmee_ne_verse_rien(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commande($commercial);

        $this->changerStatut($this->creerCoordinateur(), $commande, STATUT_COMMANDE_REPORTEE);

        $this->assertSame(0, TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->count());
    }

    public function test_confirmee_puis_annulee_la_commission_est_reprise(): void
    {
        $commercial = $this->creerCommercial();
        $coordinateur = $this->creerCoordinateur();
        $commande = $this->commande($commercial);

        $this->changerStatut($coordinateur, $commande, STATUT_COMMANDE_LIVREE);
        $this->changerStatut($coordinateur, $commande, STATUT_COMMANDE_ANNULEE);

        $this->assertDatabaseHas('commerciaux', ['user_id' => $commercial->id, 'solde_portefeuille' => 0]);
        $this->assertSame(1, TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->where('type', 'debit')->count());
    }

    public function test_le_rattrapage_verse_les_commissions_manquantes_une_seule_fois(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commande($commercial);
        // Commande confirmée avant le correctif : livrée sans aucun versement.
        Commande::withoutEvents(fn () => $commande->update(['statut_commande' => STATUT_COMMANDE_LIVREE]));
        $this->assertSame(0, TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->count());

        $this->artisan('commissions:rattraper-commerciaux --simulation')->assertSuccessful();
        $this->assertSame(0, TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->count());

        $this->artisan('commissions:rattraper-commerciaux')->assertSuccessful();
        $this->artisan('commissions:rattraper-commerciaux')->expectsOutput('Aucune commission manquante.')->assertSuccessful();

        $this->assertSame(1, TransactionPortefeuilleCommercial::where('commande_id', $commande->id)->where('type', 'credit')->count());
        $this->assertDatabaseHas('commerciaux', ['user_id' => $commercial->id, 'solde_portefeuille' => 1000]);
    }
}
