<?php

namespace App\Support;

use App\Models\Bottle;
use App\Models\Media;
use GdImage;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Photo saisie à la main par Lionel (sous-lot 1b-B).
 *
 * - L'original reste PRIVÉ (kind `original`), ré-encodé : toutes les métadonnées
 *   (EXIF, GPS) disparaissent, l'orientation est appliquée.
 * - L'image publiable (kind `harmonized`) est un cadrage 4:5 sur fond anthracite,
 *   sans retouche du contenu (`processing_method = none`), en trois tailles.
 * - Une nouvelle photo remplace la précédente (fichiers compris).
 * L'harmonisation par IA arrive au lot 2.
 */
final class BottlePhoto
{
    public const ALLOWED = ['image/jpeg', 'image/png', 'image/webp'];

    public const MAX_PIXELS = 40_000_000;

    public const SIZES = ['master' => [1600, 2000], 'detail' => [800, 1000], 'thumb' => [400, 500]];

    public static function store(Bottle $bottle, UploadedFile $file): Media
    {
        return self::storeFile($bottle, $file->getRealPath());
    }

    public static function storeFile(Bottle $bottle, string $file): Media
    {
        $image = self::decode($file);

        $old = $bottle->media()->where(fn ($q) => $q->whereIn('kind', ['original', 'harmonized'])->orWhere('is_reference', true))->get();
        $written = [];

        try {
            $primary = DB::transaction(function () use ($bottle, $image, $old, &$written) {
                $original = self::save($bottle, $image, 'original', 'master', guest: false, quality: 92, written: $written);
                $primary = null;
                foreach (self::SIZES as $variant => [$cw, $ch]) {
                    $framed = self::frame($image, $cw, $ch);
                    $m = self::save($bottle, $framed, 'harmonized', $variant, guest: true, quality: 86, written: $written, derivedFrom: $original);
                    $primary ??= $m;
                }
                foreach ($old as $m) {
                    $m->delete();
                }

                return $primary;
            });
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }

        // L'ancienne photo n'est effacée du disque qu'une fois la nouvelle validée (commit
        // DÉFINITIF, transaction englobante comprise) : un échec la laisse intacte.
        $oldPaths = $old->pluck('path')->all();
        if ($oldPaths) {
            DB::afterCommit(fn () => Storage::disk('local')->delete($oldPaths));
        }

        return $primary;
    }

    /** Contre-étiquette gardée en privé comme preuve (décision 0105) : jamais publiée ; une nouvelle remplace la précédente. */
    public static function storeBack(Bottle $bottle, string $file): Media
    {
        $image = self::decode($file);
        $old = $bottle->media()->where('kind', 'back_label')->get();
        $written = [];
        try {
            $media = self::save($bottle, $image, 'back_label', 'master', guest: false, quality: 88, written: $written);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($written);
            throw $e;
        }
        Media::query()->whereIn('id', $old->pluck('id'))->delete();
        Storage::disk('local')->delete($old->pluck('path')->all());

        return $media;
    }

    /**
     * Correction manuelle du cadrage (mandat ergonomie du 27.12) : l'image publiable est recalculée à
     * partir de l'original PRIVÉ, qui n'est jamais modifié. Rotation par quart de tour et zone
     * retenue (fractions de l'original tourné), puis cadrage 4:5 « contain » : rien n'est déformé et
     * la zone garde ses proportions. Seule la photo publiable issue de l'original est remplacée ; un
     * visuel détouré ou importé n'est pas concerné (son cadrage suit la bouteille détourée).
     *
     * @param  array{rotate: int, crop: array{x: float, y: float, w: float, h: float}}  $framing
     */
    public static function reframe(Bottle $bottle, array $framing): Media
    {
        $original = $bottle->media()->where('kind', 'original')->latest('id')->first();
        $old = $original ? $bottle->media()->where('kind', 'harmonized')->where('derived_from_id', $original->id)
            ->where('processing_method', 'none')->get() : collect();
        // Groupe ACTIF (principal, celui de la carte) : il doit être issu directement de l'original. Des dérivés bruts
        // restés en base après l'approbation d'un détourage ou d'un visuel importé ne sont jamais recadrés (revue 1/2).
        $active = $bottle->media()->where('kind', 'harmonized')->where('is_primary', true)->get();
        $direct = $active->isNotEmpty() && $active->every(fn (Media $m) => $original && $m->derived_from_id === $original->id && $m->processing_method === 'none');
        if (! $original || $old->isEmpty() || ! $direct || ! Storage::disk('local')->exists($original->path)) {
            throw new RuntimeException('Aucune photo d’origine à recadrer : le visuel actuel est détouré ou importé, son cadrage suit la bouteille.');
        }
        $image = self::decode(Storage::disk('local')->path($original->path));
        if ($framing['rotate'] !== 0) {
            $image = imagerotate($image, -$framing['rotate'], 0) ?: throw new RuntimeException('Rotation impossible.');
        }
        ['x' => $x, 'y' => $y, 'w' => $w, 'h' => $h] = $framing['crop'];
        $iw = imagesx($image);
        $ih = imagesy($image);
        $rect = ['x' => (int) round($x * $iw), 'y' => (int) round($y * $ih), 'width' => max(1, (int) round($w * $iw)), 'height' => max(1, (int) round($h * $ih))];
        $rect['width'] = min($rect['width'], $iw - $rect['x']);
        $rect['height'] = min($rect['height'], $ih - $rect['y']);
        $image = imagecrop($image, $rect) ?: throw new RuntimeException('Cadrage impossible.');

        $guest = (bool) $active->first()->guest_visible;
        $primary = true;
        $written = [];
        try {
            $first = DB::transaction(function () use ($bottle, $image, $original, $old, $framing, $guest, $primary, &$written) {
                $first = null;
                foreach ($old as $m) {
                    $m->delete();
                }
                foreach (self::SIZES as $variant => [$cw, $ch]) {
                    $m = self::save($bottle, self::frame($image, $cw, $ch), 'harmonized', $variant, guest: $guest, quality: 86, written: $written, derivedFrom: $original);
                    $m->forceFill(['is_primary' => $primary, 'processing' => ['framing' => $framing]])->save();
                    $first ??= $m;
                }

                return $first;
            });
        } catch (\Throwable $e) {
            foreach ($written as $path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
        $oldPaths = $old->pluck('path')->all();
        DB::afterCommit(fn () => Storage::disk('local')->delete($oldPaths));

        return $first;
    }

    /** Image réduite (côté long ≤ $side) en JPEG sur fond blanc, sans métadonnées, pour un moteur qui la lit. */
    public static function reducedJpeg(string $path, int $side): string
    {
        $src = self::decode($path);
        $scale = min(1, $side / max(imagesx($src), imagesy($src)));
        $w = max(1, (int) round(imagesx($src) * $scale));
        $h = max(1, (int) round(imagesy($src) * $scale));
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        imagedestroy($src);
        ob_start();
        imagejpeg($out, null, 85);
        imagedestroy($out);

        return (string) ob_get_clean();
    }

    /**
     * Lit une image JPEG, PNG ou WebP (type réel vérifié, 40 Mpx au plus), orientation EXIF appliquée.
     * Le décodage par GD abandonne toutes les métadonnées.
     */
    public static function decode(string $path): GdImage
    {
        $mime = self::sniff($path);
        if (! in_array($mime, self::ALLOWED, true)) {
            throw new RuntimeException('Format non pris en charge (JPEG, PNG ou WebP).');
        }
        [$w, $h] = getimagesize($path) ?: [0, 0];
        if ($w < 1 || $h < 1 || $w * $h > self::MAX_PIXELS) {
            throw new RuntimeException('Image illisible ou trop grande.');
        }
        $image = match ($mime) {
            'image/jpeg' => @imagecreatefromjpeg($path),
            'image/png' => @imagecreatefrompng($path),
            'image/webp' => @imagecreatefromwebp($path),
        };
        if (! $image instanceof GdImage) {
            throw new RuntimeException('Image illisible.');
        }

        if ($mime === 'image/jpeg') {
            return self::orient($image, $path);
        }
        // PNG et WebP : le canal alpha est conservé (visuels détourés, décision 0015).
        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        return $image;
    }

    /**
     * Vrai si l'image comporte une transparence réelle (au moins un pixel pas entièrement opaque),
     * relevée sur une grille de 64 × 64 points au plus et sur les quatre coins.
     */
    public static function hasTransparency(GdImage $img): bool
    {
        if (imageistruecolor($img) === false) {
            return imagecolortransparent($img) !== -1;
        }
        $w = imagesx($img);
        $h = imagesy($img);
        $sx = max(1, intdiv($w, 64));
        $sy = max(1, intdiv($h, 64));
        $points = [[0, 0], [$w - 1, 0], [0, $h - 1], [$w - 1, $h - 1]];
        for ($y = 0; $y < $h; $y += $sy) {
            for ($x = 0; $x < $w; $x += $sx) {
                $points[] = [$x, $y];
            }
        }
        foreach ($points as [$x, $y]) {
            if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) > 0) {
                return true;
            }
        }

        return false;
    }

    public static function sniff(string $path): string
    {
        return (string) (new \finfo(FILEINFO_MIME_TYPE))->file($path);
    }

    /**
     * Écriture vérifiée : le disque ne lève pas d'exception en cas d'échec (`throw` à false),
     * d'où le contrôle du retour et de la présence du fichier. Jamais de ligne sans fichier.
     */
    public static function put(string $path, string $bytes): void
    {
        $disk = Storage::disk('local');
        if ($disk->put($path, $bytes) !== true || ! $disk->exists($path) || $disk->size($path) !== strlen($bytes)) {
            $disk->delete($path);
            throw new RuntimeException('Écriture de l’image impossible sur l’hébergement : rien n’a été modifié.');
        }
    }

    /** Encode en WebP (sans métadonnées). */
    public static function webp(GdImage $img, int $quality): string
    {
        imagesavealpha($img, true);
        ob_start();
        imagewebp($img, null, $quality);

        return (string) ob_get_clean();
    }

    /** @param  list<string>  $written */
    private static function save(Bottle $bottle, GdImage $img, string $kind, string $variant, bool $guest, int $quality, array &$written, ?Media $derivedFrom = null): Media
    {
        $bytes = self::webp($img, $quality);
        $uuid = (string) Str::uuid7();
        $path = "media/{$bottle->uuid}/{$uuid}.webp";
        self::put($path, $bytes);
        $written[] = $path;

        return Media::query()->create([
            'uuid' => $uuid, 'bottle_id' => $bottle->id, 'kind' => $kind, 'variant' => $variant,
            'path' => $path, 'mime' => 'image/webp', 'width' => imagesx($img), 'height' => imagesy($img),
            'has_alpha' => self::hasTransparency($img),
            'sha256' => hash('sha256', $bytes), 'guest_visible' => $guest, 'is_primary' => $kind === 'harmonized',
            'origin' => $kind === 'harmonized' ? 'derived' : 'owner_photo',
            'processing_method' => $kind === 'harmonized' ? 'none' : null,
            'derived_from_id' => $derivedFrom?->id, 'rights_holder' => 'Lionel',
        ]);
    }

    /**
     * Cadrage 4:5 « contain » : rien n'est coupé ni déformé. Fond anthracite pour une photo opaque ;
     * fond transparent conservé pour un visuel détouré (le halo est apporté par l'interface).
     */
    public static function frame(GdImage $src, int $cw, int $ch, float $fill = 0.9): GdImage
    {
        $canvas = imagecreatetruecolor($cw, $ch);
        if (self::hasTransparency($src)) {
            // Marges transparentes retirées : la bouteille détourée occupe la hauteur prévue (rien d'elle n'est coupé).
            $trimmed = imagecrop($src, self::silhouette($src));
            if ($trimmed instanceof GdImage) {
                imagealphablending($trimmed, false);
                imagesavealpha($trimmed, true);
                $src = $trimmed;
            }
            imagealphablending($canvas, false);
            imagesavealpha($canvas, true);
            imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, 0, 0, 0, 127));
        } else {
            imagefill($canvas, 0, 0, imagecolorallocate($canvas, 0x22, 0x21, 0x26));
        }
        $sw = imagesx($src);
        $sh = imagesy($src);
        $scale = min($cw * $fill / $sw, $ch * $fill / $sh);
        $dw = max(1, (int) round($sw * $scale));
        $dh = max(1, (int) round($sh * $scale));
        imagecopyresampled($canvas, $src, intdiv($cw - $dw, 2), intdiv($ch - $dh, 2), 0, 0, $dw, $dh, $sw, $sh);

        return $canvas;
    }

    /**
     * Cadre de la bouteille dans un visuel détouré : du bouchon au pied, sans se laisser élargir par un voile presque
     * transparent ou un point isolé laissé par le masque. Une marge infime évite de rogner un bord adouci.
     *
     * @return array{x: int, y: int, width: int, height: int}
     */
    public static function silhouette(GdImage $img): array
    {
        [$w, $h] = [imagesx($img), imagesy($img)];
        $step = max(1, intdiv(max($w, $h), 800));
        $rows = $cols = [];
        for ($y = 0; $y < $h; $y += $step) {
            for ($x = 0; $x < $w; $x += $step) {
                // 127 = transparent en GD : au moins un quart d'opacité.
                if (((imagecolorat($img, $x, $y) >> 24) & 0x7F) < 96) {
                    $rows[$y] = ($rows[$y] ?? 0) + 1;
                    $cols[$x] = ($cols[$x] ?? 0) + 1;
                }
            }
        }
        $solid = fn (array $counts) => array_keys(array_filter($counts, fn (int $n) => $n >= 3));
        [$ys, $xs] = [$solid($rows), $solid($cols)];
        if ($ys === [] || $xs === []) {
            return ['x' => 0, 'y' => 0, 'width' => $w, 'height' => $h];
        }
        $pad = $step - 1 + (int) ceil(max($w, $h) / 300);
        [$left, $top] = [max(0, min($xs) - $pad), max(0, min($ys) - $pad)];

        return ['x' => $left, 'y' => $top, 'width' => min($w, max($xs) + $pad + 1) - $left, 'height' => min($h, max($ys) + $pad + 1) - $top];
    }

    private static function orient(GdImage $img, string $path): GdImage
    {
        $exif = @exif_read_data($path);
        $angle = match ((int) ($exif['Orientation'] ?? 1)) {
            3 => 180, 6 => -90, 8 => 90, default => 0,
        };

        return $angle ? (imagerotate($img, $angle, 0) ?: $img) : $img;
    }
}
