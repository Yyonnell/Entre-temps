<?php

namespace App\Support;

use App\Ai\MaskComposite;
use App\Ai\VisualProposal;
use App\Cutout\LocalCutout;
use App\Models\Bottle;
use App\Models\PurchaseIdea;
use GdImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Photo personnelle d'une envie (décision 0098) : ré-encodée sans métadonnées, entière, privée. Son détourage est calculé sur
 * l'appareil de l'hôte. Jamais servie hors de la gestion ; une photo remplacée ou une envie retirée efface ses fichiers.
 */
final class WishPhoto
{
    public static function store(PurchaseIdea $idea, string $file, ?GdImage $mask): void
    {
        $photo = BottlePhoto::decode($file);
        $cutout = $mask === null ? null : MaskComposite::compose($photo, $mask, scaled: true);
        $old = self::paths($idea);
        $written = [];
        try {
            $paths = [];
            foreach (['photo_path' => $photo, 'cutout_path' => $cutout] as $column => $image) {
                $paths[$column] = $image === null ? null : "media/envies/{$idea->uuid}/".Str::uuid7().'.webp';
                if ($image !== null) {
                    BottlePhoto::put($paths[$column], BottlePhoto::webp($image, 90));
                    $written[] = $paths[$column];
                }
            }
            DB::transaction(fn () => $idea->update($paths));
        } catch (Throwable $e) {
            Storage::disk('local')->delete($written);
            throw $e;
        }
        VisualProposal::afterCommitDelete($old);
    }

    public static function forget(PurchaseIdea $idea): void
    {
        $old = self::paths($idea);
        $idea->update(['photo_path' => null, 'cutout_path' => null]);
        VisualProposal::afterCommitDelete($old);
    }

    /** @return list<string> */
    public static function paths(PurchaseIdea $idea): array
    {
        return array_values(array_filter([$idea->photo_path, $idea->cutout_path]));
    }

    /** Visuel montré : la bouteille détourée, sinon la photo entière. */
    public static function shown(PurchaseIdea $idea): ?string
    {
        return collect([$idea->cutout_path, $idea->photo_path])->first(fn (?string $p) => $p !== null && Storage::disk('local')->exists($p));
    }

    /** Après achat : la photo et son détourage deviennent ceux de la fiche, qui n'est pas publiée. */
    public static function give(PurchaseIdea $idea, Bottle $bottle): void
    {
        $disk = Storage::disk('local');
        if ($idea->photo_path === null || ! $disk->exists($idea->photo_path)) {
            return;
        }
        BottlePhoto::storeFile($bottle, $disk->path($idea->photo_path));
        if ($idea->cutout_path !== null && $disk->exists($idea->cutout_path)) {
            $original = $bottle->media()->where('kind', 'original')->latest('id')->firstOrFail();
            try {
                $source = VisualProposal::storeGroup($bottle, BottlePhoto::decode($disk->path($idea->cutout_path)), ['engine' => LocalCutout::ENGINE, 'model' => LocalCutout::MODELS[0], 'original' => $original->uuid], LocalCutout::pending($bottle));
                VisualProposal::approveGroup($bottle->id, LocalCutout::pending($bottle), $source);
            } catch (ValidationException) {
                // Détourage refusé par les contrôles de la collection : la photo entière reste.
            }
        }
    }
}
