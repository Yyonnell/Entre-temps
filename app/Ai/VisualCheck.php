<?php

namespace App\Ai;

use App\Support\BottlePhoto;
use GdImage;

/**
 * Contrôle automatique d'un visuel détouré proposé (décision 0017, 2b) : fond réellement
 * transparent, bouteille présente et entière (rien de coupé sur les côtés), proportions
 * plausibles. Un visuel douteux est refusé : il faut une nouvelle photo ou un nouveau détourage.
 */
final class VisualCheck
{
    /** @return list<string> problèmes relevés (vide = conforme) */
    public static function issues(GdImage $img): array
    {
        $w = imagesx($img);
        $h = imagesy($img);
        if ($w < 200 || $h < 300) {
            return ['Visuel trop petit (200 × 300 pixels au moins).'];
        }
        if (! BottlePhoto::hasTransparency($img)) {
            return ['Fond non transparent : le visuel doit être détouré.'];
        }
        // Grille d'échantillonnage : part opaque et boîte englobante de la bouteille.
        $step = max(1, intdiv(max($w, $h), 200));
        $opaque = $total = 0;
        $minX = $w;
        $maxX = -1;
        $minY = $h;
        $maxY = -1;
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                $total++;
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) < 64) {
                    $opaque++;
                    $minX = min($minX, $x);
                    $maxX = max($maxX, $x);
                    $minY = min($minY, $y);
                    $maxY = max($maxY, $y);
                }
            }
        }
        $issues = [];
        $share = $total ? $opaque / $total : 0;
        if ($share < 0.04) {
            $issues[] = 'Bouteille absente ou presque entièrement effacée.';
        } elseif ($share > 0.9) {
            $issues[] = 'Détourage douteux : presque rien n’a été retiré.';
        }
        if ($maxX >= 0) {
            if ($minX <= $step || $maxX >= $w - 1 - $step) {
                $issues[] = 'La bouteille touche un bord latéral : elle est peut-être coupée.';
            }
            $bw = $maxX - $minX + 1;
            $bh = $maxY - $minY + 1;
            if ($bh < 1.2 * $bw) {
                $issues[] = 'Proportions inhabituelles pour une bouteille (plus large que haute).';
            }
        }

        return $issues;
    }
}
