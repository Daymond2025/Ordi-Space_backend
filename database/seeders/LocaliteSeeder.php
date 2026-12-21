<?php

namespace Database\Seeders;

use App\Models\FraisLivraisonProduit;
use App\Models\Localite;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

class LocaliteSeeder extends Seeder
{
    /**
     * Liste de référence standard (pas de source "officielle" à attendre —
     * ce sont de simples lignes de table, faciles à étendre plus tard).
     */
    private const COMMUNES_ABIDJAN = [
        'Abobo', 'Adjamé', 'Attécoubé', 'Cocody', 'Koumassi', 'Marcory', 'Plateau',
        'Port-Bouët', 'Treichville', 'Yopougon', 'Bingerville', 'Songon', 'Anyama',
    ];

    /**
     * Villes et localités de l'intérieur du pays, rangées par région : chefs-lieux
     * de région, de département et de sous-préfecture, plus les gros bourgs où
     * vivent des clients. Les 20 premières villes historiques sont conservées.
     */
    private const VILLES_COTE_IVOIRE = [
        // Villes historiques de la liste.
        'Bouaké', 'Yamoussoukro', 'San-Pédro', 'Korhogo', 'Man', 'Divo', 'Gagnoa',
        'Abengourou', 'Bondoukou', 'Séguéla', 'Odienné', 'Daloa', 'Bouaflé', 'Aboisso',
        'Agboville', 'Dabou', 'Grand-Bassam', 'Soubré', 'Issia', 'Ferkessédougou',

        // District autonome d'Abidjan (hors communes) et Grands-Ponts.
        'Attinguié', 'Brofodoumé', 'Jacqueville', 'Grand-Lahou', 'Toupah', 'Lopou', 'Débrimou',
        'Ahouanou', 'Attoutou', 'Sassako Bégnini', 'Ebonou',

        // Agnéby-Tiassa.
        'Tiassalé', 'Sikensi', 'Taabo', 'Azaguié', 'Rubino', 'Céchi', 'Grand-Morié', "N'Douci",
        'Gomon', 'Oress-Krobou', 'Loviguié', 'Attobrou', 'Morokro', 'Elibou',
        'Pacobo', 'Becouéfin',

        // La Mé.
        'Adzopé', 'Akoupé', 'Alépé', 'Yakassé-Attobrou', 'Afféry', 'Agou', 'Bécédi-Brignan',
        'Annépé', 'Assikoi', 'Biéby', 'Yakassé-Mé', 'Montezo', 'Danguira', 'Aboudé', 'Grand-Akoudzin',
        'Akoupé-Zeudji', 'Abongoua',

        // Sud-Comoé.
        'Adiaké', 'Tiapoum', 'Bonoua', 'Ayamé', 'Maféré', 'Bianouan', 'Noé', 'Assinie-Mafia',
        'Assinie', 'Etuéboué', 'Krindjabo', 'Yaou', 'Adaou', 'Ehania', 'Nouamou',

        // Indénié-Djuablin.
        'Agnibilékrou', 'Bettié', 'Niablé', 'Zaranou', 'Amélékia', 'Ebilassokro', 'Akoboissué',
        'Aniassué', 'Duffrébo', 'Yakassé-Féyassé', 'Damé', 'Tanguélan',

        // Moronou.
        'Bongouanou', 'Arrah', "M'Batto", 'Anoumaba', 'Kotobi', 'Tiémélékro', 'Assié-Koumassi',
        'Andé', 'Krégbé',

        // N'Zi.
        'Dimbokro', 'Bocanda', 'Kouassi-Kouassikro', 'Bengassou', 'Abigui', 'Diangokro',
        'Kouadioblékro', 'Ettrokro',

        // Iffou.
        'Daoukro', "M'Bahiakro", 'Prikro', 'Ouellé', 'Ananda', 'Akpassanou', 'Famienkro',
        'Koffi-Amonkro', 'Kokomian', 'Satama-Sokoro', 'Bonguéra',

        // Bélier et Yamoussoukro.
        'Toumodi', 'Tiébissou', 'Didiévi', 'Djékanou', 'Kpouèbo', 'Molonou-Blé', 'Raviart',
        'Angoda', 'Kokumbo', 'Yakpabo-Sakassou', 'Lomokankro', 'Attiégouakro', 'Kossou', 'Bonikro',
        'Lolobo', 'Tié-Diékro',

        // Gbêkê.
        'Sakassou', 'Béoumi', 'Botro', 'Brobo', 'Djébonoua', 'Diabo', 'Languibonou', 'Bodokro',
        'Ayaou-Sran', 'Kondrobo', 'Krofoinsou', 'Bounda', 'Mamini',
        'Toumodi-Sakassou', 'Ando-Kékrénou', 'Marabadiassa',

        // Hambol.
        'Katiola', 'Dabakala', 'Niakaramandougou', 'Fronan', 'Timbé', 'Tafiré', 'Boniérédougou',
        'Satama-Sokoura', 'Foumbolo', 'Bassawa', 'Arikokaha', 'Tortiya', 'Badikaha', 'Niédiékaha',
        'Sokala-Sobara', 'Nambingué',

        // Poro.
        'Sinématiali', 'Dikodougou', "M'Bengué", 'Karakoro', 'Napiéolédougou', 'Niofoin',
        'Tioroniaradougou', 'Komborodougou', 'Guiembé', 'Kanoroba', 'Boron', 'Nafoun', 'Lataha',
        'Sirasso', 'Koni', 'Katiali', 'Kombolokoura', 'Dassoungboho', 'Kiémou',
        'Nganon',

        // Tchologo.
        'Ouangolodougou', 'Kong', 'Koumbala', 'Niellé', 'Diawala', 'Kaouara', 'Togoniéré', 'Sikolo',
        'Bilimono', 'Nafana', 'Toumoukoro', 'Kafolo',

        // Bagoué.
        'Boundiali', 'Tengréla', 'Kouto', 'Gbon', 'Kolia', 'Kasséré', 'Siempurgo', 'Ganaoni',
        'Blességué', 'Sianhala', 'Papara', 'Débété', 'Kanakono', 'Baya',

        // Kabadougou et Folon.
        'Madinani', 'Gbéléban', 'Séguélon', 'Samatiguila', 'Tiémé', 'Bako', 'Dioulatiédougou',
        'Fengolo', 'Kimbirila-Nord', 'Bougousso', 'Minignan', 'Kaniasso', 'Sokoro', 'Tienko',
        'Goulia', 'Mahandiana-Sokourani', 'Kimbirila-Sud',

        // Bafing.
        'Touba', 'Koro', 'Ouaninou', 'Booko', 'Borotou', 'Mahandougou', 'Guintéguéla', 'Foungbesso',
        'Gbélo', 'Dioman',

        // Worodougou et Béré.
        'Kani', 'Massala', 'Worofla', 'Dualla', 'Sifié', 'Kamalo', 'Djibrosso', 'Bobi-Diarabana',
        'Morondo', 'Fadiadougou', 'Mankono', 'Dianra', 'Kounahiri', 'Tiéningboué', 'Marandallah',
        'Sarhala', 'Bouandougou', 'Kongasso', 'Dianra-Village',

        // Tonkpi.
        'Danané', 'Biankouma', 'Zouan-Hounien', 'Sipilou', 'Logoualé', 'Sangouiné', 'Mahapleu',
        'Gbonné', 'Bin-Houyé', 'Téapleu', 'Santa', 'Podiagouiné', 'Fagnampleu', 'Yorodougou', 'Kpata',
        'Zagoué', 'Gbangbégouiné', 'Kouan-Houlé',

        // Guémon.
        'Duékoué', 'Bangolo', 'Kouibly', 'Facobly', 'Guézon', 'Zéo', 'Bagohouo', 'Diéouzon',
        'Gohouo-Zagna', 'Guinglo-Tahouaké', 'Totrodrou', 'Semien', 'Kahin-Zarabaon', 'Gbapleu',
        'Béoué-Zibiao', 'Niambly', 'Toa-Zéo',

        // Cavally.
        'Guiglo', 'Bloléquin', 'Toulépleu', 'Taï', 'Zagné', 'Kaadé', 'Péhé', 'Doké', 'Tiobly',
        'Nizahon', 'Bédy-Goazon', 'Méo', 'Diboké', 'Zéaglo',

        // Haut-Sassandra.
        'Vavoua', 'Zoukougbeu', 'Bédiala', 'Gboguhé', 'Saïoua', 'Gadouan', 'Gonaté', 'Zaïbo', 'Dania',
        'Kétro-Bassam', 'Nahio', 'Boguédia', 'Tapéguia', 'Iboguhé', 'Domangbeu', 'Gbétitapéa',
        'Seitifla', 'Dananon', 'Bazra-Nattis', 'Gregbeu',

        // Marahoué.
        'Sinfra', 'Zuénoula', 'Bonon', 'Gohitafla', 'Kononfla', 'Kouétinfla', 'Pakouabo', 'Bégbessou',
        'Bazré', 'Maminigui', 'Vouéboufla', 'Iriéfla', 'Tibéita', 'Zanzra',
        'Kanzra', 'Manfla', 'Huafla',

        // Gôh.
        'Oumé', 'Guibéroua', 'Ouragahio', 'Bayota', 'Sérihio', 'Dignago', 'Gnagbodougnoa', 'Galébré',
        'Yopohué', 'Doukouyo', 'Diégonéfla', 'Tonla', 'Gbadjé',
        'Guépahouo',

        // Lôh-Djiboua.
        'Lakota', 'Guitry', 'Hiré', 'Zikisso', 'Didoko', 'Nébo', 'Ogoudou', 'Chiépo', 'Niambézaria',
        'Djidji', 'Gbagbam', 'Goudouko', 'Lauzoua', 'Yocoboué', 'Dairo-Didizo', 'Watté',
        'Zégo',

        // Nawa.
        'Méagui', 'Buyo', 'Guéyo', 'Gnamangui', 'Grand-Zattry', 'Okrouyo', 'Liliyo', 'Oupoyo',
        'Dabouyo', 'Gagny', 'Yabayo', 'Petit-Bondoukou',

        // San-Pédro et Gbôklé.
        'Tabou', 'Grand-Béréby', 'Doba', 'Dogbo', 'Gabiadji', 'Grabo', 'Olodio', 'Djouroutou',
        'Djamandioké', 'Sassandra', 'Fresco', 'Dakpadou', 'Grihiri', 'Lobakuya', 'Médon', 'Sago',
        'Dahiri', 'Monogaga', 'Drewin',

        // Gontougo.
        'Tanda', 'Koun-Fao', 'Transua', 'Sandégué', 'Assuéfry', 'Kouassi-Datékro', 'Tankessé',
        'Tabagne', 'Laoudi-Ba', 'Sorobango', 'Gouméré', 'Appimandoum', 'Yézimala', 'Amanvi',
        'Bandakagni-Sokoura', 'Kouassi-N\'Dawa', 'Pinda-Boroko',

        // Bounkani.
        'Bouna', 'Doropo', 'Nassian', 'Téhini', 'Bouko', 'Ondéfidouo', 'Youndouo', 'Kalamon', 'Danoa',
        'Kakpin', 'Sominassé', 'Tougbo', 'Gogo', 'Varalé',
    ];

    public function run(): void
    {
        $this->creerManquantes(self::COMMUNES_ABIDJAN, TYPE_LOCALITE_COMMUNE_ABIDJAN);
        $nouvellesVilles = $this->creerManquantes(self::VILLES_COTE_IVOIRE, TYPE_LOCALITE_VILLE);
        $this->ouvrirLivraisonVers($nouvellesVilles);
    }

    /** Clé de comparaison insensible à la casse et aux accents (comme l'index unique MySQL). */
    private function cle(string $nom): string
    {
        return Str::lower(Str::ascii($nom));
    }

    /**
     * Crée en un seul insert les localités absentes — rejoué à chaque
     * déploiement (db:seed), donc idempotent et rapide même avec ~450 noms.
     *
     * @param  list<string>  $noms
     * @return list<int> identifiants des localités créées par cet appel
     */
    private function creerManquantes(array $noms, string $type): array
    {
        $existantes = Localite::pluck('nom')->mapWithKeys(fn ($nom) => [$this->cle($nom) => true])->all();
        $maintenant = now();
        $aCreer = [];

        foreach ($noms as $nom) {
            $nom = trim($nom);
            $cle = $this->cle($nom);

            if ($nom === '' || isset($existantes[$cle])) {
                continue;
            }

            $existantes[$cle] = true;
            $aCreer[] = ['nom' => $nom, 'type' => $type, 'created_at' => $maintenant, 'updated_at' => $maintenant];
        }

        foreach (array_chunk($aCreer, 200) as $lot) {
            Localite::insert($lot);
        }

        return $aCreer === [] ? [] : Localite::whereIn('nom', array_column($aCreer, 'nom'))->pluck('id')->all();
    }

    /**
     * Le barème d'un produit se saisit en 2 montants (Abidjan / hors Abidjan)
     * et crée une ligne par localité connue à ce moment-là : une ville ajoutée
     * ensuite n'aurait aucun tarif — la commande y serait refusée et la ville
     * absente des formulaires qui listent les villes du barème. Chaque produit
     * qui livre déjà hors d'Abidjan reçoit donc, pour les villes qui viennent
     * d'être créées (et seulement elles), son tarif hors Abidjan (le plus élevé
     * de ses villes, par prudence). Les exclusions choisies sur les localités
     * existantes ne sont pas touchées.
     *
     * @param  list<int>  $villes
     */
    private function ouvrirLivraisonVers(array $villes): void
    {
        if ($villes === []) {
            return;
        }

        $maintenant = now();
        $tarifs = FraisLivraisonProduit::query()
            ->whereHas('localite', fn ($q) => $q->where('type', TYPE_LOCALITE_VILLE))
            ->whereNotIn('localite_id', $villes)
            ->selectRaw('produit_id, MAX(montant) as montant')
            ->groupBy('produit_id')
            ->pluck('montant', 'produit_id');

        foreach ($tarifs as $produitId => $montant) {
            $lignes = array_map(fn ($localiteId) => [
                'produit_id' => $produitId,
                'localite_id' => $localiteId,
                'montant' => $montant,
                'created_at' => $maintenant,
                'updated_at' => $maintenant,
            ], $villes);

            foreach (array_chunk($lignes, 200) as $lot) {
                FraisLivraisonProduit::insertOrIgnore($lot);
            }
        }
    }
}
