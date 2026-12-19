<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\JournalAudit;
use App\Models\Localite;
use App\Models\Message;
use App\Models\Produit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * App Commercial : correction d'une commande envoyée (nom, numéro, lieu,
 * date de livraison) tant qu'aucun livreur ne l'a, et suppression tant que
 * son statut n'a jamais changé.
 */
class CommercialModificationSuppressionCommandeTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
    }

    private function commander(User $commercial, ?Produit $produit = null, array $extra = [], ?User $client = null): Commande
    {
        $produit ??= $this->creerProduitPhysique();
        static $rang = 0;
        $client ??= $this->creerClient(['nom' => 'Kouassi Awa', 'prenom' => null, 'telephone' => '+22507000000'.str_pad((string) ++$rang, 2, '0', STR_PAD_LEFT)]);
        $adresse = $this->creerAdresseAvecLocalite($client);

        $id = $this->actingAs($commercial)->postJson('/api/v1/commandes', array_merge([
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        ], $extra))->assertCreated()->json('data.id');

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    public function test_corriger_le_nom_corrige_le_compte_client_et_la_carte(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commander($commercial);

        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['nom' => 'Kouassi Awa Marie'])
            ->assertOk()
            ->assertJsonPath('meta.apercu.nom_client', 'Kouassi Awa Marie')
            ->assertJsonPath('meta.changements', ['nom du client']);

        $this->assertSame('Kouassi Awa Marie', $commande->fresh()->client->user->nom);
        $carte = Message::where('commande_id', $commande->id)->where('type', TYPE_MESSAGE_COMMANDE_CREEE)->first();
        $this->assertSame('Kouassi Awa Marie', $carte->donnees['nom_client']);
        $this->assertDatabaseHas('messages', ['commande_id' => $commande->id, 'type' => TYPE_MESSAGE_TEXTE, 'contenu' => 'Commande modifiée par le commercial : nom du client.']);
        $this->assertDatabaseHas('journal_audit', ['commande_id' => $commande->id, 'action' => ACTION_COMMANDE_MODIFIEE]);
    }

    public function test_un_nouveau_numero_rattache_la_commande_au_client_de_ce_numero_sans_lecraser(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commander($commercial);
        $ancienClientId = $commande->client_id;
        $autre = $this->creerClient(['nom' => 'Traoré Ibrahim', 'prenom' => null, 'telephone' => '+2250500000002']);

        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", [
            'nom' => 'Nom tapé par erreur', 'telephone' => '05 00 00 00 02',
        ])->assertOk();

        $commande->refresh();
        $this->assertSame($autre->id, $commande->client_id);
        $this->assertSame('Traoré Ibrahim', $autre->fresh()->nom);
        $this->assertSame('Kouassi Awa', User::find($ancienClientId)->nom);
        // Adresse recréée pour le nouveau client, même localité.
        $this->assertSame($autre->id, $commande->livraison->adresse->client_id);
        $this->assertSame('Cocody', $commande->livraison->adresse->localite->nom);
    }

    public function test_un_numero_inconnu_cree_le_client(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commander($commercial);

        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", [
            'nom' => 'Yao Serge', 'telephone' => '0102030405',
        ])->assertOk()->assertJsonPath('meta.apercu.nom_client', 'Yao Serge');

        $nouveau = User::find($commande->fresh()->client_id);
        $this->assertSame(ROLE_CLIENT, $nouveau->type_utilisateur);
        $this->assertSame(normaliser_telephone('0102030405'), $nouveau->telephone);
    }

    public function test_corriger_le_lieu_et_les_frais(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commander($commercial);
        $yopougon = Localite::where('nom', 'Yopougon')->first() ?? Localite::where('nom', '!=', 'Cocody')->firstOrFail();

        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", [
            'localite_id' => $yopougon->id, 'precision' => 'Près du marché', 'frais_livraison' => 3000,
        ])->assertOk()->assertJsonPath('meta.changements', ['lieu de livraison', 'frais de livraison']);

        $commande->refresh();
        $this->assertEquals(3000, $commande->frais_livraison);
        $this->assertStringContainsString($yopougon->nom, $commande->versApercu()['zone_livraison']);
        $this->assertStringContainsString('Près du marché', $commande->versApercu()['zone_livraison']);
    }

    public function test_changer_la_date_recale_la_transmission_dune_commande_programmee(): void
    {
        $commercial = $this->creerCommercial();
        $coordinateur = $this->creerCoordinateur();
        $commande = $this->commander($commercial, extra: ['date_livraison_prevue' => now()->addDays(2)->toDateTimeString()]);

        $nouvelle = now()->addDays(3)->setTime(10, 0);
        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['date_livraison_prevue' => $nouvelle->toDateTimeString()])->assertOk();
        $this->assertEquals($nouvelle->copy()->subHour()->toDateTimeString(), $commande->fresh()->date_transmission->toDateTimeString());
        $this->actingAs($coordinateur)->getJson("/api/v1/commandes/{$commande->id}")->assertNotFound();

        // Livraison immédiate : transmise tout de suite, la coordination est prévenue.
        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['date_livraison_prevue' => null])->assertOk();
        $this->assertNull($commande->fresh()->livraison->date_livraison_prevue);
        $this->actingAs($coordinateur)->getJson("/api/v1/commandes/{$commande->id}")->assertOk();
        $this->assertDatabaseHas('notifications_ordispace', ['user_id' => $coordinateur->id, 'type_notification' => 'commande_nouvelle', 'lien' => "/commande/{$commande->id}"]);
    }

    public function test_date_passee_refusee(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commander($commercial);

        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['date_livraison_prevue' => now()->subHour()->toDateTimeString()])
            ->assertUnprocessable();
    }

    public function test_modification_possible_apres_validation_mais_plus_une_fois_un_livreur_assigne(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commander($commercial);
        $this->actingAs($this->creerCoordinateur())->postJson("/api/v1/commandes/{$commande->id}/valider")->assertOk();

        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['nom' => 'Après validation'])->assertOk();

        $commande->livraison->update(['livreur_id' => $this->creerLivreur()->id]);
        $this->actingAs($commercial)->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['nom' => 'Trop tard'])->assertUnprocessable();
        $this->getJson("/api/v1/commandes/{$commande->id}")->assertJsonPath('meta.actions.modifiable', false);
    }

    public function test_commande_annulee_non_modifiable_et_commande_dun_autre_interdite(): void
    {
        $commercial = $this->creerCommercial();
        $commande = $this->commander($commercial);

        $this->actingAs($this->creerCommercialTiers())->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['nom' => 'X'])->assertForbidden();
        $this->deleteJson("/api/v1/commercial/commandes/{$commande->id}")->assertForbidden();

        $this->actingAs($commercial)->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_ANNULEE])->assertOk();
        $this->patchJson("/api/v1/commercial/commandes/{$commande->id}", ['nom' => 'X'])->assertUnprocessable();
    }

    public function test_supprimer_une_commande_en_attente_remet_le_stock(): void
    {
        $commercial = $this->creerCommercial();
        $produit = $this->creerProduitPhysique(['quantite_stock' => 5]);
        $commande = $this->commander($commercial, $produit);
        $this->assertSame(4, $produit->fresh()->quantite_stock);

        $this->actingAs($commercial)->getJson("/api/v1/commandes/{$commande->id}")
            ->assertJsonPath('meta.actions.supprimable', true)
            ->assertJsonPath('meta.actions.modifiable', true);

        $this->deleteJson("/api/v1/commercial/commandes/{$commande->id}")->assertOk()->assertJsonPath('data.id', $commande->id);

        $this->assertSame(5, $produit->fresh()->quantite_stock);
        $this->assertNull(Commande::withoutGlobalScopes()->find($commande->id));
        $this->assertDatabaseMissing('messages', ['commande_id' => $commande->id]);
        $this->assertDatabaseMissing('notifications_ordispace', ['lien' => "/commande/{$commande->id}"]);
        $this->assertTrue(JournalAudit::where('action', ACTION_COMMANDE_SUPPRIMEE)->where('donnees->commande_id', $commande->id)->exists());
    }

    public function test_suppression_refusee_des_que_le_statut_a_change(): void
    {
        $commercial = $this->creerCommercial();

        // Aller-retour vers « en attente » : le statut a quand même changé.
        $commande = $this->commander($commercial);
        $this->actingAs($commercial)->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_REPORTEE])->assertOk();
        $this->postJson("/api/v1/commandes/{$commande->id}/statut", ['statut_commande' => STATUT_COMMANDE_EN_ATTENTE])->assertOk();
        $this->deleteJson("/api/v1/commercial/commandes/{$commande->id}")->assertUnprocessable();
        $this->getJson("/api/v1/commandes/{$commande->id}")->assertJsonPath('meta.actions.supprimable', false);

        // Validée par la coordination.
        $validee = $this->commander($commercial);
        $this->actingAs($this->creerCoordinateur())->postJson("/api/v1/commandes/{$validee->id}/valider")->assertOk();
        $this->actingAs($commercial)->deleteJson("/api/v1/commercial/commandes/{$validee->id}")->assertUnprocessable();
        $this->assertNotNull(Commande::withoutGlobalScopes()->find($validee->id));
    }
}
