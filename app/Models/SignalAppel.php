<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Signal WebRTC d'un appel interne (offre, réponse ou candidat ICE), relayé par le backend. */
class SignalAppel extends Model
{
    protected $table = 'signaux_appel';

    public const UPDATED_AT = null;

    protected $fillable = ['appel_id', 'emetteur_id', 'type', 'contenu'];
}
