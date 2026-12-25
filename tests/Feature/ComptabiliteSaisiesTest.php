<?php

namespace Tests\Feature;

use App\Models\Commande;
use App\Models\Commercial;
use App\Models\Comptabilite\ComptaCompte;
use App\Models\Comptabilite\ComptaTrace;
use App\Models\Parametre;
use App\Models\Produit;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Concerns\InteragitAvecApi;
use Tests\TestCase;

/**
 * Comptabilité, saisies à la main (fiche de la direction) : dépenses, charges
 * fixes et avances, montant sécurisé, vérification de l'argent, À payer,
 * investissements, objectifs et frais confirmés au passage « Livré et payé ».
 */
class ComptabiliteSaisiesTest extends TestCase
{
    use InteragitAvecApi, RefreshDatabase;

    private User $admin;

    private const API = '/api/v1/admin/comptabilite';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->admin = $this->creerAdmin();
        Parametre::ecrire('compta_date_depart', now()->subMonth()->toDateString());
    }

    private function en(User $user): static
    {
        $this->app['auth']->forgetGuards();

        return $this->actingAs($user);
    }

    private function venteLivree(Produit $produit, array $frais = []): Commande
    {
        $commercial = $this->creerCommercial();
        Commercial::where('user_id', $commercial->id)->update(['categorie_commercial' => CATEGORIE_COMMERCIAL_INTERNE]);
        $client = $this->creerClient();
        $adresse = $this->creerAdresseAvecLocalite($client);
        $id = $this->en($commercial)->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $adresse->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');
        $this->en($this->admin)->patchJson("/api/v1/admin/commandes/{$id}/statut", array_filter(['statut_commande' => STATUT_COMMANDE_LIVREE, 'frais' => $frais ?: null]))->assertOk();

        return Commande::withoutGlobalScopes()->findOrFail($id);
    }

    private function compte(string $type = 'wave'): int
    {
        return ComptaCompte::where('type', $type)->value('id');
    }

    public function test_les_frais_confirmes_a_la_livraison_entrent_dans_le_benefice_final(): void
    {
        $produit = $this->creerProduitPhysique(['prix' => 150000, 'prix_vente' => 200000]);
        $commande = $this->venteLivree($produit, [
            'bonus' => [['nom' => 'Sac', 'cout' => 2000]],
            'frais_mobile_money' => 500, 'carton' => 300, 'montant_plus' => 1000,
        ]);
        $this->assertNotNull($commande->frais);
        $this->assertSame(2000.0, $commande->frais->coutBonus());

        $s = $this->en($this->admin)->getJson(self::API.'/synthese')->assertOk()->json('data.chiffres');
        $commission = (float) $commande->fresh()->commission_commercial;
        $this->assertEquals(200000 - 150000 - 2000, $s['benefice_depart']);
        // Frais des commandes : commission, mobile money, carton, moins le montant en plus (livraison neutre).
        $this->assertEquals($commission + 500 + 300 - 1000, $s['frais_commandes']);
        $this->assertEquals($s['benefice_depart'] - $s['frais_commandes'], $s['benefice_final']);

        // Les frais restent modifiables, avec trace.
        $this->en($this->admin)->putJson("/api/v1/admin/commandes/{$commande->id}/frais", ['frais' => ['carton' => 600]])->assertOk()->assertJsonPath('data.frais.carton', 600);
        $this->assertSame(2, ComptaTrace::where('objet', 'frais_commande')->count());
    }

    public function test_une_annulation_avec_frais_deja_faits_est_une_perte(): void
    {
        $produit = $this->creerProduitPhysique(['prix' => 100000, 'prix_vente' => 120000]);
        $client = $this->creerClient();
        $id = $this->en($this->creerCommercial())->postJson('/api/v1/commandes', [
            'client_id' => $client->id, 'adresse_id' => $this->creerAdresseAvecLocalite($client)->id,
            'lignes' => [['produit_id' => $produit->id, 'quantite' => 1]],
        ])->assertCreated()->json('data.id');
        $this->en($this->admin)->patchJson("/api/v1/admin/commandes/{$id}/statut", [
            'statut_commande' => STATUT_COMMANDE_ANNULEE, 'frais' => ['perte_annulation' => 1500, 'raison_annulation' => 'Client absent'],
        ])->assertOk();

        $r = $this->en($this->admin)->getJson(self::API.'/synthese')->assertOk()->json('data');
        $this->assertEquals(1500, collect($r['resultat'])->firstWhere('cle', 'pertes_annulation')['montant']);
        $this->assertEquals(-1500, $r['chiffres']['benefice']);
    }

    public function test_depense_charge_fixe_avance_et_argent_disponible(): void
    {
        Carbon::setTestNow('2026-12-15 10:00:00');
        $wave = $this->compte('wave');
        // Argent compté : 100 000 sur Wave.
        $this->en($this->admin)->postJson(self::API.'/verifications', ['lignes' => [['compte_id' => $wave, 'montant' => 100000]]])->assertCreated();
        Carbon::setTestNow('2026-12-15 11:00:00');

        $this->en($this->admin)->postJson(self::API.'/operations', ['nature' => 'depense', 'type' => 'Transport', 'montant' => 5000, 'date_operation' => '2026-12-15', 'compte_id' => $wave, 'auteur' => 'Awa'])->assertCreated();
        $charge = $this->en($this->admin)->postJson(self::API.'/charges', ['libelle' => 'Salaire secrétaire', 'type' => 'Salaire', 'montant' => 62000, 'salaire' => true, 'debut' => '2026-12-01'])->assertOk()->json('data.id');
        // Avance de 20 000 puis paiement du reste : le salaire n'est compté qu'une fois.
        $this->en($this->admin)->postJson(self::API."/charges/{$charge}/payer", ['periode' => '2026-12', 'avance' => true, 'montant' => 20000, 'compte_id' => $wave])->assertCreated();
        $this->en($this->admin)->postJson(self::API."/charges/{$charge}/payer", ['periode' => '2026-12', 'compte_id' => $wave])->assertCreated()->assertJsonPath('data.montant', 42000);
        $this->en($this->admin)->postJson(self::API."/charges/{$charge}/payer", ['periode' => '2026-12'])->assertStatus(422);
        $c = $this->en($this->admin)->getJson(self::API.'/charges?mois=2026-12')->assertOk()->json('data');
        $this->assertTrue($c['charges'][0]['paye']);
        // Résultat : part des jours passés (15 jours sur 31) ; trésorerie : 62 000 payés.
        $this->assertEquals(round(62000 * 15 / 31, 2), $c['prorata_jours_passes']);

        // Sécuriser : pas plus que l'argent disponible (100 000 − 5 000 − 62 000 = 33 000).
        $this->en($this->admin)->postJson(self::API.'/operations', ['nature' => 'securise', 'sens' => -1, 'montant' => 40000, 'date_operation' => '2026-12-15'])->assertStatus(422);
        $this->en($this->admin)->postJson(self::API.'/operations', ['nature' => 'securise', 'sens' => -1, 'montant' => 10000, 'date_operation' => '2026-12-15'])->assertCreated();

        $a = $this->en($this->admin)->getJson(self::API.'/accueil?date_debut=2026-12-01&date_fin=2026-12-31')->assertOk()->json('data');
        $this->assertEquals(23000, $a['argent_disponible']['montant']);
        $this->assertEquals(10000, $a['montant_securise']);
        $this->assertEquals(23000 + 10000 - $a['a_payer']['total'] + $a['argent_produits']['total'], $a['tout_ce_quon_a']);
        $this->assertEquals(100000 - 5000 - 62000, collect($a['disposition']['comptes'])->firstWhere('id', $wave)['montant']);
        $this->assertEquals(5000, collect($a['resultat'])->firstWhere('cle', 'depenses_variables')['montant']);
        $this->assertGreaterThan(0, ComptaTrace::count());
        Carbon::setTestNow();
    }

    public function test_a_payer_marquer_paye_une_livraison_et_une_autre_somme(): void
    {
        $produit = $this->creerProduitPhysique(['prix' => 100000, 'prix_vente' => 130000]);
        $commande = $this->venteLivree($produit, ['cout_livreur' => 2500]);

        $a = $this->en($this->admin)->getJson(self::API.'/a-payer')->assertOk()->json('data');
        $part = collect($a['parts'])->firstWhere('commande_id', $commande->id);
        $this->assertSame('livraison', $part['objet']);
        $this->assertEquals(2500, $part['montant']);

        $this->en($this->admin)->postJson(self::API.'/a-payer/marquer', ['parts' => [$part], 'deja_garde' => true])->assertOk()->assertJsonPath('data.payes', 1);
        $this->assertNull(collect($this->en($this->admin)->getJson(self::API.'/a-payer')->json('data.parts'))->firstWhere('commande_id', $commande->id));

        $dette = $this->en($this->admin)->postJson(self::API.'/dettes', ['libelle' => 'Réparation moto', 'montant' => 8000, 'date_dette' => now()->toDateString()])->assertOk()->json('data.id');
        $this->en($this->admin)->postJson(self::API.'/a-payer/marquer', ['dette_id' => $dette, 'montant' => 9000])->assertStatus(422);
        $this->en($this->admin)->postJson(self::API.'/a-payer/marquer', ['dette_id' => $dette, 'montant' => 8000, 'compte_id' => $this->compte('especes')])->assertOk();
        $this->assertSame([], $this->en($this->admin)->getJson(self::API.'/a-payer')->json('data.dettes'));
    }

    public function test_investissement_retour_perte_et_objectif_en_semaines(): void
    {
        $id = $this->en($this->admin)->postJson(self::API.'/investissements', ['type' => 'Sacs', 'libelle' => '100 sacs', 'quantite' => 100, 'montant' => 50000, 'date_investissement' => now()->toDateString(), 'compte_id' => $this->compte('banque')])->assertOk()->json('data.id');
        $this->en($this->admin)->postJson(self::API."/investissements/{$id}/mouvement", ['sorte' => 'retour', 'montant' => 20000])->assertOk();
        $this->en($this->admin)->postJson(self::API."/investissements/{$id}/mouvement", ['sorte' => 'perte', 'montant' => 5000])->assertOk();
        $i = collect($this->en($this->admin)->getJson(self::API.'/investissements')->assertOk()->json('data.investissements'))->firstWhere('id', $id);
        $this->assertEquals(20000, $i['entrant']);
        $this->assertEquals(25000, $i['en_cours']);
        $this->assertEquals(5000, $i['perdu']);

        $o = $this->en($this->admin)->postJson(self::API.'/objectifs', ['sorte' => 'vendre', 'montant' => 1000000, 'debut' => '2027-02-01', 'mois' => 1])->assertCreated()->json('data');
        // Février 2027 : lundis 1, 8, 15 et 22 → 4 semaines de 250 000.
        $this->assertCount(4, $o['semaines']);
        $this->assertEquals(250000, $o['semaines'][0]['cible']);
        $this->assertSame('a_venir', $o['semaines'][0]['etat']);
    }
}
