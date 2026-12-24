<?php

namespace App\Import;

use App\Models\Acquisition;
use App\Models\AromaFamily;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\ExternalRating;
use App\Models\FieldProvenance;
use App\Models\ImportBatch;
use App\Models\ImportChange;
use App\Models\ImportItem;
use App\Models\Media;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\Source;
use App\Models\Tag;
use App\Support\BottlePhoto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Application des fiches validées par Lionel. Chaque fiche est écrite dans sa
 * propre transaction ; chaque écriture est journalisée (import_changes) pour
 * l'annulation. Jamais d'écrasement sans choix explicite, jamais de statut ni
 * de publication modifiés sur une bouteille existante.
 */
final class ImportApplier
{
    /** @var list<string> fichiers écrits pendant la fiche en cours (nettoyés en cas d'échec) */
    private array $written = [];

    private ImportItem $item;

    public function __construct(
        private readonly ImportAnalyzer $analyzer,
        private readonly ImportSafety $safety,
    ) {}

    /**
     * Options (toutes facultatives, par record_id) :
     * - decisions : décision explicite (create, update, skip) pour un doublon ;
     * - accept_fields : champs « à remplacer » ou « verrouillés » acceptés (mise à jour) ;
     * - approve_media : ids des visuels générés validés un par un (sinon non publiés) ;
     * - validate_story, accept_external_ratings : listes de record_id ;
     * - publish : false pour ne rien publier.
     *
     * @param  list<string>|null  $recordIds  null = toutes les fiches validables
     * @return array{applied: list<string>, skipped: list<string>, refused: array<string, string>}
     */
    public function apply(ImportBatch $batch, ?array $recordIds = null, array $options = []): array
    {
        // Verrou (un seul import à la fois) et sauvegarde obligatoire, quel que soit l'appelant.
        return $this->safety->run('avant-import', function () use ($batch, $recordIds, $options) {
            $batch->refresh();
            if (in_array($batch->status, ['rejected', 'reverted'], true)) {
                throw new RuntimeException('Ce dossier ne peut pas être appliqué.');
            }

            return $this->applyLocked($batch, $recordIds, $options);
        });
    }

    private function applyLocked(ImportBatch $batch, ?array $recordIds, array $options): array
    {
        $out = ['applied' => [], 'skipped' => [], 'refused' => []];
        $query = $batch->items()->orderBy('id');
        if ($recordIds !== null) {
            $query->whereIn('record_id', $recordIds);
        }
        foreach ($query->get() as $item) {
            // Recontrôle au moment d'appliquer : doublons, cible, avertissements (la base a pu changer depuis l'analyse).
            $stale = $this->recheck($item);
            if ($stale !== null) {
                $out['refused'][$item->record_id] = $stale;

                continue;
            }
            // Ce que Lionel a revu doit être ce qui sera appliqué : sinon, revoir et confirmer à nouveau.
            if (isset($options['tokens']) && ! hash_equals(ImportAnalyzer::token($item), (string) ($options['tokens'][$item->record_id] ?? ''))) {
                $out['refused'][$item->record_id] = 'la fiche, sa bouteille cible ou les valeurs actuelles ont changé depuis la revue : revoir puis confirmer';

                continue;
            }
            $decision = $options['decisions'][$item->record_id] ?? $item->decision;
            $refusal = $this->refusal($item, $decision, $recordIds !== null);
            if ($refusal !== null) {
                $out['refused'][$item->record_id] = $refusal;

                continue;
            }
            if ($decision === 'skip') {
                $item->update(['status' => 'skipped', 'decision' => 'skip']);
                $out['skipped'][] = $item->record_id;

                continue;
            }
            $this->item = $item;
            $this->written = [];
            try {
                DB::transaction(function () use ($batch, $item, $decision, $options) {
                    match ($decision) {
                        'create' => $this->create($batch, $item, $options),
                        'update' => $this->update($item, $options),
                        'attach' => $this->attach($item),
                    };
                    $item->update(['status' => 'validated', 'decision' => $decision, 'applied_at' => now()]);
                    $this->snapshots($item);
                });
                $out['applied'][] = $item->record_id;
            } catch (\Throwable $e) {
                Storage::disk('local')->delete($this->written);
                $out['refused'][$item->record_id] = $e instanceof RuntimeException ? $e->getMessage() : 'échec inattendu';
                report($e);
            }
        }

        $remaining = $batch->items()->whereIn('status', ['pending', 'draft'])->exists();
        $any = $batch->items()->where('status', 'validated')->exists();
        $batch->update([
            'status' => $any ? ($remaining ? 'partially_applied' : 'applied') : $batch->status,
            'applied_at' => $any ? ($batch->applied_at ?? now()) : null,
            'revertible_until' => $any ? now()->addDays((int) config('entretemps.import_revert_days')) : null,
        ]);
        AuditLog::record('import.applied', $batch, [
            'applied' => count($out['applied']), 'skipped' => count($out['skipped']), 'refused' => count($out['refused']),
        ]);

        return $out;
    }

    /**
     * Réexamine une fiche non encore traitée. Si un doublon ou une cible a changé
     * depuis l'analyse, l'examen est mis à jour et la fiche refusée pour cette fois :
     * Lionel décide sur l'état réel.
     */
    private function recheck(ImportItem $item): ?string
    {
        if (in_array($item->status, ['validated', 'skipped', 'reverted'], true)) {
            return null; // refus « déjà traitée » plus bas
        }
        $fresh = $this->analyzer->reexamine($item);
        $known = fn (?array $m) => collect(['certain', 'probable'])->flatMap(fn ($k) => array_column($m[$k] ?? [], 'id'))->sort()->values()->all();
        $isNotes = $item->batch->package_kind === 'notes';
        $newMatches = $isNotes ? [] : array_diff($known($fresh['matches']), $known($item->matches));
        $targetMoved = $isNotes && $fresh['bottle_id'] !== $item->bottle_id && $item->status !== 'blocked';
        $item->fill([
            'status' => $fresh['status'], 'checks' => $fresh['checks'], 'matches' => $fresh['matches'], 'diff' => $fresh['diff'],
            'bottle_id' => $fresh['bottle_id'],
            'decision' => $newMatches || $targetMoved ? null : ($item->decision ?? $fresh['decision']),
        ])->save();
        if ($newMatches) {
            return 'doublon apparu depuis l’analyse : vérifier et décider à nouveau';
        }
        if ($targetMoved) {
            return 'bouteille visée changée depuis l’analyse : vérifier le rattachement';
        }

        return null;
    }

    /** Empreinte de chaque ligne créée par la fiche, prise une fois la fiche entièrement écrite. */
    private function snapshots(ImportItem $item): void
    {
        foreach (ImportChange::query()->where('import_item_id', $item->id)->where('kind', 'created')->get() as $c) {
            $c->update(['snapshot' => ImportSnapshot::take($c->table_name, $c->row_id)]);
        }
    }

    /** Pourquoi une fiche ne peut pas être appliquée (null = possible). */
    private function refusal(ImportItem $item, ?string $decision, bool $explicit): ?string
    {
        return match (true) {
            $item->status === 'blocked' => 'fiche bloquée : '.implode(' ; ', $item->errors()),
            $item->status === 'draft' => 'brouillon : à finaliser avant import',
            in_array($item->status, ['validated', 'skipped', 'reverted'], true) => 'déjà traitée',
            $decision === null => 'doublon non tranché',
            $item->batch->package_kind === 'notes' && ! in_array($decision, ['attach', 'skip'], true) => 'un dossier de notes ne fait que rattacher',
            $decision === 'update' && $item->bottle_id === null => 'aucune bouteille à mettre à jour',
            default => null,
        };
    }

    private function create(ImportBatch $batch, ImportItem $item, array $options): void
    {
        $rec = $item->payload;
        $attrs = EtifMapper::bottleAttributes($rec);
        $available = $rec['collection']['status'] === 'available';
        $publish = $available && ($rec['collection']['publish_on_validation'] ?? true) && ($options['publish'] ?? true);
        $storyOk = in_array($item->record_id, $options['validate_story'] ?? [], true) && ! empty($attrs['story_text']);

        $bottle = Bottle::query()->create($attrs + [
            'uuid' => (string) Str::uuid7(),
            'status' => $available ? Bottle::STATUS_AVAILABLE : Bottle::STATUS_FINISHED,
            'archived_at' => $available ? null : now(),
            'published_at' => $publish ? now() : null,
            'story_validated_at' => $storyOk ? now() : null,
            'import_package_id' => $batch->package_id,
            'import_record_id' => $item->record_id,
            'import_quality' => self::quality($item),
        ]);
        $this->log($bottle, 'created');
        $item->update(['bottle_id' => $bottle->id]);

        $this->content($bottle, $rec, $options, true);
        if (! empty($rec['private'])) {
            $this->private($bottle, $rec['private']); // ETIF 1.0 seulement (1.1 : dossier de notes)
        }
    }

    /** Avertissements qualité de la fiche (préparation + contrôles), conservés pour la gestion. */
    private static function quality(ImportItem $item): ?array
    {
        $q = $item->payload['quality'] ?? [];
        $out = array_filter([
            'warnings' => array_values(array_unique(array_merge($q['warnings'] ?? [], $item->checks['warnings'] ?? []))),
            'notes_for_lionel' => $q['notes_for_lionel'] ?? null,
        ]);

        return $out ?: null;
    }

    private function update(ImportItem $item, array $options): void
    {
        $bottle = Bottle::query()->findOrFail($item->bottle_id);
        $accepted = $options['accept_fields'][$item->record_id] ?? [];
        $attrs = EtifMapper::bottleAttributes($item->payload);
        $written = [];
        // Différentiel recalculé à l'application : la bouteille a pu changer depuis l'analyse.
        foreach ($this->analyzer->diff($bottle, $attrs) as $d) {
            $ok = $d['action'] === 'complete' || in_array($d['field'], $accepted, true);
            if (! $ok) {
                continue;
            }
            $this->log($bottle, 'updated', $d['field'], $bottle->getAttribute($d['field']), $d['proposed']);
            $bottle->setAttribute($d['field'], $d['proposed']);
            $written[] = $d['field'];
        }
        if ($bottle->isDirty('story_text') || $bottle->isDirty('story_title')) {
            if ($bottle->story_validated_at !== null) {
                $this->log($bottle, 'updated', 'story_validated_at', $bottle->getOriginal('story_validated_at')?->toDateTimeString(), null);
            }
            $bottle->story_validated_at = null; // texte nouveau : à revalider
        }
        $bottle->save();
        $sources = $this->content($bottle, $item->payload, $options, false);
        $this->provenance($bottle, $item->payload, $sources, $written);
    }

    /**
     * Provenance des champs écrits par une mise à jour : créée ou remplacée (ancienne
     * version journalisée pour l'annulation). Un champ conservé garde sa provenance.
     *
     * @param  array<string, int>  $sources
     * @param  list<string>  $written
     */
    private function provenance(Bottle $bottle, array $rec, array $sources, array $written): void
    {
        foreach ($rec['provenance'] ?? [] as $key => $p) {
            $field = ['story.text' => 'story_text', 'story.title' => 'story_title'][$key] ?? (str_contains($key, '.') ? substr($key, strrpos($key, '.') + 1) : $key);
            if (! in_array($field, $written, true)) {
                continue;
            }
            $values = ['certainty' => $p['certainty'], 'confidence' => EtifMapper::CONFIDENCE[$p['confidence']] ?? null, 'note' => $p['note'] ?? null];
            $ids = array_values(array_intersect_key($sources, array_flip($p['source_ids'] ?? [])));
            $fp = FieldProvenance::query()->where('bottle_id', $bottle->id)->where('field', $key)->first();
            if ($fp === null) {
                $fp = FieldProvenance::query()->create(['bottle_id' => $bottle->id, 'field' => $key] + $values);
                $fp->sources()->sync($ids);
                $this->log($fp, 'created');

                continue;
            }
            $before = ImportSnapshot::take('field_provenance', $fp->id);
            $fp->update($values);
            $fp->sources()->sync($ids);
            $this->log($fp, 'updated', '_row', $before, ImportSnapshot::take('field_provenance', $fp->id));
        }
    }

    /**
     * Axes, familles, mots-clés, sources, provenance, avis externes, médias.
     * Réimport idempotent : une source, un avis ou une image déjà présents ne sont pas dupliqués.
     *
     * @return array<string, int> id de source ETIF => id en base
     */
    private function content(Bottle $bottle, array $rec, array $options, bool $isNew): array
    {
        if ($isNew) {
            $axes = Axis::query()->pluck('id', 'key');
            foreach ($rec['axes'] ?? [] as $key => $v) {
                if (! isset($axes[$key]) || ($v['value'] ?? null) === null) {
                    continue; // inconnu : aucune ligne
                }
                BottleAxisValue::query()->create([
                    'bottle_id' => $bottle->id, 'axis_id' => $axes[$key], 'value' => $v['value'],
                    'certainty' => $v['certainty'], 'confidence' => EtifMapper::CONFIDENCE[$v['confidence']] ?? null,
                ]);
            }
            $bottle->aromaFamilies()->sync(AromaFamily::query()->whereIn('key', $rec['aromas']['families'] ?? [])->pluck('id'));
            $bottle->tags()->sync(collect($rec['aromas']['tags'] ?? [])->map(fn ($l) => Tag::query()->firstOrCreate(['label' => $l])->id));
        }

        $sources = [];
        foreach ($rec['sources'] as $s) {
            $type = EtifMapper::SOURCE_TYPES[$s['type']];
            $title = mb_substr($s['title'], 0, 200);
            $existing = Source::query()->where('bottle_id', $bottle->id)->get()->first(fn (Source $x) => ! empty($s['url'])
                ? $x->url === $s['url']
                : $x->type === $type && EtifValidator::normalize($x->title) === EtifValidator::normalize($title));
            if ($existing !== null) {
                $sources[$s['id']] = $existing->id; // déjà connue : réutilisée, jamais dupliquée

                continue;
            }
            $source = Source::query()->create([
                'bottle_id' => $bottle->id, 'type' => $type, 'title' => $title,
                'url' => $s['url'] ?? null, 'publisher' => $s['publisher'] ?? null, 'language' => $s['language'] ?? null,
                'retrieved_at' => $s['retrieved_at'] ?? null, 'excerpt' => $s['excerpt'] ?? null, 'notes' => $s['notes'] ?? null,
            ]);
            $this->log($source, 'created');
            $sources[$s['id']] = $source->id;
        }

        if ($isNew) {
            foreach ($rec['provenance'] ?? [] as $field => $p) {
                $fp = FieldProvenance::query()->create([
                    'bottle_id' => $bottle->id, 'field' => $field, 'certainty' => $p['certainty'],
                    'confidence' => EtifMapper::CONFIDENCE[$p['confidence']] ?? null, 'note' => $p['note'] ?? null,
                ]);
                $fp->sources()->sync(array_values(array_intersect_key($sources, array_flip($p['source_ids'] ?? []))));
                $this->log($fp, 'created');
            }
        }

        if (in_array($rec['record_id'], $options['accept_external_ratings'] ?? [], true)) {
            foreach ($rec['external_ratings'] ?? [] as $r) {
                $dup = ExternalRating::query()->where('bottle_id', $bottle->id)->get()->contains(fn (ExternalRating $x) => ImportAnalyzer::same($x->score, $r['score'])
                    && ImportAnalyzer::same($x->scale_max, $r['scale_max']) && (string) $x->reviewer === (string) $r['reviewer']
                    && $x->rated_on?->toDateString() === ($r['rated_on'] ?? null));
                if ($dup) {
                    continue;
                }
                $this->log(ExternalRating::query()->create([
                    'bottle_id' => $bottle->id, 'score' => $r['score'], 'scale_max' => $r['scale_max'], 'reviewer' => $r['reviewer'],
                    'publication' => $r['publication'] ?? null, 'rated_on' => $r['rated_on'] ?? null, 'source_id' => $sources[$r['source_id']] ?? null,
                ]), 'created');
            }
        }

        $this->media($bottle, $rec, $options['approve_media'][$rec['record_id']] ?? [], $sources);

        return $sources;
    }

    /**
     * Médias : originaux, étiquettes et contre-étiquettes privés (ré-encodés sans
     * métadonnées) ; visuels harmonisés en trois tailles 4:5. Un visuel génératif
     * n'est publiable qu'après validation individuelle de Lionel.
     *
     * @param  list<string>  $approved
     * @param  array<string, int>  $sources
     */
    private function media(Bottle $bottle, array $rec, array $approved, array $sources): void
    {
        $dir = $this->item->batch->storage_path;
        $ids = [];
        $hasPrimary = $bottle->media()->where('kind', 'harmonized')->where('guest_visible', true)->exists();
        // Originaux d'abord (derived_from), puis visuels harmonisés.
        $ordered = collect($rec['media'])->sortBy(fn ($m) => $m['kind'] === 'harmonized' ? 1 : 0);
        foreach ($ordered as $m) {
            if (Media::query()->where('bottle_id', $bottle->id)->where('source_sha256', $m['sha256'])->exists()) {
                continue; // même image déjà présente : ajoutée une seule fois
            }
            $path = $dir.'/'.$m['file'];
            if (! EtifValidator::inside($dir, $path)) {
                throw new RuntimeException("{$m['id']} : fichier hors du dossier");
            }
            // Intégrité vérifiée au moment d'écrire : le fichier analysé est bien celui importé.
            if (! is_file($path) || ! hash_equals($m['sha256'], (string) hash_file('sha256', $path))) {
                throw new RuntimeException("{$m['id']} : fichier modifié ou absent depuis l’analyse");
            }
            $image = BottlePhoto::decode($path);
            $method = $m['processing']['method'] ?? null;
            $common = [
                'bottle_id' => $bottle->id, 'source_sha256' => $m['sha256'],
                'origin' => EtifMapper::MEDIA_ORIGIN[$m['origin']] ?? null,
                'processing_method' => $method ? EtifMapper::PROCESSING[$method] : null,
                'processing' => $m['processing'] ?? null,
                'derived_from_id' => isset($m['derived_from']) ? ($ids[$m['derived_from']] ?? null) : null,
                'rights_holder' => $m['rights']['holder'] ?? ($m['origin'] === 'photo_lionel' ? 'Lionel' : null),
                'rights_license' => $m['rights']['license'] ?? null,
            ];
            if ($m['kind'] !== 'harmonized') {
                $ids[$m['id']] = $this->store($bottle, BottlePhoto::webp($image, 92), $image, $common + [
                    'kind' => $m['kind'], 'variant' => 'master', 'guest_visible' => false, 'is_primary' => false,
                ])->id;

                continue;
            }
            $generative = $method === 'generative_edit';
            $visible = ! $generative || in_array($m['id'], $approved, true);
            $primary = $visible && ($m['primary'] ?? false) && ! $hasPrimary;
            foreach (BottlePhoto::SIZES as $variant => [$w, $h]) {
                $framed = BottlePhoto::frame($image, $w, $h, 1.0);
                $media = $this->store($bottle, BottlePhoto::webp($framed, 86), $framed, $common + [
                    'kind' => 'harmonized', 'variant' => $variant, 'guest_visible' => $visible,
                    'is_primary' => $primary, 'needs_owner_review' => $generative && ! $visible,
                ]);
                $ids[$m['id']] ??= $media->id;
            }
            $hasPrimary = $hasPrimary || $primary;
        }
    }

    private function store(Bottle $bottle, string $bytes, \GdImage $img, array $attrs): Media
    {
        $uuid = (string) Str::uuid7();
        $path = "media/{$bottle->uuid}/{$uuid}.webp";
        Storage::disk('local')->put($path, $bytes);
        $this->written[] = $path;
        $media = Media::query()->create($attrs + [
            'uuid' => $uuid, 'path' => $path, 'mime' => 'image/webp', 'width' => imagesx($img), 'height' => imagesy($img),
            'has_alpha' => BottlePhoto::hasTransparency($img), 'sha256' => hash('sha256', $bytes),
        ]);
        $this->log($media, 'created');

        return $media;
    }

    /** Notes rattachées : ajouts seulement, aucun écrasement d'une valeur renseignée. */
    private function attach(ImportItem $item): void
    {
        $this->private(Bottle::query()->findOrFail($item->bottle_id), $item->payload['private']);
    }

    private function private(Bottle $bottle, array $p): void
    {
        foreach ($p['ratings'] ?? [] as $r) {
            $row = EtifMapper::rating($r);
            $exists = OwnerRating::query()->where('bottle_id', $bottle->id)->whereDate('rated_on', $row['rated_on'])
                ->where('score_100', $row['score_100'])->get()->contains(fn ($x) => (string) $x->comment === (string) $row['comment']);
            if (! $exists) {
                $this->log(OwnerRating::query()->create(['bottle_id' => $bottle->id] + $row), 'created');
            }
        }
        foreach ($p['acquisitions'] ?? [] as $a) {
            $row = EtifMapper::acquisition($a);
            $exists = Acquisition::query()->where('bottle_id', $bottle->id)->get()->contains(fn ($x) => $x->acquired_on?->toDateString() === $row['acquired_on']
                && ImportAnalyzer::same($x->price_chf, $row['price_chf']) && (string) $x->supplier === (string) $row['supplier']);
            if (! $exists) {
                $this->log(Acquisition::query()->create(['bottle_id' => $bottle->id] + $row), 'created');
            }
        }

        $wanted = array_filter([
            'favorite' => ($p['favorite'] ?? false) ? true : null,
            'repurchase_intent' => isset($p['repurchase_intent']) ? EtifMapper::REPURCHASE[$p['repurchase_intent']] : null,
            'notes' => $p['notes'] ?? null,
            'market_price_chf' => $p['market_price_chf'] ?? null,
        ], fn ($v) => $v !== null);
        if (! $wanted) {
            return;
        }
        $note = OwnerBottleNote::query()->firstOrNew(['bottle_id' => $bottle->id]);
        if (! $note->exists) {
            $note->fill($wanted)->save();
            $this->log($note, 'created');

            return;
        }
        foreach ($wanted as $field => $value) {
            $current = $note->getAttribute($field);
            if ($field === 'favorite' ? $current === true : ! ImportAnalyzer::blank($current)) {
                continue; // déjà renseigné : jamais remplacé par un import de notes
            }
            $this->log($note, 'updated', $field, $current, $value);
            $note->setAttribute($field, $value);
        }
        $note->save();
    }

    private function log(Model $row, string $kind, ?string $field = null, mixed $old = null, mixed $new = null): void
    {
        ImportChange::query()->create([
            'import_batch_id' => $this->item->import_batch_id, 'import_item_id' => $this->item->id,
            'table_name' => $row->getTable(), 'row_id' => $row->getKey(), 'kind' => $kind,
            'field' => $field, 'old_value' => $old, 'new_value' => $new,
        ]);
    }
}
