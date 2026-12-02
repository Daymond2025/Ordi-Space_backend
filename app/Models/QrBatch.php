<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/** Lot d'affiches QR généré depuis un modèle (ZIP téléchargeable). */
class QrBatch extends Model
{
    protected $fillable = ['template_id', 'quantity', 'prefix', 'status', 'zip_path', 'generated_count', 'error_message'];

    protected $casts = [
        'quantity' => 'integer',
        'generated_count' => 'integer',
    ];

    public function template(): BelongsTo
    {
        return $this->belongsTo(QrTemplate::class, 'template_id');
    }

    public function qrCodes(): HasMany
    {
        return $this->hasMany(QrCode::class, 'batch_id');
    }

    public function zipUrl(): ?string
    {
        return $this->zip_path ? Storage::disk(QR_STOCKAGE_DISQUE)->url($this->zip_path) : null;
    }

    public function progressPercent(): int
    {
        return $this->quantity > 0 ? (int) round(($this->generated_count / $this->quantity) * 100) : 0;
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'template_id' => $this->template_id,
            'template' => $this->relationLoaded('template') && $this->template ? $this->template->toApi() : null,
            'quantity' => $this->quantity,
            'prefix' => $this->prefix,
            'status' => $this->status,
            'generated_count' => $this->generated_count,
            'zip_path' => $this->zip_path,
            'zip_url' => $this->zipUrl(),
            'error_message' => $this->error_message,
            'progress_percent' => $this->progressPercent(),
            'created_at' => $this->created_at?->format('d/m/Y H:i'),
        ];
    }
}
