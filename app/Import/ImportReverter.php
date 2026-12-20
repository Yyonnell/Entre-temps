<?php

namespace App\Import;

use App\Models\Acquisition;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\ExternalRating;
use App\Models\ImportBatch;
use App\Models\ImportChange;
use App\Models\Media;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\Source;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Annulation d'un import (90 jours) : retire uniquement ce que l'import a écrit.
 * L'historique ultérieur est toujours préservé : une bouteille créée par l'import
 * qui a reçu depuis une évaluation, un achat ou une modification n'est pas
 * supprimée, mais dépubliée et signalée « issue d'un import annulé ».
 * Une valeur modifiée par Lionel après l'import garde sa valeur actuelle.
 */
final class ImportReverter
{
    /**
     * Ce que l'annulation ferait, sans rien modifier (affiché avant confirmation).
     *
     * @return array{remove_bottles: list<string>, keep_bottles: array<string, string>, restore_fields: list<string>, keep_fields: list<string>, remove_rows: int}
     */
    public function preview(ImportBatch $batch): array
    {
        return $this->plan($batch);
    }

    public function revert(ImportBatch $batch): array
    {
        if (! $batch->isRevertible()) {
            throw new RuntimeException('Ce dossier ne peut plus être annulé (délai dépassé, rien d’appliqué ou déjà annulé).');
        }
        $plan = $this->plan($batch);
        $files = [];

        DB::transaction(function () use ($batch, &$files) {
            $changes = $batch->changes()->orderByDesc('id')->get();
            $createdBottles = $changes->where('table_name', 'bottles')->where('kind', 'created')->pluck('row_id')->all();

            foreach ($changes as $c) {
                if ($c->kind === 'updated') {
                    $this->restoreField($c);

                    continue;
                }
                if ($c->table_name === 'bottles') {
                    continue; // traitées ensemble ci-dessous
                }
                $model = $this->model($c->table_name);
                $row = $model?->newQuery()->find($c->row_id);
                if ($row === null) {
                    continue; // déjà supprimé depuis
                }
                // Contenu (sources, médias, avis) d'une bouteille gardée : conservé avec elle ; données privées importées : retirées.
                $private = in_array($c->table_name, ['owner_ratings', 'acquisitions', 'owner_bottle_notes'], true);
                if (in_array($row->getAttribute('bottle_id'), $createdBottles, true) && ! $private) {
                    continue;
                }
                if ($row instanceof Media) {
                    $files[] = $row->path;
                }
                $row->delete();
            }

            foreach ($createdBottles as $id) {
                $bottle = Bottle::query()->find($id);
                if ($bottle === null) {
                    continue;
                }
                if ($this->laterHistory($bottle, $batch)) {
                    $bottle->forceFill(['published_at' => null, 'from_reverted_import' => true])->save();

                    continue;
                }
                $files = array_merge($files, $bottle->media()->pluck('path')->all());
                $bottle->delete();
            }

            $batch->items()->where('status', 'validated')->update(['status' => 'reverted']);
            $batch->update(['status' => 'reverted', 'reverted_at' => now()]);
            AuditLog::record('import.reverted', $batch);
        });
        Storage::disk('local')->delete($files);

        return $plan;
    }

    private function plan(ImportBatch $batch): array
    {
        $changes = $batch->changes()->get();
        $plan = ['remove_bottles' => [], 'keep_bottles' => [], 'restore_fields' => [], 'keep_fields' => [], 'remove_rows' => 0];
        foreach ($changes->where('table_name', 'bottles')->where('kind', 'created') as $c) {
            $bottle = Bottle::query()->find($c->row_id);
            if ($bottle === null) {
                continue;
            }
            $why = $this->laterHistory($bottle, $batch);
            $why ? $plan['keep_bottles'][$bottle->name] = $why : $plan['remove_bottles'][] = $bottle->name;
        }
        foreach ($changes->where('kind', 'updated') as $c) {
            $label = "{$c->table_name}#{$c->row_id}.{$c->field}";
            $this->unchanged($c) ? $plan['restore_fields'][] = $label : $plan['keep_fields'][] = $label;
        }
        $plan['remove_rows'] = $changes->where('kind', 'created')->where('table_name', '!=', 'bottles')->count();

        return $plan;
    }

    /** Raison de garder une bouteille créée par l'import (null = suppression possible). */
    private function laterHistory(Bottle $bottle, ImportBatch $batch): ?string
    {
        $imported = fn (string $table) => ImportChange::query()->where('import_batch_id', $batch->id)
            ->where('table_name', $table)->where('kind', 'created')->pluck('row_id');
        if (OwnerRating::query()->where('bottle_id', $bottle->id)->whereNotIn('id', $imported('owner_ratings'))->exists()) {
            return 'évaluation ajoutée après l’import';
        }
        if (Acquisition::query()->where('bottle_id', $bottle->id)->whereNotIn('id', $imported('acquisitions'))->exists()) {
            return 'achat ajouté après l’import';
        }
        $note = $bottle->ownerNote()->first();
        if ($note !== null && ! $imported('owner_bottle_notes')->contains($note->id)
            && ! ImportChange::query()->where('table_name', 'owner_bottle_notes')->where('row_id', $note->id)->where('import_batch_id', $batch->id)->exists()) {
            return 'notes personnelles ajoutées après l’import';
        }
        if (DB::table('import_changes')->where('table_name', 'owner_ratings')->where('import_batch_id', '!=', $batch->id)
            ->whereIn('row_id', OwnerRating::query()->where('bottle_id', $bottle->id)->pluck('id'))->exists()) {
            return 'notes importées depuis par un autre dossier';
        }
        $applied = $batch->items()->where('bottle_id', $bottle->id)->value('applied_at');
        if ($applied !== null && $bottle->updated_at !== null && $bottle->updated_at->gt(Carbon::parse($applied)->addSeconds(2))) {
            return 'fiche modifiée après l’import';
        }

        return null;
    }

    private function restoreField(ImportChange $c): void
    {
        if (! $this->unchanged($c)) {
            return; // modifié depuis : la valeur actuelle est conservée
        }
        $model = $this->model($c->table_name);
        $row = $model?->newQuery()->find($c->row_id);
        if ($row !== null) {
            $row->setAttribute($c->field, $c->old_value)->save();
        }
    }

    private function unchanged(ImportChange $c): bool
    {
        $row = $this->model($c->table_name)?->newQuery()->find($c->row_id);

        return $row !== null && ImportAnalyzer::same($row->getAttribute($c->field), $c->new_value);
    }

    private function model(string $table): ?Model
    {
        $class = [
            'bottles' => Bottle::class, 'sources' => Source::class, 'media' => Media::class,
            'external_ratings' => ExternalRating::class, 'owner_ratings' => OwnerRating::class,
            'acquisitions' => Acquisition::class, 'owner_bottle_notes' => OwnerBottleNote::class,
        ][$table] ?? null;

        return $class ? new $class : null;
    }
}
