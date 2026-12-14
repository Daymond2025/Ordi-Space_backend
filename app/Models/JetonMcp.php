<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * Jeton du connecteur Claude (serveur MCP de l'Admin, lecture seule).
 * Le jeton en clair n'est montré qu'une fois, à la création ; seule son
 * empreinte SHA-256 est conservée.
 */
class JetonMcp extends Model
{
    protected $table = 'jetons_mcp';

    protected $fillable = ['user_id', 'nom', 'empreinte', 'fin_du_jeton', 'derniere_utilisation', 'revoque_le'];

    protected $hidden = ['empreinte'];

    protected function casts(): array
    {
        return ['derniere_utilisation' => 'datetime', 'revoque_le' => 'datetime'];
    }

    public const PREFIXE = 'osmcp_';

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
    public static function generer(User $user, string $nom): array
    {
        $jeton = self::PREFIXE.Str::random(48);

        $modele = self::create([
            'user_id' => $user->id,
            'nom' => $nom,
            'empreinte' => self::empreinte($jeton),
            'fin_du_jeton' => substr($jeton, -4),
        ]);

        return [$modele, $jeton];
    }

    public function estActif(): bool
    {
        return $this->revoque_le === null;
    }
}
