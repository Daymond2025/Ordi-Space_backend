<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Fichier image de l'affiche générée pour un QR. */
class QrPoster extends Model
{
    protected $fillable = ['qr_code_id', 'file_path'];

    public function qrCode(): BelongsTo
    {
        return $this->belongsTo(QrCode::class, 'qr_code_id');
    }
}
