<?php

namespace App\Merchant;

use App\Support\BottlePhoto;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Photo de l'offre exacte, publiée par le marchand (décision 0093), pour les hôtes dans « Conseils d'achat » seulement. L'adresse
 * reste sur le serveur : l'écran ne reçoit qu'un jeton. La copie est réduite, sans métadonnées, effacée après 24 heures, jamais
 * reprise dans la collection ni montrée aux invités. Usage accepté par Lionel le 31.12.2026 ; un réglage figé permet de le refermer.
 */
class MerchantImage
{
    public const HOURS = 24;

    private const DIR = 'offre-images';

    private const SIDE = 480;

    public function __construct(private PublicFetch $fetch) {}

    /** Adresse interne de la photo ; null si l'usage est fermé ou si la page n'en publie pas. */
    public static function token(?string $image): ?string
    {
        if ($image === null || config('entretemps.advice.merchant_images') !== true) {
            return null;
        }
        // La même photo garde le même jeton : elle n'est pas redemandée au marchand.
        $token = Cache::remember('offre-image-jeton:'.hash('sha256', $image), now()->addHours(self::HOURS - 1), fn () => Str::random(40));
        Cache::put('offre-image:'.$token, $image, now()->addHours(self::HOURS));

        return '/gestion/api/conseils/offre/image/'.$token;
    }

    /** Copie réduite ; null si la photo est refusée, illisible ou expirée. */
    public function bytes(string $token): ?string
    {
        $url = config('entretemps.advice.merchant_images') === true ? Cache::get('offre-image:'.$token) : null;
        if (! is_string($url)) {
            return null;
        }
        $path = self::DIR.'/'.hash('sha256', $token).'.webp';
        $disk = Storage::disk('local');
        if ($disk->exists($path)) {
            // L'âge de la copie compte, pas celui du jeton, que chaque relecture de l'offre prolonge.
            if ($disk->lastModified($path) > now()->subHours(self::HOURS)->getTimestamp()) {
                return $disk->get($path);
            }
            $disk->delete($path);
        }
        // Un refus n'est pas redemandé à chaque affichage.
        if (Cache::has('offre-image-refus:'.$token)) {
            return null;
        }
        self::prune();
        $file = (string) tempnam(sys_get_temp_dir(), 'offre');
        try {
            file_put_contents($file, $this->fetch->image($url));
            $src = BottlePhoto::decode($file);
            $scale = min(1, self::SIDE / max(imagesx($src), imagesy($src)));
            $small = imagescale($src, max(1, (int) round(imagesx($src) * $scale)), max(1, (int) round(imagesy($src) * $scale)));
            $bytes = $small === false ? '' : BottlePhoto::webp($small, 82);
            BottlePhoto::put($path, $bytes);

            return $bytes;
        } catch (OfferUnreadable|RuntimeException) {
            Cache::put('offre-image-refus:'.$token, true, now()->addHour());

            return null;
        } finally {
            @unlink($file);
        }
    }

    /** Passe chaque heure, avec une heure d'avance : aucune copie ne reste au-delà de 24 heures. */
    public static function prune(): int
    {
        $disk = Storage::disk('local');
        $old = array_filter($disk->files(self::DIR), fn (string $f) => $disk->lastModified($f) <= now()->subHours(self::HOURS - 1)->getTimestamp());
        $disk->delete(array_values($old));

        return count($old);
    }
}
