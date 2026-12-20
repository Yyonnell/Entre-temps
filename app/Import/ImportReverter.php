<?php

namespace App\Import;

use App\Models\Acquisition;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\ExternalRating;
use App\Models\FieldProvenance;
use App\Models\ImportBatch;
use App\Models\ImportChange;
use App\Models\Media;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\Source;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Annulation d'un import (90 jours) : retire uniquement ce que l'import a écrit
 * et que personne n'a touché depuis. Aucune donnée ultérieure n'est perdue :
 * - une ligne créée par l'import puis modifiée (évaluation, achat, note, source,
 *   photo…) est conservée ;
 * - une valeur remplacée par l'import n'est restaurée que si elle n'a pas changé ;
 * - une bouteille créée par l'import est conservée (dépubliée, signalée) dès
 *   qu'elle a été modifiée ou qu'une ligne non écrite par cet import s'y rattache
 *   (évaluation, achat, photo, notes d'un autre dossier, carnet d'invité…).
 * La détection compare les valeurs (empreintes), sans seuil de temps.
 */
final class ImportReverter
{
    private const PRIVATE_TABLES = ['owner_ratings', 'acquisitions', 'owner_bottle_notes'];

    public function __construct(private readonly ImportSafety $safety) {}

    /**
     * Ce que l'annulation ferait, sans rien modifier (affiché avant confirmation).
     *
     * @return array{remove_bottles: list<string>, keep_bottles: array<string, string>, restore_fields: list<string>, keep_fields: list<string>, remove_rows: int, keep_rows: list<string>}
     */
    public function preview(ImportBatch $batch): array
    {
        return $this->plan($batch);
    }

    public function revert(ImportBatch $batch): array
    {
        return $this->safety->run('avant-annulation', function () use ($batch) {
            $batch->refresh();
            if (! $batch->isRevertible()) {
                throw new RuntimeException('Ce dossier ne peut plus être annulé (délai dépassé, rien d’appliqué ou déjà annulé).');
            }
            $plan = $this->plan($batch);
            $files = [];

            DB::transaction(function () use ($batch, $plan, &$files) {
                $changes = $batch->changes()->orderByDesc('id')->get();
                $created = $changes->where('table_name', 'bottles')->where('kind', 'created')->pluck('row_id')->all();
                $kept = $plan['_kept_ids'];

                foreach ($changes as $c) {
                    if ($c->kind === 'updated') {
                        $this->restore($c);

                        continue;
                    }
                    if ($c->table_name === 'bottles') {
                        continue; // traitées ensemble ci-dessous
                    }
                    $row = $this->model($c->table_name)?->newQuery()->find($c->row_id);
                    if ($row === null) {
                        continue; // déjà supprimée depuis
                    }
                    $bottleId = $row->getAttribute('bottle_id');
                    $ofKeptBottle = in_array($bottleId, $created, true) && in_array($bottleId, $kept, true);
                    $private = in_array($c->table_name, self::PRIVATE_TABLES, true);
                    // Contenu d'une bouteille conservée : gardé avec elle. Toute ligne modifiée depuis : gardée.
                    if (($ofKeptBottle && ! $private) || ! ImportSnapshot::unchanged($c->table_name, $c->row_id, $c->snapshot)
                        || $this->usedElsewhere($c, $batch)) {
                        continue;
                    }
                    if ($row instanceof Media) {
                        $files[] = $row->path;
                    }
                    $row->delete();
                }

                foreach ($created as $id) {
                    $bottle = Bottle::query()->find($id);
                    if ($bottle === null) {
                        continue;
                    }
                    if (in_array($id, $kept, true)) {
                        $bottle->forceFill(['published_at' => null, 'from_reverted_import' => true])->save();

                        continue;
                    }
                    $files = array_merge($files, $bottle->media()->pluck('path')->all());
                    $bottle->delete();
                }

                $batch->items()->where('status', 'validated')->update(['status' => 'reverted']);
                $batch->update(['status' => 'reverted', 'reverted_at' => now()]);
                AuditLog::record('import.reverted', $batch, [
                    'removed_bottles' => count($plan['remove_bottles']), 'kept_bottles' => count($plan['keep_bottles']),
                    'kept_rows' => count($plan['keep_rows']), 'backup' => basename((string) $this->safety->lastBackup),
                ]);
            });
            Storage::disk('local')->delete($files);
            unset($plan['_kept_ids']);

            return $plan;
        });
    }

    private function plan(ImportBatch $batch): array
    {
        $changes = $batch->changes()->get();
        $plan = ['remove_bottles' => [], 'keep_bottles' => [], 'restore_fields' => [], 'keep_fields' => [], 'remove_rows' => 0, 'keep_rows' => [], '_kept_ids' => []];
        $created = $changes->where('table_name', 'bottles')->where('kind', 'created');
        foreach ($created as $c) {
            $bottle = Bottle::query()->find($c->row_id);
            if ($bottle === null) {
                continue;
            }
            $why = $this->laterHistory($bottle, $c, $batch);
            if ($why !== null) {
                $plan['keep_bottles'][$bottle->name] = $why;
                $plan['_kept_ids'][] = $bottle->id;
            } else {
                $plan['remove_bottles'][] = $bottle->name;
            }
        }
        foreach ($changes->where('kind', 'updated') as $c) {
            $label = $this->label($c);
            $this->unchanged($c) ? $plan['restore_fields'][] = $label : $plan['keep_fields'][] = $label;
        }
        foreach ($changes->where('kind', 'created')->where('table_name', '!=', 'bottles') as $c) {
            $now = ImportSnapshot::take($c->table_name, $c->row_id);
            if ($now === null) {
                continue;
            }
            $bottleId = isset($now['bottle_id']) ? (int) $now['bottle_id'] : null;
            if (in_array($bottleId, $plan['_kept_ids'], true) && ! in_array($c->table_name, self::PRIVATE_TABLES, true)) {
                continue; // contenu d'une bouteille conservée : reste avec elle
            }
            if ($this->usedElsewhere($c, $batch)) {
                $plan['keep_rows'][] = $this->label($c).' (réutilisée par un autre import ou une provenance)';
            } elseif (ImportSnapshot::unchanged($c->table_name, $c->row_id, $c->snapshot)) {
                $plan['remove_rows']++;
            } else {
                $plan['keep_rows'][] = $this->label($c).' (modifié depuis l’import)';
            }
        }

        return $plan;
    }

    /** Raison de garder une bouteille créée par l'import (null = suppression possible). */
    private function laterHistory(Bottle $bottle, ImportChange $created, ImportBatch $batch): ?string
    {
        if (! ImportSnapshot::unchanged('bottles', $bottle->id, $created->snapshot)) {
            return 'fiche modifiée après l’import';
        }
        $mine = $batch->changes()->where('kind', 'created')->get()->groupBy('table_name')
            ->map(fn ($rows) => $rows->pluck('row_id')->all());
        $reasons = [
            'owner_ratings' => 'évaluation ajoutée après l’import',
            'acquisitions' => 'achat ajouté après l’import',
            'owner_bottle_notes' => 'notes personnelles ajoutées après l’import',
            'media' => 'photo ajoutée après l’import',
        ];
        foreach (ImportSnapshot::bottleTables() as $table) {
            if ($table === 'bottle_archive_events') {
                $other = DB::table($table)->where('bottle_id', $bottle->id)->exists();
            } else {
                $other = DB::table($table)->where('bottle_id', $bottle->id)->whereNotIn('id', $mine[$table] ?? [])->exists();
            }
            if ($other) {
                return $reasons[$table] ?? "données ajoutées après l’import ({$table})";
            }
        }
        foreach ($mine as $table => $ids) {
            if ($table === 'bottles') {
                continue;
            }
            foreach ($batch->changes()->where('table_name', $table)->where('kind', 'created')->get() as $c) {
                $row = DB::table($table)->where('id', $c->row_id)->first();
                if ($row !== null && ($row->bottle_id ?? null) === $bottle->id && ! ImportSnapshot::unchanged($table, $c->row_id, $c->snapshot)) {
                    return ($reasons[$table] ?? 'données').' : modifiées après l’import';
                }
            }
        }

        return null;
    }

    /**
     * Une source créée par cet import mais citée ailleurs (provenance ou avis externe
     * non créés par cet import, par exemple lors d'un import ultérieur) est conservée.
     */
    private function usedElsewhere(ImportChange $c, ImportBatch $batch): bool
    {
        if ($c->table_name !== 'sources') {
            return false;
        }
        $mine = fn (string $table) => $batch->changes()->where('table_name', $table)->where('kind', 'created')->pluck('row_id')->all();

        return DB::table('field_provenance_source')->where('source_id', $c->row_id)->whereNotIn('field_provenance_id', $mine('field_provenance'))->exists()
            || DB::table('external_ratings')->where('source_id', $c->row_id)->whereNotIn('id', $mine('external_ratings'))->exists();
    }

    private function restore(ImportChange $c): void
    {
        if (! $this->unchanged($c)) {
            return; // modifié depuis : la valeur actuelle est conservée
        }
        if ($c->field === '_row' && $c->table_name === 'field_provenance') {
            $old = (array) $c->old_value;
            $fp = FieldProvenance::query()->find($c->row_id);
            $fp?->forceFill(['certainty' => $old['certainty'], 'confidence' => $old['confidence'], 'note' => $old['note']])->save();
            $fp?->sources()->sync(array_map('intval', $old['_sources'] ?? []));

            return;
        }
        $row = $this->model($c->table_name)?->newQuery()->find($c->row_id);
        if ($row !== null) {
            $row->setAttribute($c->field, $c->old_value)->save();
        }
    }

    private function unchanged(ImportChange $c): bool
    {
        if ($c->field === '_row') {
            return ImportSnapshot::unchanged($c->table_name, $c->row_id, (array) $c->new_value);
        }
        $row = $this->model($c->table_name)?->newQuery()->find($c->row_id);
        if ($row === null) {
            return false;
        }
        $current = $row->getAttribute($c->field);
        if ($current instanceof \DateTimeInterface) {
            $current = $current->format('Y-m-d H:i:s');
        }

        return ImportAnalyzer::same($current, $c->new_value);
    }

    private function label(ImportChange $c): string
    {
        return "{$c->table_name}#{$c->row_id}".($c->field && $c->field !== '_row' ? ".{$c->field}" : '');
    }

    private function model(string $table): ?Model
    {
        $class = [
            'bottles' => Bottle::class, 'sources' => Source::class, 'media' => Media::class,
            'external_ratings' => ExternalRating::class, 'owner_ratings' => OwnerRating::class,
            'acquisitions' => Acquisition::class, 'owner_bottle_notes' => OwnerBottleNote::class,
            'field_provenance' => FieldProvenance::class,
        ][$table] ?? null;

        return $class ? new $class : null;
    }
}
