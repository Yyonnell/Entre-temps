<?php

namespace App\Cutout;

use App\Ai\MaskComposite;
use App\Ai\VisualProposal;
use App\Models\Bottle;
use App\Models\Media;
use App\Support\BottlePhoto;
use GdImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Détourage automatique local (décision 0029), indépendant de toute IA externe et de l'abonnement Claude :
 * le navigateur de l'administrateur calcule un masque avec un modèle libre (famille rembg, exécuté sur
 * l'appareil) ; le serveur compose le visuel à partir de la photo originale (MaskComposite : pixels de la
 * photo, opacité du masque), le contrôle (VisualCheck) et le garde privé jusqu'à validation explicite.
 */
final class LocalCutout
{
    public const ENGINE = 'detourage_local';

    /** Modèles acceptés (fichiers servis par l'application elle-même, jamais par un service tiers). */
    public const MODELS = ['u2netp'];

    /** Visuels détourés localement encore en attente pour cette fiche. */
    public static function pending(Bottle $bottle): Builder
    {
        return Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')
            ->where('needs_owner_review', true)->where('processing->engine', self::ENGINE);
    }

    /** Photo désignée, si c'est bien l'original actuel de la fiche, ou la photo d'une source choisie (décision 0105), et que l'empreinte correspond. */
    public static function original(Bottle $bottle, string $mediaUuid, string $sha256): Media
    {
        $original = Media::query()->where('bottle_id', $bottle->id)->where('kind', Media::query()->where('bottle_id', $bottle->id)->where('uuid', $mediaUuid)->value('kind') === 'reference' ? 'reference' : 'original')->latest('id')->first();
        if (! $original || $original->uuid !== $mediaUuid || ! Storage::disk('local')->exists($original->path)
            || ! hash_equals(hash_file('sha256', Storage::disk('local')->path($original->path)), $sha256)) {
            throw ValidationException::withMessages(['photo_sha256' => 'La photo de la fiche a changé : rechargez la fiche avant de détourer.']);
        }

        return $original;
    }

    public static function store(Bottle $bottle, Media $original, GdImage $mask, string $model): string
    {
        $photo = BottlePhoto::decode(Storage::disk('local')->path($original->path));
        $visual = MaskComposite::compose($photo, $mask, scaled: true);
        unset($photo);

        return VisualProposal::storeGroup($bottle, $visual, ['engine' => self::ENGINE, 'model' => $model, 'original' => $original->uuid], self::pending($bottle));
    }
}
