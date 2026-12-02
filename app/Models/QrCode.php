<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Facades\Storage;

/**
 * Un QR imprimé sur une affiche. Cycle : non_configure (vierge) → configure
 * (associé à un commerçant par un Recruteur) → actif (commerce enregistré) ;
 * desactive par l'Admin.
 */
class QrCode extends Model
{
    protected $fillable = [
        'batch_id', 'qr_identifier', 'status', 'client_id', 'recruteur_id',
        'affiliate_link', 'scan_count', 'last_scanned_at',
    ];

    protected $casts = [
        'scan_count' => 'integer',
        'last_scanned_at' => 'datetime',
    ];

    public function batch(): BelongsTo
    {
        return $this->belongsTo(QrBatch::class, 'batch_id');
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(User::class, 'client_id');
    }

    public function recruteur(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recruteur_id');
    }

    public function poster(): HasOne
    {
        return $this->hasOne(QrPoster::class, 'qr_code_id');
    }

    public function commerce(): HasOne
    {
        return $this->hasOne(Commerce::class, 'qr_code_id');
    }

    /** Adresse encodée dans le QR imprimé (redirection publique, voir QrRedirectController). */
    public static function urlPublique(string $qrIdentifier): string
    {
        return url('/qr/'.$qrIdentifier);
    }

    public function getPublicUrl(): string
    {
        return self::urlPublique($this->qr_identifier);
    }

    public function incrementScan(): void
    {
        $this->increment('scan_count');
        $this->update(['last_scanned_at' => now()]);
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'batch_id' => $this->batch_id,
            'qr_identifier' => $this->qr_identifier,
            'status' => $this->status,
            'public_url' => $this->getPublicUrl(),
            'affiliate_link' => $this->affiliate_link,
            'scan_count' => $this->scan_count,
            'last_scanned_at' => $this->last_scanned_at?->format('d/m/Y H:i'),
            'poster_url' => $this->poster ? Storage::disk(QR_STOCKAGE_DISQUE)->url($this->poster->file_path) : null,
            'seller_id' => $this->client_id,
            'seller' => $this->client_id ? Commerce::commercantApi($this->client) : null,
            'agent_id' => $this->recruteur_id,
            'agent' => $this->recruteur ? [
                'id' => $this->recruteur->id,
                'name' => $this->recruteur->nomComplet(),
                'phone' => $this->recruteur->telephone,
            ] : null,
            'commerce' => $this->commerce ? ['id' => $this->commerce->id, 'name' => $this->commerce->name] : null,
            'created_at' => $this->created_at?->format('d/m/Y H:i'),
            'created_at_fr' => $this->created_at?->locale('fr')->isoFormat('D MMMM YYYY'),
        ];
    }
}
