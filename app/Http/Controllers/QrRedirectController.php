<?php

namespace App\Http\Controllers;

use App\Models\QrCode;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Adresse imprimée sur l'affiche QR d'un commerce (GET /qr/{identifiant}) :
 * redirige vers la plateforme client Ordi'Space, avec le code de parrainage
 * du commerçant quand le QR lui est associé. Un QR actif compte ses scans.
 *
 *  - inconnu / désactivé / non configuré → plateforme client (sans parrain)
 *  - configuré / actif                   → plateforme client ?parrain=CODE
 */
class QrRedirectController extends Controller
{
    public function __invoke(string $qrIdentifier): RedirectResponse
    {
        $plateforme = rtrim((string) config('plateformes.client'), '/');

        try {
            $qrCode = QrCode::where('qr_identifier', $qrIdentifier)->first();

            if (! $qrCode || $qrCode->status === QR_STATUS_DESACTIVE
                || $qrCode->status === QR_STATUS_NON_CONFIGURE || ! $qrCode->affiliate_link) {
                return redirect()->away($plateforme);
            }

            if ($qrCode->status === QR_STATUS_ACTIF) {
                $qrCode->incrementScan();
                $qrCode->commerce?->increment('scan_count');
            }

            $code = $qrCode->client?->client?->code_parrainage;

            return redirect()->away($code ? $plateforme.'/?parrain='.rawurlencode($code) : $plateforme);
        } catch (Throwable $e) {
            Log::error('QrRedirectController : '.$e->getMessage());

            return redirect()->away($plateforme);
        }
    }
}
