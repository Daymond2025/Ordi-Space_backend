<?php

namespace App\Jobs;

use App\Models\QrBatch;
use App\Models\QrCode;
use App\Models\QrPoster;
use App\Services\Qr\QrAfficheService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;
use ZipArchive;

/**
 * Génère les affiches QR d'un lot (asynchrone) : un QR « QR-<PRÉFIXE>-000123 »
 * par affiche, pointant vers /qr/{identifiant}, puis un ZIP de toutes les
 * affiches. Le lot passe pending → processing → done | failed.
 */
class GenererLotQrJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;

    public int $tries = 1;

    public function __construct(public int $batchId) {}

    public function handle(QrAfficheService $affiches): void
    {
        ini_set('memory_limit', '512M');
        // Exécuté après la réponse HTTP (voir QrCommercesController::creerLot) : pas de coupure à 30 s.
        @set_time_limit(0);
        ignore_user_abort(true);

        $batch = QrBatch::with('template')->find($this->batchId);
        if (! $batch || $batch->status !== 'pending') {
            return;
        }

        $batch->update(['status' => 'processing']);

        try {
            $dossier = "qr_posters/batch_{$batch->id}";
            Storage::disk(QR_STOCKAGE_DISQUE)->makeDirectory($dossier);
            $dernier = $this->dernierNumero($batch->prefix);

            for ($i = 1; $i <= $batch->quantity; $i++) {
                $identifiant = "QR-{$batch->prefix}-".str_pad((string) ($dernier + $i), 6, '0', STR_PAD_LEFT);
                $chemin = "{$dossier}/{$identifiant}.jpg";

                $affiches->composerAffiche($batch->template, $identifiant, QrCode::urlPublique($identifiant), $chemin);

                $qrCode = QrCode::create([
                    'batch_id' => $batch->id,
                    'qr_identifier' => $identifiant,
                    'status' => QR_STATUS_NON_CONFIGURE,
                ]);
                QrPoster::create(['qr_code_id' => $qrCode->id, 'file_path' => $chemin]);

                $batch->increment('generated_count');
            }

            $zip = "qr_exports/batch_{$batch->id}.zip";
            Storage::disk(QR_STOCKAGE_DISQUE)->makeDirectory('qr_exports');
            $this->creerZip($dossier, Storage::disk(QR_STOCKAGE_DISQUE)->path($zip));

            $batch->update(['status' => 'done', 'zip_path' => $zip]);
        } catch (Throwable $e) {
            $batch->update(['status' => 'failed', 'error_message' => $e->getMessage()]);
            Log::error("GenererLotQrJob lot #{$batch->id} : ".$e->getMessage());
        }
    }

    /** Plus grand numéro déjà attribué pour ce préfixe (calculé en PHP : portable MySQL/sqlite). */
    private function dernierNumero(string $prefixe): int
    {
        return (int) QrCode::where('qr_identifier', 'like', "QR-{$prefixe}-%")
            ->pluck('qr_identifier')
            ->map(fn (string $id) => (int) substr($id, strrpos($id, '-') + 1))
            ->max();
    }

    private function creerZip(string $dossier, string $cheminZip): void
    {
        $zip = new ZipArchive;
        $zip->open($cheminZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        foreach (Storage::disk(QR_STOCKAGE_DISQUE)->files($dossier) as $fichier) {
            $zip->addFile(Storage::disk(QR_STOCKAGE_DISQUE)->path($fichier), basename($fichier));
        }
        $zip->close();
    }
}
