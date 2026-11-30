<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Adresse;
use App\Models\Client;
use App\Models\JournalAudit;
use App\Models\Localite;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Import d'une liste de clients (fichier CSV de l'Admin des clients).
 *
 * Le fichier est lu et ses colonnes associées aux champs Ordi'Space côté
 * Admin (les intitulés du fichier ne correspondent pas forcément aux
 * nôtres) : ce endpoint reçoit des lignes déjà mises au format, par lots.
 *
 * Chaque client est créé comme un client enregistré par un commercial
 * (Client::creerCompteMinimal : nom + téléphone, sans mot de passe) — il
 * active son espace lui-même plus tard par code WhatsApp. Aucun message
 * n'est envoyé aux clients importés.
 */
class ImportClientController extends Controller
{
    /** Taille maximale d'un lot (l'Admin découpe les gros fichiers). */
    private const LOT_MAX = 500;

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'lignes' => ['required', 'array', 'min:1', 'max:'.self::LOT_MAX],
            'lignes.*.numero_ligne' => ['nullable', 'integer'],
            'lignes.*.nom' => ['nullable', 'string', 'max:255'],
            'lignes.*.prenom' => ['nullable', 'string', 'max:255'],
            'lignes.*.nom_complet' => ['nullable', 'string', 'max:255'],
            'lignes.*.telephone' => ['nullable', 'string', 'max:60'],
            'lignes.*.email' => ['nullable', 'string', 'max:255'],
            'lignes.*.commune' => ['nullable', 'string', 'max:255'],
            'lignes.*.adresse' => ['nullable', 'string', 'max:255'],
        ]);

        $localites = $this->indexLocalites();
        $rapport = ['crees' => 0, 'existants' => 0, 'erreurs' => [], 'avertissements' => []];

        foreach ($data['lignes'] as $index => $ligne) {
            $numero = $ligne['numero_ligne'] ?? $index + 1;
            $resultat = $this->importerLigne($ligne, $localites);

            if ($resultat['statut'] === 'erreur') {
                $rapport['erreurs'][] = ['ligne' => $numero, 'motif' => $resultat['motif']];

                continue;
            }

            $rapport[$resultat['statut'] === 'cree' ? 'crees' : 'existants']++;
            foreach ($resultat['avertissements'] as $avertissement) {
                $rapport['avertissements'][] = ['ligne' => $numero, 'motif' => $avertissement];
            }
        }

        if ($rapport['crees'] > 0) {
            JournalAudit::enregistrer(
                $request->user()->id,
                ACTION_CLIENTS_IMPORTES,
                'client',
                "{$rapport['crees']} client(s) importé(s) depuis un fichier par un administrateur.",
                donnees: ['crees' => $rapport['crees'], 'existants' => $rapport['existants'], 'erreurs' => count($rapport['erreurs'])],
            );
        }

        return $this->success($rapport);
    }

    /**
     * @param  array<string, string|null>  $ligne
     * @param  array<string, Localite>  $localites
     * @return array{statut: string, motif?: string, avertissements: list<string>}
     */
    private function importerLigne(array $ligne, array $localites): array
    {
        $avertissements = [];

        [$nom, $prenom] = $this->nomEtPrenom($ligne);
        if ($nom === '') {
            return ['statut' => 'erreur', 'motif' => 'Nom manquant.', 'avertissements' => []];
        }

        $telephoneBrut = trim((string) ($ligne['telephone'] ?? ''));
        if ($telephoneBrut === '') {
            return ['statut' => 'erreur', 'motif' => 'Téléphone manquant.', 'avertissements' => []];
        }
        // Un fichier peut contenir plusieurs numéros dans la même case
        // ("07 00 00 00 00 / 05 00 00 00 00") : on garde le premier.
        $telephoneBrut = preg_split('#\s*[/;|]\s*|\s+-\s+#', $telephoneBrut)[0];
        $chiffres = strlen(preg_replace('/\D/', '', $telephoneBrut));
        if ($chiffres < 8 || $chiffres > 15) {
            return ['statut' => 'erreur', 'motif' => "Téléphone invalide : « {$telephoneBrut} ».", 'avertissements' => []];
        }
        $telephone = normaliser_telephone($telephoneBrut);

        User::libererIdentifiantsSupprimes(ROLE_CLIENT, null, $telephone);
        $existant = User::where('telephone', $telephone)->where('type_utilisateur', ROLE_CLIENT)->first();
        if ($existant) {
            // Jamais d'écrasement : la fiche existante (commandes, adresses…) fait foi.
            return ['statut' => 'existant', 'avertissements' => []];
        }

        $email = $this->emailUtilisable($ligne['email'] ?? null, $avertissements);

        $user = Client::creerCompteMinimal($nom, $prenom, $telephone);
        if ($email) {
            $user->forceFill(['email' => $email])->save();
        }

        $this->creerAdresse($user->id, $ligne, $localites, $avertissements);

        return ['statut' => 'cree', 'avertissements' => $avertissements];
    }

    /**
     * Nom + prénom séparés si le fichier les a, sinon le nom complet est
     * gardé tel quel dans `nom` (impossible de deviner l'ordre nom/prénom).
     *
     * @param  array<string, string|null>  $ligne
     * @return array{0: string, 1: string|null}
     */
    private function nomEtPrenom(array $ligne): array
    {
        $nom = $this->nettoyer($ligne['nom'] ?? null);
        $prenom = $this->nettoyer($ligne['prenom'] ?? null);

        if ($nom === '') {
            $nom = $this->nettoyer($ligne['nom_complet'] ?? null);
            if ($nom === '' && $prenom !== '') {
                [$nom, $prenom] = [$prenom, ''];
            }
        }

        return [Str::limit($nom, 100, ''), $prenom !== '' ? Str::limit($prenom, 100, '') : null];
    }

    /** @param  list<string>  $avertissements */
    private function emailUtilisable(?string $email, array &$avertissements): ?string
    {
        $email = trim((string) $email);
        if ($email === '') {
            return null;
        }
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $avertissements[] = "E-mail ignoré (format invalide) : « {$email} ».";

            return null;
        }

        User::libererIdentifiantsSupprimes(ROLE_CLIENT, $email);
        if (User::where('type_utilisateur', ROLE_CLIENT)->whereRaw('LOWER(email) = ?', [mb_strtolower($email)])->exists()) {
            $avertissements[] = "E-mail ignoré (déjà utilisé par un autre client) : « {$email} ».";

            return null;
        }

        return $email;
    }

    /**
     * Adresse facultative : la commune est rapprochée des localités
     * Ordi'Space (frais de livraison) ; si elle n'est pas reconnue, l'adresse
     * est gardée en texte libre, sans localité.
     *
     * @param  array<string, string|null>  $ligne
     * @param  array<string, Localite>  $localites
     * @param  list<string>  $avertissements
     */
    private function creerAdresse(int $clientId, array $ligne, array $localites, array &$avertissements): void
    {
        $commune = $this->nettoyer($ligne['commune'] ?? null);
        $precision = $this->nettoyer($ligne['adresse'] ?? null);
        if ($commune === '' && $precision === '') {
            return;
        }

        $localite = $commune !== '' ? ($localites[$this->cle($commune)] ?? null) : null;
        if ($commune !== '' && ! $localite) {
            $avertissements[] = "Commune « {$commune} » non reconnue : adresse enregistrée sans localité de livraison.";
        }

        $ville = $localite
            ? ($localite->type === TYPE_LOCALITE_COMMUNE_ABIDJAN ? 'Abidjan' : $localite->nom)
            : ($commune !== '' ? $commune : 'Non précisée');

        Adresse::create([
            'client_id' => $clientId,
            'ville' => Str::limit($ville, 255, ''),
            'rue' => Str::limit($localite?->nom ?? ($commune !== '' ? $commune : $precision), 255, ''),
            'precision_lieu' => $precision !== '' ? Str::limit($precision, 255, '') : null,
            'pays' => "Côte d'Ivoire",
            'localite_id' => $localite?->id,
        ]);
    }

    /** @return array<string, Localite> */
    private function indexLocalites(): array
    {
        $index = [];
        foreach (Localite::all() as $localite) {
            $index[$this->cle($localite->nom)] = $localite;
        }

        return $index;
    }

    /** Clé de rapprochement : sans accents, casse ni ponctuation ("Yopougon-Selmer" = "yopougon selmer"). */
    private function cle(string $texte): string
    {
        return preg_replace('/[^a-z0-9]/', '', Str::lower(Str::ascii($texte)));
    }

    private function nettoyer(?string $valeur): string
    {
        return trim(preg_replace('/\s+/u', ' ', (string) $valeur));
    }
}
