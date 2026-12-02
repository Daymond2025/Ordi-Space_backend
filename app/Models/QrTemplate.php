<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;

/**
 * Modèle d'affiche QR : image de fond + position/taille du QR et du texte
 * (identifiant imprimé sous le QR).
 */
class QrTemplate extends Model
{
    protected $fillable = [
        'name', 'file_path', 'qr_x', 'qr_y', 'qr_width', 'qr_height',
        'text_x', 'text_y', 'font_size', 'text_color', 'is_active',
    ];

    protected $casts = [
        'qr_x' => 'integer',
        'qr_y' => 'integer',
        'qr_width' => 'integer',
        'qr_height' => 'integer',
        'text_x' => 'integer',
        'text_y' => 'integer',
        'font_size' => 'integer',
        'is_active' => 'boolean',
    ];

    public function batches(): HasMany
    {
        return $this->hasMany(QrBatch::class, 'template_id');
    }

    public function toApi(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'file_path' => $this->file_path,
            'file_url' => Storage::disk(QR_STOCKAGE_DISQUE)->url($this->file_path),
            'qr_x' => $this->qr_x,
            'qr_y' => $this->qr_y,
            'qr_width' => $this->qr_width,
            'qr_height' => $this->qr_height,
            'text_x' => $this->text_x,
            'text_y' => $this->text_y,
            'font_size' => $this->font_size,
            'text_color' => $this->text_color,
            'is_active' => (bool) $this->is_active,
            'batches_count' => $this->batches_count ?? $this->batches()->count(),
            'created_at' => $this->created_at?->format('d/m/Y H:i'),
            'created_at_fr' => $this->created_at?->locale('fr')->isoFormat('D MMMM YYYY'),
        ];
    }
}
