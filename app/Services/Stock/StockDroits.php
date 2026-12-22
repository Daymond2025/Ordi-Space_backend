<?php

namespace App\Services\Stock;

use App\Models\Stock\StockAcces;
use App\Models\User;

/**
 * Qui peut faire quoi dans le module Stock (menu du cahier des écrans, §0).
 *
 * - DG : le super-admin. Voit tout, valide (entrées, déclarations, corrections).
 * - Gestionnaire : saisit les entrées, distribue, transfère, lance les inventaires.
 * - Coordinateur : transferts, sorties, sous-traitance ; jamais les prix d'achat ni les marges.
 * - Responsable de point relais : uniquement son lieu, jamais les prix d'achat.
 *
 * Un admin qui a l'espace « stock » sans rôle attribué est gestionnaire.
 */
class StockDroits
{
    public function __construct(public readonly User $user, public readonly string $role, public readonly ?int $lieuId) {}

    public static function pour(User $user): self
    {
        if ($user->administrateur?->est_super_admin ?? true) {
            return new self($user, StockConst::ROLE_DG, null);
        }

        $acces = StockAcces::where('user_id', $user->id)->first();

        return new self($user, $acces?->role ?? StockConst::ROLE_GESTIONNAIRE, $acces?->lieu_id);
    }

    public function estDG(): bool
    {
        return $this->role === StockConst::ROLE_DG;
    }

    public function estGestionnaire(): bool
    {
        return $this->role === StockConst::ROLE_GESTIONNAIRE;
    }

    public function estResponsableRelais(): bool
    {
        return $this->role === StockConst::ROLE_RESPONSABLE_RELAIS;
    }

    /** Prix d'achat, marge d'entrée, valeur des pertes : DG et gestionnaire seulement. */
    public function voitPrixAchat(): bool
    {
        return $this->estDG() || $this->estGestionnaire();
    }

    /** Marges réelles (Marge par colis, blocs 4-6 des statistiques, carte du tableau de bord). */
    public function voitMarges(): bool
    {
        return $this->estDG();
    }

    /** Limite aux seuls lieux autorisés (responsable de point relais : le sien). */
    public function lieuxLimites(): ?array
    {
        return $this->estResponsableRelais() ? [$this->lieuId ?? 0] : null;
    }

    public function peutAgirSurLieu(?int $lieuId): bool
    {
        $limites = $this->lieuxLimites();

        return $limites === null || in_array((int) $lieuId, $limites, true);
    }

    public function exiger(bool $condition, string $message = 'Action non autorisée pour votre rôle dans le stock.'): void
    {
        abort_unless($condition, 403, $message);
    }

    /** Rôles autorisés à voir une page du menu Stock. */
    public function peutVoir(string $page): bool
    {
        $r = $this->role;

        return match ($page) {
            'tableau_de_bord', 'sous_traitance' => $r !== StockConst::ROLE_RESPONSABLE_RELAIS,
            'produits', 'transferts', 'sorties', 'declarations' => true,
            'entrees' => in_array($r, [StockConst::ROLE_DG, StockConst::ROLE_GESTIONNAIRE], true),
            'statistiques' => in_array($r, [StockConst::ROLE_DG, StockConst::ROLE_COORDINATEUR], true),
            'marges', 'journal', 'parametres' => $this->estDG(),
            default => false,
        };
    }

    public function versTableau(): array
    {
        return [
            'role' => $this->role,
            'lieu_id' => $this->lieuId,
            'voit_prix_achat' => $this->voitPrixAchat(),
            'voit_marges' => $this->voitMarges(),
            'pages' => collect(['tableau_de_bord', 'produits', 'entrees', 'transferts', 'sorties', 'sous_traitance', 'declarations', 'marges', 'statistiques', 'journal', 'parametres'])
                ->filter(fn ($p) => $this->peutVoir($p))->values(),
        ];
    }
}
