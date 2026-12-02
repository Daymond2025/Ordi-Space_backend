<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Commerce recruté par un Recruteur : rattaché au compte client Ordi'Space du
 * commerçant (code de parrainage) et à l'affiche QR posée dans la boutique.
 */
class Commerce extends Model
{
    protected $fillable = [
        'recruteur_id', 'qr_code_id', 'client_id', 'name', 'manager_name', 'phone',
        'activity', 'status', 'scan_count', 'latitude', 'longitude',
    ];

    protected $casts = [
        'scan_count' => 'integer',
        'latitude' => 'float',
        'longitude' => 'float',
    ];

    public function recruteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recruteur_id');
    }

    public function qrCode(): BelongsTo
    {
        return $this->belongsTo(QrCode::class, 'qr_code_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function photos(): HasMany
    {
        return $this->hasMany(CommercePhoto::class, 'commerce_id');
    }

    /**
     * Le commerçant (compte client) au format attendu par les écrans repris
     * de Daymond (« seller ») — nom_boutique = son code de parrainage.
     */
    public static function commercantApi(?User $client): ?array
    {
        if (! $client) {
            return null;
        }

        return [
            'id' => $client->id,
            'first_name' => $client->prenom ?? '',
            'last_name' => $client->nom,
            'nom_boutique' => $client->client?->code_parrainage,
        ];
    }

    /** Même forme que CommerceResource côté Daymond (seller → commerçant client). */
    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'agent_id' => $this->recruteur_id,
            'qr_code_id' => $this->qr_code_id,
            'seller_id' => $this->client_id,
            'name' => $this->name,
            'manager_name' => $this->manager_name,
            'phone' => $this->phone,
            'activity' => $this->activity,
            'status' => $this->status,
            'scan_count' => $this->scan_count ?? 0,
            'qr_code' => $this->relationLoaded('qrCode') && $this->qrCode ? [
                'id' => $this->qrCode->id,
                'qr_identifier' => $this->qrCode->qr_identifier,
                'scan_count' => $this->qrCode->scan_count,
            ] : null,
            'agent' => $this->relationLoaded('recruteur') && $this->recruteur ? [
                'id' => $this->recruteur->id,
                'name' => $this->recruteur->nomComplet(),
                'phone' => $this->recruteur->telephone,
            ] : null,
            'seller' => $this->relationLoaded('client') ? self::commercantApi($this->client) : null,
            'photos' => $this->relationLoaded('photos') ? $this->photos->map(fn (CommercePhoto $p) => [
                'id' => $p->id,
                'type' => $p->type,
                'file_path' => $p->file_path,
                'url' => Storage::disk(QR_STOCKAGE_DISQUE)->url($p->file_path),
            ])->values() : [],
            'latitude' => $this->latitude,
            'longitude' => $this->longitude,
            'created_at' => $this->created_at?->format('d/m/Y H:i'),
            'created_at_fr' => $this->created_at?->locale('fr')->isoFormat('D MMMM YYYY'),
        ];
    }
}
