<?php

namespace App\Ai;

use GdImage;
use Illuminate\Validation\ValidationException;

/**
 * Détourage fidèle (préparation du moteur réel) : le moteur ne fournit qu'un MASQUE, jamais une image.
 * Le serveur compose le visuel à partir de la photo originale : chaque pixel conservé est celui de la
 * photo, seule l'opacité vient du masque. Aucune retouche ni génération n'est donc possible.
 *
 * Masque accepté : mêmes dimensions que la photo servie par l'API ; opacité lue dans le canal alpha
 * s'il est utilisé, sinon dans la luminance (blanc = bouteille, noir = fond).
 */
final class MaskComposite
{
    /** Côté le plus long du visuel composé (taille du visuel principal). */
    public const MAX_SIDE = 2000;

    /** Côté le plus long minimal d'un masque réduit (détourage local, calculé à résolution de travail). */
    public const MIN_SCALED_SIDE = 320;

    /**
     * @param  bool  $scaled  masque réduit accepté s'il garde les proportions de la photo (à 1 % près) ;
     *                        sinon, dimensions exactes exigées.
     */
    public static function compose(GdImage $photo, GdImage $mask, bool $scaled = false): GdImage
    {
        $w = imagesx($photo);
        $h = imagesy($photo);
        $mw = imagesx($mask);
        $mh = imagesy($mask);
        if ($scaled) {
            if (max($mw, $mh) < self::MIN_SCALED_SIDE || max($mw, $mh) > max($w, $h) || abs($mw / $mh - $w / $h) > 0.01 * ($w / $h)) {
                throw ValidationException::withMessages(['masque' => sprintf('Le masque doit garder les proportions de la photo (%d × %d pixels), %d pixels au moins sur le grand côté.', $w, $h, self::MIN_SCALED_SIDE)]);
            }
        } elseif ($mw !== $w || $mh !== $h) {
            throw ValidationException::withMessages(['masque' => sprintf('Le masque doit avoir les dimensions de la photo (%d × %d pixels).', $w, $h)]);
        }
        $scale = min(1, self::MAX_SIDE / max($w, $h));
        $tw = max(1, (int) round($w * $scale));
        $th = max(1, (int) round($h * $scale));
        $src = self::resized($photo, $tw, $th);
        $m = self::resized($mask, $tw, $th);
        $useAlpha = self::usesAlpha($m);

        $out = imagecreatetruecolor($tw, $th);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        for ($y = 0; $y < $th; $y++) {
            for ($x = 0; $x < $tw; $x++) {
                $p = imagecolorat($src, $x, $y);
                $q = imagecolorat($m, $x, $y);
                $maskOpacity = $useAlpha
                    ? 1 - (($q >> 24) & 0x7F) / 127
                    : (0.299 * (($q >> 16) & 0xFF) + 0.587 * (($q >> 8) & 0xFF) + 0.114 * ($q & 0xFF)) / 255;
                $opacity = $maskOpacity * (1 - (($p >> 24) & 0x7F) / 127);
                // Couleur de la photo inchangée ; seule l'opacité change.
                imagesetpixel($out, $x, $y, (127 - (int) round($opacity * 127)) << 24 | ($p & 0xFFFFFF));
            }
        }

        return $out;
    }

    private static function resized(GdImage $img, int $w, int $h): GdImage
    {
        if (imagesx($img) === $w && imagesy($img) === $h) {
            return $img;
        }
        $out = imagecreatetruecolor($w, $h);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagecopyresampled($out, $img, 0, 0, 0, 0, $w, $h, imagesx($img), imagesy($img));

        return $out;
    }

    /** Le canal alpha porte le masque s'il n'est pas uniformément opaque (échantillonnage). */
    private static function usesAlpha(GdImage $img): bool
    {
        $step = max(1, intdiv(max(imagesx($img), imagesy($img)), 200));
        for ($y = 0; $y < imagesy($img); $y += $step) {
            for ($x = 0; $x < imagesx($img); $x += $step) {
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) > 0) {
                    return true;
                }
            }
        }

        return false;
    }
}
