<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\Media;
use App\Support\BottlePhoto;
use GdImage;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Visuel détouré proposé par une demande : contrôlé (VisualCheck), cadré 4:5 sur fond
 * transparent en trois tailles, PRIVÉ et en attente (needs_owner_review), rattaché à SA demande
 * (processing.ai_job). Revue, validation et refus ne portent que sur ce groupe : les autres
 * visuels en attente (autre demande, import) sont conservés.
 */
final class VisualProposal
{
    public static function store(AiJob $job, GdImage $image, string $engine): string
    {
        return self::storeGroup($job->bottle, $image, ['engine' => $engine, 'ai_job' => $job->uuid], self::group($job));
    }

    /**
     * Groupe de trois tailles privé et en attente, contrôlé (VisualCheck). Le groupe précédent
     * désigné par $previous (même demande, ou détourage local précédent) est remplacé.
     *
     * @param  array<string, mixed>  $processing
     */
    public static function storeGroup(Bottle $bottle, GdImage $image, array $processing, Builder $previous): string
    {
        if ($issues = VisualCheck::issues($image)) {
            throw ValidationException::withMessages(['visual' => implode(' ', $issues)]);
        }
        $source = hash('sha256', BottlePhoto::webp($image, 92));
        $written = [];
        $oldPaths = [];
        try {
            DB::transaction(function () use ($bottle, $image, $source, $processing, $previous, &$written, &$oldPaths) {
                $old = (clone $previous)->get();
                foreach (BottlePhoto::SIZES as $variant => [$cw, $ch]) {
                    $framed = BottlePhoto::frame($image, $cw, $ch);
                    $bytes = BottlePhoto::webp($framed, 86);
                    $uuid = (string) Str::uuid7();
                    $path = "media/{$bottle->uuid}/{$uuid}.webp";
                    BottlePhoto::put($path, $bytes);
                    $written[] = $path;
                    Media::query()->create([
                        'uuid' => $uuid, 'bottle_id' => $bottle->id, 'kind' => 'harmonized', 'variant' => $variant,
                        'path' => $path, 'mime' => 'image/webp', 'width' => imagesx($framed), 'height' => imagesy($framed),
                        'has_alpha' => true, 'sha256' => hash('sha256', $bytes), 'source_sha256' => $source,
                        'guest_visible' => false, 'is_primary' => false, 'needs_owner_review' => true,
                        'origin' => 'derived', 'processing_method' => 'segmentation_composite',
                        'processing' => $processing,
                    ]);
                }
                $oldPaths = $old->pluck('path')->all();
                Media::query()->whereIn('id', $old->pluck('id'))->delete();
            });
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($written);
            throw $e;
        }
        // Anciens fichiers effacés seulement après le commit DÉFINITIF (transaction englobante comprise).
        self::afterCommitDelete($oldPaths);

        return $source;
    }

    /** Visuels en attente de cette demande uniquement. */
    public static function group(AiJob $job): Builder
    {
        return Media::query()->where('bottle_id', $job->bottle_id)->where('kind', 'harmonized')
            ->where('needs_owner_review', true)->where('processing->ai_job', $job->uuid);
    }

    /**
     * Validation explicite du groupe exact (empreinte de source vue dans la revue) : ses trois
     * tailles deviennent la photo principale de la fiche. La fiche n'est pas publiée pour autant.
     */
    public static function approve(AiJob $job, string $source): void
    {
        self::approveGroup($job->bottle_id, self::group($job), $source);
    }

    /** Le groupe exact (empreinte vue) devient la photo principale ; les autres visuels harmonisés ne le sont plus. */
    public static function approveGroup(int $bottleId, Builder $pending, string $source): void
    {
        DB::transaction(function () use ($bottleId, $pending, $source) {
            $bottle = Bottle::query()->whereKey($bottleId)->lockForUpdate()->firstOrFail();
            $group = (clone $pending)->where('source_sha256', $source)->lockForUpdate()->get();
            if ($group->count() !== count(BottlePhoto::SIZES)) {
                throw ValidationException::withMessages(['visual' => 'Ce visuel n’est plus en attente (revue obsolète) : rechargez la revue.']);
            }
            if (($group->first()->processing['engine'] ?? null) === SimulatedProvider::NAME) {
                ProposalApplier::assertSimulationTarget($bottle);
                $bottle->forceFill(['draft_source' => Bottle::DRAFT_SIMULATION])->save();
            }
            Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->whereNotIn('id', $group->pluck('id'))
                ->update(['is_primary' => false]);
            foreach ($group as $m) {
                $m->forceFill(['guest_visible' => true, 'needs_owner_review' => false, 'is_primary' => true])->save();
            }
        });
    }

    /** Refus du groupe exact : ses fichiers sont effacés après le commit ; le reste est conservé. */
    public static function refuse(AiJob $job, string $source): void
    {
        self::refuseGroup(self::group($job), $source);
    }

    public static function refuseGroup(Builder $pending, string $source): void
    {
        $paths = DB::transaction(function () use ($pending, $source) {
            $group = (clone $pending)->where('source_sha256', $source)->lockForUpdate()->get();
            if ($group->isEmpty()) {
                throw ValidationException::withMessages(['visual' => 'Ce visuel n’est plus en attente (revue obsolète) : rechargez la revue.']);
            }
            Media::query()->whereIn('id', $group->pluck('id'))->delete();

            return $group->pluck('path')->all();
        });
        self::afterCommitDelete($paths);
    }

    /** @param  list<string>|Collection<int, string>  $paths */
    public static function afterCommitDelete(array|Collection $paths): void
    {
        $paths = collect($paths)->values()->all();
        if ($paths) {
            DB::afterCommit(fn () => Storage::disk('local')->delete($paths));
        }
    }
}
