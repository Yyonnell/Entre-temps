<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\Media;
use App\Support\BottlePhoto;
use Illuminate\Support\Facades\Storage;

/**
 * Photo source d'une demande : celle que l'API de la tâche sert et à laquelle le masque est appliqué.
 * Original privé de préférence (meilleure lecture de l'étiquette), sinon le visuel publiable validé.
 */
final class TaskPhoto
{
    public static function source(AiJob $job): ?Media
    {
        $media = Media::query()->where('bottle_id', $job->bottle_id)->where('kind', 'original')->latest('id')->first()
            ?? Media::query()->where('bottle_id', $job->bottle_id)->where('kind', 'harmonized')->where('needs_owner_review', false)
                ->orderByRaw("FIELD(variant, 'master', 'detail', 'thumb')")->first();

        return $media && Storage::disk('local')->exists($media->path) ? $media : null;
    }

    /**
     * Photo réduite (côté long ≤ $side) en JPEG sur fond blanc, pour un moteur qui lit l'étiquette ;
     * décodage borné par BottlePhoto. Null sans photo exploitable.
     */
    public static function jpeg(AiJob $job, int $side): ?string
    {
        $media = self::source($job);
        if (! $media) {
            return null;
        }

        return BottlePhoto::reducedJpeg(Storage::disk('local')->path($media->path), $side);
    }

    /** Empreinte des octets servis : le masque doit désigner cette photo précise. */
    public static function sha256(Media $media): string
    {
        return hash_file('sha256', Storage::disk('local')->path($media->path));
    }
}
