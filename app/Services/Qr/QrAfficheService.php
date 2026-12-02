<?php

namespace App\Services\Qr;

use App\Models\QrTemplate;
use chillerlan\QRCode\Output\QRGdImagePNG;
use chillerlan\QRCode\Output\QROutputInterface;
use chillerlan\QRCode\QRCode as GenerateurQr;
use chillerlan\QRCode\QROptions;
use GdImage;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Fabrication des affiches QR Commerces (reprise de Daymond, qui utilisait
 * simple-qrcode + intervention/image) : QR généré par chillerlan/php-qrcode,
 * composition sur l'image du modèle via GD, texte en DejaVu (police TTF
 * livrée avec dompdf). Les formats prédéfinis sont dessinés aux couleurs
 * Ordi'Space, avec une zone blanche à l'emplacement exact du QR.
 */
class QrAfficheService
{
    /** Clés = valeurs envoyées par l'écran « Templates » de l'Admin. */
    public const FORMATS_PREDEFINIS = [
        'ordispace_original' => ['w' => 800, 'h' => 1067, 'label' => "Affiche Ordi'Space officielle"],
        'a4_portrait' => ['w' => 800, 'h' => 1131, 'label' => 'A4 Portrait'],
        'square_boutique' => ['w' => 800, 'h' => 800, 'label' => 'Carré Boutique'],
        'a5_compact' => ['w' => 566, 'h' => 800, 'label' => 'A5 Compact'],
        'banner_horizontal' => ['w' => 1200, 'h' => 424, 'label' => 'Bannière'],
    ];

    public static function gdDisponible(): bool
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor');
    }

    private function exigerGd(): void
    {
        if (! self::gdDisponible()) {
            throw new RuntimeException("L'extension PHP GD est requise pour générer les affiches QR (activer extension=gd dans php.ini).");
        }
    }

    private function police(bool $gras = true): ?string
    {
        $nom = $gras ? 'DejaVuSans-Bold.ttf' : 'DejaVuSans.ttf';
        $chemin = base_path('vendor/dompdf/dompdf/lib/fonts/'.$nom);
        if (! is_file($chemin)) {
            return null;
        }

        // FreeType (GD) n'ouvre pas un chemin non ASCII sous Windows (ex. « Ordi’Space ») :
        // on utilise alors une copie dans le dossier temporaire.
        if (preg_match('/[^\x20-\x7E]/', $chemin)) {
            $copie = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ordispace-'.$nom;
            if (! is_file($copie) && ! @copy($chemin, $copie)) {
                return null;
            }
            $chemin = $copie;
        }

        return $chemin;
    }

    /** PNG brut d'un QR code carré de $taille pixels. */
    public function imageQr(string $contenu, int $taille): string
    {
        $options = new QROptions([
            'outputType' => QROutputInterface::CUSTOM,
            'outputInterface' => QRGdImagePNG::class,
            'outputBase64' => false,
            'scale' => 10,
            'addQuietzone' => true,
            'quietzoneSize' => 2,
        ]);

        $png = (new GenerateurQr($options))->render($contenu);
        $source = imagecreatefromstring($png);
        $cible = imagecreatetruecolor($taille, $taille);
        imagecopyresampled($cible, $source, 0, 0, 0, 0, $taille, $taille, imagesx($source), imagesy($source));

        ob_start();
        imagepng($cible);
        $resultat = (string) ob_get_clean();

        return $resultat;
    }

    /**
     * Affiche d'un QR : image du modèle + QR (vers l'URL publique) + identifiant
     * centré 4 px sous le QR. Enregistrée en JPEG sur le disque public.
     */
    public function composerAffiche(QrTemplate $modele, string $identifiant, string $url, string $cheminSortie): void
    {
        $this->exigerGd();

        $fond = Storage::disk(QR_STOCKAGE_DISQUE)->get($modele->file_path);
        $affiche = $fond !== null ? @imagecreatefromstring($fond) : false;
        if (! $affiche) {
            throw new RuntimeException("Image du modèle « {$modele->name} » illisible.");
        }

        $qr = imagecreatefromstring($this->imageQr($url, $modele->qr_width));
        imagecopy($affiche, $qr, $modele->qr_x, $modele->qr_y, 0, 0, imagesx($qr), imagesy($qr));

        $xCentre = (int) round($modele->qr_x + $modele->qr_width / 2);
        $y = $modele->qr_y + $modele->qr_height + 4;
        $this->texteCentre($affiche, $identifiant, $xCentre, $y, $modele->font_size, $this->couleurHex($affiche, $modele->text_color));

        ob_start();
        imagejpeg($affiche, null, 85);
        Storage::disk(QR_STOCKAGE_DISQUE)->put($cheminSortie, (string) ob_get_clean());
    }

    /**
     * Image de fond d'un format prédéfini aux couleurs Ordi'Space ; la zone
     * blanche du QR est placée aux coordonnées choisies dans l'Admin.
     * Renvoie le chemin relatif (disque public).
     */
    public function genererFondPredefini(string $format, int $qrX, int $qrY, int $qrW, int $qrH): string
    {
        $this->exigerGd();

        $fmt = self::FORMATS_PREDEFINIS[$format] ?? self::FORMATS_PREDEFINIS['a4_portrait'];
        [$w, $h] = [$fmt['w'], $fmt['h']];
        $img = imagecreatetruecolor($w, $h);

        // Dégradé bleu Ordi'Space (#0077FF → #00BFFF) de haut en bas.
        for ($y = 0; $y < $h; $y++) {
            $r = $y / max(1, $h - 1);
            $c = imagecolorallocate($img, 0, (int) (119 + (191 - 119) * $r), 255);
            imageline($img, 0, $y, $w, $y, $c);
        }

        $blanc = imagecolorallocate($img, 255, 255, 255);
        $encre = imagecolorallocate($img, 13, 27, 52);
        $bleu = imagecolorallocate($img, 0, 119, 255);
        $voile = imagecolorallocatealpha($img, 255, 255, 255, 100);

        $paysage = $w > $h;
        $echelle = min($w, $h) / 800;

        // Bandeau de marque.
        $bandeau = (int) ($paysage ? $h * 0.2 : $h * 0.11);
        imagefilledrectangle($img, 0, 0, $w, $bandeau, $encre);
        $this->texteCentre($img, "ORDI'SPACE", (int) ($w / 2), (int) ($bandeau * 0.22), (int) max(18, 40 * $echelle), $blanc);

        // Accroche.
        $accroche = $paysage ? 'Scannez · Commandez · Faites-vous livrer' : 'Scannez & commandez';
        $yAccroche = $bandeau + (int) (24 * $echelle);
        if (! $paysage && $yAccroche + 60 * $echelle < $qrY - 20) {
            $this->texteCentre($img, $accroche, (int) ($w / 2), $yAccroche, (int) max(16, 38 * $echelle), $blanc);
            $this->texteCentre($img, 'Ordinateurs, téléphones et accessoires livrés chez vous', (int) ($w / 2), $yAccroche + (int) (60 * $echelle), (int) max(11, 18 * $echelle), $blanc);
        }

        // Carte blanche derrière le QR (+ marge pour l'identifiant imprimé dessous).
        $marge = (int) max(12, 20 * $echelle);
        imagefilledrectangle($img, $qrX - $marge + 6, $qrY - $marge + 6, $qrX + $qrW + $marge + 6, $qrY + $qrH + $marge * 3 + 6, $voile);
        imagefilledrectangle($img, $qrX - $marge, $qrY - $marge, $qrX + $qrW + $marge, $qrY + $qrH + $marge * 3, $blanc);

        // Pied de page.
        $pied = (int) ($paysage ? $h * 0.16 : $h * 0.08);
        imagefilledrectangle($img, 0, $h - $pied, $w, $h, $encre);
        $this->texteCentre($img, 'Commerce partenaire Ordi’Space', (int) ($w / 2), $h - $pied + (int) ($pied * 0.28), (int) max(11, 20 * $echelle), $blanc);

        // Liseré.
        imagesetthickness($img, 4);
        imagerectangle($img, 2, 2, $w - 3, $h - 3, $bleu);

        Storage::disk(QR_STOCKAGE_DISQUE)->makeDirectory('qr_templates');
        $chemin = 'qr_templates/preset_'.$format.'_'.now()->format('YmdHis').'.png';
        ob_start();
        imagepng($img, null, 6);
        Storage::disk(QR_STOCKAGE_DISQUE)->put($chemin, (string) ob_get_clean());

        return $chemin;
    }

    /** Texte centré horizontalement sur $xCentre, haut du texte en $y. */
    private function texteCentre(GdImage $img, string $texte, int $xCentre, int $y, int $taille, int $couleur): void
    {
        $police = $this->police();

        $boite = $police && function_exists('imagettftext') ? @imagettfbbox($taille, 0, $police, $texte) : false;

        if ($boite) {
            $largeur = abs($boite[2] - $boite[0]);
            $hauteur = abs($boite[7] - $boite[1]);
            imagettftext($img, $taille, 0, (int) ($xCentre - $largeur / 2), $y + $hauteur, $couleur, $police, $texte);

            return;
        }

        $texte = iconv('UTF-8', 'ASCII//TRANSLIT', $texte) ?: $texte;
        imagestring($img, 5, (int) ($xCentre - strlen($texte) * imagefontwidth(5) / 2), $y, $texte, $couleur);
    }

    private function couleurHex(GdImage $img, string $hex): int
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0].$hex[0].$hex[1].$hex[1].$hex[2].$hex[2];
        }
        $hex = str_pad(substr($hex, 0, 6), 6, '0');

        return imagecolorallocate($img, hexdec(substr($hex, 0, 2)), hexdec(substr($hex, 2, 2)), hexdec(substr($hex, 4, 2)));
    }
}
