<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\Media;
use App\Support\BottlePhoto;
use GdImage;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Visuel détouré proposé pour la fiche d'une demande : contrôlé (VisualCheck), cadré 4:5 sur
 * fond transparent en trois tailles, PRIVÉ et en attente de validation (needs_owner_review),
 * jamais principal ni visible des invités tant que Lionel ne l'a pas validé.
 */
final class VisualProposal
{
    public static function store(AiJob $job, GdImage $image, string $engine): string
    {
        if ($issues = VisualCheck::issues($image)) {
            throw ValidationException::withMessages(['visual' => implode(' ', $issues)]);
        }
        $bottle = $job->bottle;
        $source = hash('sha256', BottlePhoto::webp($image, 92));
        $written = [];
        $oldPaths = [];
        try {
            DB::transaction(function () use ($bottle, $image, $source, $engine, $job, &$written, &$oldPaths) {
                // Une nouvelle proposition remplace la précédente encore en attente.
                $old = $bottle->media()->where('kind', 'harmonized')->where('needs_owner_review', true)->get();
                foreach (BottlePhoto::SIZES as $variant => [$cw, $ch]) {
                    $framed = BottlePhoto::frame($image, $cw, $ch);
                    $bytes = BottlePhoto::webp($framed, 86);
                    $uuid = (string) Str::uuid7();
                    $path = "media/{$bottle->uuid}/{$uuid}.webp";
                    Storage::disk('local')->put($path, $bytes);
                    $written[] = $path;
                    Media::query()->create([
                        'uuid' => $uuid, 'bottle_id' => $bottle->id, 'kind' => 'harmonized', 'variant' => $variant,
                        'path' => $path, 'mime' => 'image/webp', 'width' => imagesx($framed), 'height' => imagesy($framed),
                        'has_alpha' => true, 'sha256' => hash('sha256', $bytes), 'source_sha256' => $source,
                        'guest_visible' => false, 'is_primary' => false, 'needs_owner_review' => true,
                        'origin' => 'derived', 'processing_method' => 'segmentation_composite',
                        'processing' => ['engine' => $engine, 'ai_job' => $job->uuid],
                    ]);
                }
                $oldPaths = $old->pluck('path')->all();
                $bottle->media()->whereIn('id', $old->pluck('id'))->delete();
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($written);
            throw $e;
        }
        // Fichiers de l'ancienne proposition effacés seulement après le commit.
        Storage::disk('local')->delete($oldPaths);

        return $source;
    }
}
