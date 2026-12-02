<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class RecruteurWalletTransaction extends Model
{
    protected $fillable = ['recruteur_wallet_id', 'type', 'amount', 'description', 'week_ref', 'status'];

    protected $casts = ['amount' => 'integer'];

    public function wallet(): BelongsTo
    {
        return $this->belongsTo(RecruteurWallet::class, 'recruteur_wallet_id');
    }
}
