<?php

namespace App\Http\Controllers\Api\Admin;

use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Commercial;
use App\Models\Coordinateur;
use App\Models\Fournisseur;
use App\Models\Livreur;
use App\Models\Partenaire;
use App\Models\Recruteur;
use App\Models\TechnicienMaintenance;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class UtilisateurController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $query = User::query();

        if ($request->filled('type_utilisateur')) {
            $query->where('type_utilisateur', $request->string('type_utilisateur'));
        }

        // Recherche par nom, prénom, téléphone ou e-mail (écrans Revendeurs/Recruteurs).
        if ($request->filled('search')) {
            $terme = '%'.$request->string('search').'%';
            $query->where(fn ($q) => $q->where('nom', 'like', $terme)->orWhere('prenom', 'like', $terme)
                ->orWhere('telephone', 'like', $terme)->orWhere('email', 'like', $terme));
        }

        // Recruteur : sa ville (profil) accompagne le compte.
        if ($request->string('type_utilisateur')->toString() === ROLE_RECRUTEUR) {
            $query->with('profilRecruteur');
        }

        return $this->success($query->latest()->latest('id')->paginate(paginate_per_page($request)));
    }

    public function show(User $utilisateur): JsonResponse
    {
        return $this->success($utilisateur);
    }

    /**
     * Création manuelle d'un utilisateur par l'admin : Coordinateur et
     * Technicien n'ont aucune autre voie de création (rôles internes exclus
     * de l'auto-inscription). Client/Fournisseur/Livreur peuvent aussi être
     * créés ici directement (ex. accompagné par téléphone, partenaire onboardé
     * en personne), en plus de leur auto-inscription classique depuis l'appli.
     */
    public function provisionner(Request $request): JsonResponse
    {
        // Technicien de maintenance : seul rôle sans aucune connexion par
        // e-mail/mot de passe (app Maintenancier = téléphone+OTP uniquement,
        // voir TelephoneAuthController) — email/password deviennent
        // optionnels pour lui, téléphone devient au contraire obligatoire
        // (c'est son seul identifiant de connexion).
        // Même règle pour le Partenaire (app Partenaire = téléphone+OTP) et
        // le Commercial (entité interne, compte créé par l'Admin avec son
        // numéro, plus d'auto-inscription).
        $estTechnicien = in_array($request->input('type_utilisateur'), [ROLE_TECHNICIEN_MAINTENANCE, ROLE_PARTENAIRE, ROLE_COMMERCIAL, ROLE_REVENDEUR, ROLE_RECRUTEUR], true);

        // Comptes supprimés : leur e-mail/téléphone redevient disponible.
        $type = $request->input('type_utilisateur');
        if (is_string($type)) {
            User::libererIdentifiantsSupprimes(
                $type,
                $request->input('email'),
                $request->filled('telephone') ? normaliser_telephone((string) $request->input('telephone')) : null,
            );
        }

        // E-mail de la direction déjà pris pour ce rôle : on met ce compte à
        // jour (et on le réactive) au lieu de refuser la création.
        $existant = User::estEmailDirection($request->input('email')) && is_string($type)
            ? User::where('type_utilisateur', $type)->whereRaw('LOWER(email) = ?', [mb_strtolower(trim((string) $request->input('email')))])->first()
            : null;

        $data = $request->validate([
            'nom' => ['required', 'string', 'max:100'],
            'prenom' => ['nullable', 'string', 'max:100'],
            'email' => [$estTechnicien ? 'nullable' : 'required', 'email', Rule::unique('users', 'email')->ignore($existant?->id)->where('type_utilisateur', $request->input('type_utilisateur'))],
            'telephone' => [$estTechnicien ? 'required' : 'nullable', 'string', 'max:30'],
            'password' => [$estTechnicien ? 'nullable' : 'required', Password::min(8)->mixedCase()->numbers()],
            'type_utilisateur' => ['required', Rule::in(roles_provisionnes_par_admin())],
            'specialite' => ['required_if:type_utilisateur,'.ROLE_TECHNICIEN_MAINTENANCE, 'nullable', 'string', 'max:150'],
            'nom_entreprise' => ['required_if:type_utilisateur,'.ROLE_FOURNISSEUR, 'nullable', 'string', 'max:150'],
            'type_vehicule' => ['nullable', 'string', Rule::in(TYPES_VEHICULE_LIVREUR)],
            'zone_couverture' => ['nullable', 'string', 'max:255'],
            // Commercial (humain) : mêmes champs métier optionnels que sur sa
            // fiche (voir CommercialController::modifierProfilAdmin()).
            'localisation' => ['nullable', 'string', 'max:255'],
            // Interne (salarié : 1 000 F par produit vendu) ou indépendant
            // (recruté : commission propre au produit, 2 500 F par défaut).
            'categorie_commercial' => ['required_if:type_utilisateur,'.ROLE_COMMERCIAL, 'nullable', Rule::in(CATEGORIES_COMMERCIAL)],
            // Partenaire : boutique, remise par défaut (%) sur le prix
            // Ordi'Space et villes couvertes (voir Admin\PartenaireController).
            'nom_boutique' => ['required_if:type_utilisateur,'.ROLE_PARTENAIRE, 'nullable', 'string', 'max:150'],
            'adresse_boutique' => ['nullable', 'string', 'max:255'],
            // Recruteur : ville d'activité (facultative).
            'ville' => ['nullable', 'string', 'max:100'],
            'remise_defaut' => ['nullable', 'numeric', 'min:0', 'max:90'],
            'localite_ids' => ['required_if:type_utilisateur,'.ROLE_PARTENAIRE, 'nullable', 'array', 'min:1'],
            'localite_ids.*' => ['integer', 'distinct', 'exists:localites,id'],
            // Optionnelle, quel que soit le rôle créé — même champ que pour
            // l'auto-inscription (RegisterRequest/InscrireTelephoneRequest).
            'photo' => ['nullable', 'file', 'image', 'mimes:'.IMAGE_MIMES_AUTORISES, 'max:'.IMAGE_MAX_POIDS_KO],
        ]);

        // Le téléphone est l'identifiant de connexion de ces rôles : un
        // doublon rendrait la connexion ambiguë (TelephoneAuthController).
        if ($estTechnicien && User::where('telephone', normaliser_telephone($data['telephone']))->where('type_utilisateur', $data['type_utilisateur'])->where('id', '!=', $existant?->id ?? 0)->exists()) {
            throw ValidationException::withMessages(['telephone' => ['Ce numéro est déjà utilisé par un autre compte de ce rôle.']]);
        }

        $photoPath = $request->hasFile('photo') ? $request->file('photo')->store(PHOTO_PROFIL_DOSSIER, IMAGE_PRODUIT_DISQUE) : null;

        $user = DB::transaction(function () use ($data, $photoPath, $existant) {
            if ($existant) {
                $existant->update(array_filter([
                    'nom' => $data['nom'],
                    'prenom' => $data['prenom'] ?? null,
                    'telephone' => isset($data['telephone']) ? normaliser_telephone($data['telephone']) : null,
                    'password' => isset($data['password']) ? Hash::make($data['password']) : null,
                    'statut_compte' => STATUT_COMPTE_ACTIF,
                    'photo' => $photoPath,
                ], fn ($v) => $v !== null));
            }

            $user = $existant ?? User::create([
                'nom' => $data['nom'],
                'prenom' => $data['prenom'] ?? null,
                'email' => $data['email'] ?? null,
                'telephone' => isset($data['telephone']) ? normaliser_telephone($data['telephone']) : null,
                // Sans mot de passe choisi (technicien) : généré et jamais
                // communiqué, comme pour les comptes créés par téléphone+OTP
                // (TelephoneAuthController::creerComptePersonnel()).
                'password' => Hash::make($data['password'] ?? Str::random(40)),
                'type_utilisateur' => $data['type_utilisateur'],
                'statut_compte' => STATUT_COMPTE_ACTIF,
                'photo' => $photoPath,
            ]);

            match ($data['type_utilisateur']) {
                ROLE_COORDINATEUR => Coordinateur::firstOrCreate(['user_id' => $user->id]),
                ROLE_TECHNICIEN_MAINTENANCE => TechnicienMaintenance::firstOrCreate(['user_id' => $user->id], [
                    'specialite' => $data['specialite'] ?? null,
                ]),
                ROLE_CLIENT => Client::firstOrCreate(['user_id' => $user->id], [
                    'code_parrainage' => Client::genererCodeParrainage($data['nom']),
                ]),
                ROLE_FOURNISSEUR => Fournisseur::firstOrCreate(['user_id' => $user->id], [
                    'nom_entreprise' => $data['nom_entreprise'],
                ]),
                ROLE_LIVREUR => Livreur::firstOrCreate(['user_id' => $user->id], [
                    'type_vehicule' => $data['type_vehicule'] ?? null,
                    'zone_couverture' => $data['zone_couverture'] ?? null,
                ]),
                ROLE_COMMERCIAL => Commercial::firstOrCreate(['user_id' => $user->id], [
                    'type_commercial' => TYPE_COMMERCIAL_HUMAIN,
                    'categorie_commercial' => $data['categorie_commercial'],
                    'nom_entreprise' => $data['nom_entreprise'] ?? null,
                    'localisation' => $data['localisation'] ?? null,
                ]),
                ROLE_PARTENAIRE => Partenaire::firstOrCreate(['user_id' => $user->id], [
                    'nom_boutique' => $data['nom_boutique'],
                    'adresse_boutique' => $data['adresse_boutique'] ?? null,
                    'remise_defaut' => $data['remise_defaut'] ?? 0,
                ])->localites()->sync($data['localite_ids']),
                ROLE_REVENDEUR => null,
                ROLE_RECRUTEUR => Recruteur::firstOrCreate(['user_id' => $user->id], ['ville' => $data['ville'] ?? null]),
            };

            $user->assignRole($data['type_utilisateur']);

            return $user;
        });

        return $this->success($user, status: 201);
    }

    /**
     * Identité de base (nom/prénom/email/téléphone) — commune à tous les
     * rôles. Les champs "métier" (nom_entreprise, type_vehicule…) se modifient
     * via l'endpoint dédié à chaque rôle (FournisseurController::modifierProfilAdmin(),
     * LivreurController::modifierProfil(), CoordinateurController::modifierProfil()).
     */
    public function modifier(Request $request, User $utilisateur): JsonResponse
    {
        $data = $request->validate([
            'nom' => ['sometimes', 'string', 'max:100'],
            'prenom' => ['nullable', 'string', 'max:100'],
            // Nullable : les comptes créés avec leur seul numéro (Technicien,
            // Partenaire, Commercial) n'ont pas d'e-mail.
            'email' => ['sometimes', 'nullable', 'email', Rule::unique('users', 'email')->ignore($utilisateur->id)->where('type_utilisateur', $utilisateur->type_utilisateur)],
            'telephone' => ['nullable', 'string', 'max:30'],
            // Recruteur uniquement : ville d'activité (profil Recruteur).
            'ville' => ['sometimes', 'nullable', 'string', 'max:100'],
        ]);

        // Le téléphone est l'identifiant de connexion de ces rôles : pas de doublon dans un même rôle.
        if (in_array($utilisateur->type_utilisateur, [ROLE_REVENDEUR, ROLE_RECRUTEUR], true) && array_key_exists('telephone', $data)) {
            abort_if(blank($data['telephone']), 422, 'Le numéro de téléphone est obligatoire pour ce compte.');
            $data['telephone'] = normaliser_telephone($data['telephone']);
            abort_if(
                User::where('telephone', $data['telephone'])->where('type_utilisateur', $utilisateur->type_utilisateur)
                    ->where('id', '!=', $utilisateur->id)->where('statut_compte', '!=', STATUT_COMPTE_SUPPRIME)->exists(),
                422,
                'Ce numéro est déjà utilisé par un autre compte de ce rôle.'
            );
        }

        if ($utilisateur->type_utilisateur === ROLE_RECRUTEUR && array_key_exists('ville', $data)) {
            Recruteur::updateOrCreate(['user_id' => $utilisateur->id], ['ville' => $data['ville']]);
        }
        unset($data['ville']);

        $utilisateur->update($data);

        return $this->success($utilisateur->fresh());
    }

    /**
     * "Déconnecter" — ferme toutes les sessions ouvertes de l'utilisateur sans
     * toucher à son compte : il devra se reconnecter (code WhatsApp). Le
     * Commercial n'a pas de bouton de déconnexion dans son app, seul l'Admin
     * peut le déconnecter.
     */
    public function deconnecter(Request $request, User $utilisateur): JsonResponse
    {
        abort_if($utilisateur->id === $request->user()->id, 422, 'Vous ne pouvez pas vous déconnecter vous-même ici.');

        $sessions = $utilisateur->tokens()->delete();

        return $this->success(['sessions_fermees' => $sessions]);
    }

    public function changerStatut(Request $request, User $utilisateur): JsonResponse
    {
        abort_if($utilisateur->id === $request->user()->id, 422, 'Vous ne pouvez pas modifier votre propre statut.');

        // "Supprimé" est un palier définitif : une fois atteint, aucun retour
        // en arrière via cette route (ni réactivation, ni simple suspension).
        // Les données liées (commandes, garanties…) ne sont jamais touchées.
        abort_if(
            $utilisateur->statut_compte === STATUT_COMPTE_SUPPRIME,
            422,
            'Ce compte est supprimé, son statut ne peut plus être modifié.'
        );

        $data = $request->validate([
            'statut_compte' => ['required', Rule::in([
                STATUT_COMPTE_ACTIF, STATUT_COMPTE_SUSPENDU, STATUT_COMPTE_DESACTIVE, STATUT_COMPTE_SUPPRIME,
            ])],
        ]);

        $utilisateur->update($data);

        // Revoque toutes les sessions actives si le compte est suspendu/désactivé.
        if ($data['statut_compte'] !== STATUT_COMPTE_ACTIF) {
            $utilisateur->tokens()->delete();
        }

        return $this->success($utilisateur->fresh());
    }
}
