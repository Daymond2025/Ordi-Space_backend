<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Jeton du connecteur Claude (serveur MCP de l'Admin). Lecture de tout ;
 * actions seulement dans les modules confiés (modules_actions, voir
 * CatalogueActions::MODULES).
 * Le jeton en clair n'est montré qu'une fois, à la création ; seule son
 * empreinte SHA-256 est conservée.
 */
class JetonMcp extends Model
{
    protected $table = 'jetons_mcp';

    protected $fillable = ['user_id', 'nom', 'empreinte', 'fin_du_jeton', 'derniere_utilisation', 'revoque_le', 'modules_actions'];

    protected $hidden = ['empreinte'];

    protected function casts(): array
    {
        return ['derniere_utilisation' => 'datetime', 'revoque_le' => 'datetime', 'modules_actions' => 'array'];
    }

    public const PREFIXE = 'osmcp_';

    /** Drapeau posé par executer_action après une action réussie : la transaction MCP est alors enregistrée. */
    public const ECRITURE_VALIDEE = 'mcp.ecriture_validee';

    /** Jeton de la requête MCP en cours (posé par AuthentifierJetonMcp). */
    public static function courant(): ?self
    {
        return app()->bound(self::class) ? app(self::class) : null;
    }

    /** @return list<string> modules dans lesquels Claude peut agir */
    public function modulesActions(): array
    {
        return array_values(array_intersect($this->modules_actions ?? [], array_keys(\App\Mcp\Support\CatalogueActions::MODULES)));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function empreinte(string $jeton): string
    {
        return hash('sha256', $jeton);
    }

    /**
     * Crée un jeton pour cet administrateur.
     *
     * @return array{0: self, 1: string} le modèle et le jeton en clair (à montrer une seule fois)
     */
    public static function generer(User $user, string $nom, array $modules = []): array
    {
        $jeton = self::PREFIXE.Str::random(48);

        $modele = self::create([
            'user_id' => $user->id,
            'nom' => $nom,
            'empreinte' => self::empreinte($jeton),
            'fin_du_jeton' => substr($jeton, -4),
            'modules_actions' => array_values($modules),
        ]);

        return [$modele, $jeton];
    }

    public function estActif(): bool
    {
        return $this->revoque_le === null;
    }
}
