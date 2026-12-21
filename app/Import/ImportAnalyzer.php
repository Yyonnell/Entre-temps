<?php

namespace App\Import;

use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\FieldProvenance;
use App\Models\ImportBatch;
use App\Models\ImportItem;
use App\Models\Media;
use App\Support\DuplicateFinder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Analyse d'un dossier ETIF : contrôles, correspondances avec la collection
 * (archives comprises), rattachement des notes, différentiel des fiches déjà
 * connues. Rien n'est écrit dans la collection : seulement la zone d'attente.
 */
final class ImportAnalyzer
{
    public function __construct(private readonly EtifValidator $validator) {}

    /** Analyse sans rien enregistrer (commande import:check). */
    public function inspect(string $dir): array
    {
        $result = $this->validator->validate($dir);
        $items = [];
        foreach ($result['records'] as $id => $r) {
            $items[$id] = $this->examine($result['kind'], $result['manifest']['package_id'] ?? null, $r);
        }

        return ['validation' => $result, 'items' => $items];
    }

    /** Analyse et enregistre le lot dans la zone d'attente. */
    public function analyze(string $dir, ?string $archiveSha256 = null): ImportBatch
    {
        $inspection = $this->inspect($dir);
        $v = $inspection['validation'];
        $m = $v['manifest'] ?? [];

        return DB::transaction(function () use ($inspection, $v, $m, $dir, $archiveSha256) {
            $batch = ImportBatch::query()->create([
                'uuid' => (string) Str::uuid7(),
                'package_id' => Str::isUuid($m['package_id'] ?? '') ? $m['package_id'] : (string) Str::uuid7(),
                'package_kind' => $v['kind'],
                'format_version' => (string) ($m['format_version'] ?? '?'),
                'title' => mb_substr((string) ($m['title'] ?? 'Dossier sans titre'), 0, 200),
                'producer_tool' => $m['producer']['tool'] ?? null,
                'archive_sha256' => $archiveSha256,
                'storage_path' => $dir,
                'status' => $v['errors'] ? 'rejected' : 'ready_for_review',
                'report' => ['errors' => $v['errors'], 'warnings' => $v['warnings']],
            ]);
            foreach ($inspection['items'] as $id => $item) {
                ImportItem::query()->create(['import_batch_id' => $batch->id, 'record_id' => $id] + $item);
            }
            AuditLog::record('import.analyzed', $batch, [
                'kind' => $batch->package_kind, 'records' => count($inspection['items']), 'rejected' => (bool) $v['errors'],
            ]);

            return $batch;
        });
    }

    /**
     * Réexamen d'une fiche en attente sur l'état actuel de la collection (doublons, cible).
     *
     * @return array<string, mixed> colonnes d'import_items
     */
    public function reexamine(ImportItem $item): array
    {
        $v = $item->checks['validation'] ?? ['errors' => [], 'warnings' => []];

        return $this->examine($item->batch->package_kind, $item->batch->package_id, [
            'file' => '', 'data' => $item->payload ?: null, 'errors' => $v['errors'], 'warnings' => $v['warnings'],
        ], $item->checks['chosen_target'] ?? null);
    }

    /**
     * Correction d'une fiche (brouillon ou bloquée) depuis la gestion : contrôlée avec les
     * mêmes règles qu'à l'analyse, puis réexaminée. Une fiche déjà appliquée ne se corrige pas ici.
     */
    public function revise(ImportItem $item, mixed $raw): ImportItem
    {
        if (in_array($item->status, ['validated', 'skipped', 'reverted'], true)) {
            throw new \RuntimeException('Fiche déjà traitée : la corriger dans la collection.');
        }
        $batch = $item->batch;
        $check = $this->validator->checkRecord((string) $batch->storage_path, $batch->package_kind, $raw);
        if ($check['data'] !== null && ($check['data']['record_id'] ?? null) !== $item->record_id) {
            $check['errors'][] = 'record_id ne peut pas changer';
        }
        $fresh = $this->examine($batch->package_kind, $batch->package_id, ['file' => ''] + $check, $item->checks['chosen_target'] ?? null);
        $item->update([
            'payload' => $check['data'] ?? $item->payload,
            'status' => $fresh['status'], 'checks' => $fresh['checks'], 'matches' => $fresh['matches'],
            'diff' => $fresh['diff'], 'bottle_id' => $fresh['bottle_id'], 'decision' => $fresh['decision'],
        ]);
        AuditLog::record('import.revised', $batch, ['record' => $item->record_id, 'status' => $item->status]);

        return $item;
    }

    /**
     * @param  array{file: string, data: array<string, mixed>|null, errors: list<string>, warnings: list<string>}  $r
     * @return array<string, mixed> colonnes d'import_items
     */
    private function examine(string $kind, ?string $packageId, array $r, ?string $chosen = null): array
    {
        // Résultat du contrôle de format, gardé à part : la fiche peut être réexaminée sans relire le dossier.
        $checks = ['errors' => $r['errors'], 'warnings' => $r['warnings'], 'info' => [],
            'validation' => ['errors' => $r['errors'], 'warnings' => $r['warnings']], 'chosen_target' => $chosen];
        $rec = $r['data'];
        $base = ['payload' => $rec ?? [], 'checks' => $checks, 'matches' => null, 'diff' => null, 'decision' => null, 'bottle_id' => null];
        if ($rec === null || $r['errors']) {
            return ['status' => 'blocked'] + $base;
        }

        if ($kind === 'notes') {
            return $this->examineNotes($rec, $base);
        }

        $attrs = EtifMapper::bottleAttributes($rec);
        if ($attrs['category_id'] === null) {
            $base['checks']['errors'][] = "catégorie {$rec['identity']['category']} absente de l'application";

            return ['status' => 'blocked'] + $base;
        }
        if (isset($rec['identity']['subcategory']) && $attrs['subcategory_id'] === null) {
            $base['checks']['info'][] = "sous-catégorie libre « {$rec['identity']['subcategory']} » : à créer dans Plus › Catégories si souhaitée";
        }
        foreach ($rec['aromas']['tags'] ?? [] as $tag) {
            if (! DB::table('tags')->where('label', $tag)->exists()) {
                $base['checks']['info'][] = "mot-clé nouveau : {$tag}";
            }
        }

        $matches = $this->matches($packageId, $rec, $attrs);
        $base['matches'] = $matches;
        $status = $rec['preparation_status'] === 'draft' ? 'draft' : 'pending';

        // Cible choisie par Lionel (y compris parmi plusieurs correspondances probables ou voisines).
        $all = array_merge($matches['certain'], $matches['probable'], $matches['similar']);
        $picked = $chosen !== null ? (collect($all)->firstWhere('id', $chosen)) : null;
        if ($chosen !== null && $picked === null) {
            $base['checks']['chosen_target'] = null;
            $base['checks']['warnings'][] = 'la bouteille cible choisie n’est plus une correspondance : choisir à nouveau';
        }
        // Fiche déjà importée (même dossier, même fiche) : mise à jour proposée champ par champ.
        $known = $picked ?? ($matches['certain'][0] ?? null);
        if ($picked !== null) {
            $bottle = Bottle::query()->where('uuid', $picked['id'])->first();
            $base['bottle_id'] = $bottle?->id;
            $base['diff'] = $bottle ? $this->diff($bottle, $attrs) : null;
            $base['decision'] = $bottle ? 'update' : null;
        } elseif ($known !== null) {
            $bottle = Bottle::query()->where('uuid', $known['id'])->first();
            $base['bottle_id'] = $bottle?->id;
            $base['diff'] = $bottle ? $this->diff($bottle, $attrs) : null;
            $base['decision'] = $known['reason'] === 'reimport' ? 'update' : null;
            if ($base['decision'] === null) {
                $base['checks']['warnings'][] = 'image identique à une bouteille existante : décider (mettre à jour, créer ou ignorer)';
            }
        } elseif ($matches['probable']) {
            $base['checks']['warnings'][] = 'doublon probable : décider (mettre à jour, créer quand même ou ignorer)';
        } else {
            $base['decision'] = 'create';
        }

        return ['status' => $status] + $base;
    }

    /** @return array{certain: list<array<string, string>>, probable: list<array<string, string>>, similar: list<array<string, string>>} */
    private function matches(?string $packageId, array $rec, array $attrs): array
    {
        $row = fn (Bottle $b, string $reason) => ['id' => $b->uuid, 'name' => $b->name, 'status' => $b->status, 'reason' => $reason];
        $certain = [];
        if ($packageId) {
            Bottle::query()->where('import_package_id', $packageId)->where('import_record_id', $rec['record_id'])
                ->get()->each(function (Bottle $b) use (&$certain, $row) {
                    $certain[] = $row($b, 'reimport');
                });
        }
        $hashes = array_column($rec['media'], 'sha256');
        if ($hashes) {
            Media::query()->whereIn('source_sha256', $hashes)->with('bottle')->get()
                ->each(function (Media $m) use (&$certain, $row) {
                    if ($m->bottle && ! in_array($m->bottle->uuid, array_column($certain, 'id'), true)) {
                        $certain[] = $row($m->bottle, 'same_image');
                    }
                });
        }
        $found = DuplicateFinder::find($attrs);
        $known = array_column($certain, 'id');
        $probable = array_values(array_map(fn (Bottle $b) => $row($b, 'same_identity'), array_filter($found['same'], fn ($b) => ! in_array($b->uuid, $known, true))));
        $similar = array_values(array_map(fn (Bottle $b) => $row($b, 'variant'), array_filter($found['similar'], fn ($b) => ! in_array($b->uuid, $known, true))));

        return ['certain' => $certain, 'probable' => $probable, 'similar' => $similar];
    }

    /**
     * Différentiel champ par champ : un champ vide est « à compléter » (proposé coché),
     * un champ rempli et différent est « à remplacer » (proposé non coché), un champ
     * vérifié par Lionel est verrouillé.
     *
     * @return list<array{field: string, current: mixed, proposed: mixed, action: string}>
     */
    public function diff(Bottle $bottle, array $attrs): array
    {
        $verified = FieldProvenance::query()->where('bottle_id', $bottle->id)->where('certainty', 'verified_by_owner')->pluck('field')->all();
        $out = [];
        foreach (EtifMapper::BOTTLE_FIELDS as $field) {
            $proposed = $attrs[$field] ?? null;
            $current = $bottle->getAttribute($field);
            if ($proposed === null || $proposed === [] || self::same($current, $proposed)) {
                continue;
            }
            $locked = (bool) array_filter($verified, fn ($f) => str_ends_with($f, '.'.$field));
            $out[] = [
                'field' => $field, 'current' => $current, 'proposed' => $proposed,
                'action' => $locked ? 'locked' : (self::blank($current) ? 'complete' : 'replace'),
            ];
        }

        return $out;
    }

    /** Dossier de notes : bouteille visée unique, nom et catégorie contrôlés. */
    private function examineNotes(array $rec, array $base): array
    {
        $t = $rec['target'];
        $bottle = isset($t['bottle_id'])
            ? Bottle::query()->where('uuid', $t['bottle_id'])->first()
            : $this->byRecordId($t['catalogue_record_id'], $base);
        if ($bottle === null) {
            $base['checks']['errors'][] = isset($t['bottle_id'])
                ? 'bouteille visée introuvable dans la collection'
                : "bouteille visée introuvable : importer d'abord la fiche de catalogue « {$t['catalogue_record_id']} »";

            return ['status' => 'blocked'] + $base;
        }
        if ($base['checks']['errors']) {
            return ['status' => 'blocked'] + $base;
        }
        $base['bottle_id'] = $bottle->id;
        $base['matches'] = ['certain' => [['id' => $bottle->uuid, 'name' => $bottle->name, 'status' => $bottle->status, 'reason' => 'target']], 'probable' => [], 'similar' => []];
        $category = Category::query()->find($bottle->category_id)?->slug;
        if (EtifValidator::normalize($t['expected_name']) !== EtifValidator::normalize($bottle->name)) {
            $base['checks']['errors'][] = "rattachement refusé : nom attendu « {$t['expected_name']} », trouvé « {$bottle->name} »";
        }
        if ($t['expected_category'] !== $category) {
            $base['checks']['errors'][] = "rattachement refusé : catégorie attendue {$t['expected_category']}, trouvée {$category}";
        }
        if ($base['checks']['errors']) {
            return ['status' => 'blocked'] + $base;
        }

        return ['status' => 'pending', 'decision' => 'attach'] + $base;
    }

    private function byRecordId(string $recordId, array &$base): ?Bottle
    {
        $found = Bottle::query()->where('import_record_id', $recordId)->get();
        if ($found->count() > 1) {
            $base['checks']['errors'][] = "plusieurs bouteilles portent la fiche « {$recordId} » : rattacher par bottle_id";

            return null;
        }

        return $found->first();
    }

    public static function blank(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [];
    }

    /**
     * Égalité de valeurs : zéro, null et chaîne vide restent distincts ; 12 et « 12.0 »
     * sont égaux ; tableaux comparés élément par élément avec les mêmes règles.
     */
    public static function same(mixed $a, mixed $b): bool
    {
        if ($a === null || $b === null || $a === '' || $b === '') {
            return $a === $b;
        }
        if (is_bool($a) || is_bool($b)) {
            return $a === $b;
        }
        if (is_numeric($a) && is_numeric($b)) {
            return abs((float) $a - (float) $b) < 0.0001;
        }
        if (is_array($a) && is_array($b)) {
            if (array_keys($a) !== array_keys($b)) {
                return false;
            }
            foreach ($a as $k => $v) {
                if (! self::same($v, $b[$k])) {
                    return false;
                }
            }

            return true;
        }

        return $a === $b;
    }

    /**
     * Empreinte de ce que Lionel a revu (fiche, bouteille cible, valeurs actuelles et
     * proposées). Si elle change avant l'application, la fiche est à revoir.
     */
    public static function token(ImportItem $item): string
    {
        return hash('sha256', json_encode([$item->payload, $item->bottle_id, $item->diff, $item->decision, $item->status]));
    }

    /**
     * Bouteille cible choisie explicitement parmi les correspondances (certaine,
     * probable ou voisine) ; null retire le choix. La fiche est réexaminée.
     */
    public function target(ImportItem $item, ?string $bottleUuid): ImportItem
    {
        if (in_array($item->status, ['validated', 'skipped', 'reverted'], true) || $item->batch->package_kind !== 'catalogue') {
            throw new \RuntimeException('Cible modifiable seulement pour une fiche de catalogue en attente.');
        }
        $candidates = collect(['certain', 'probable', 'similar'])->flatMap(fn ($k) => array_column($item->matches[$k] ?? [], 'id'))->all();
        if ($bottleUuid !== null && ! in_array($bottleUuid, $candidates, true)) {
            throw new \RuntimeException('Cette bouteille ne fait pas partie des correspondances proposées.');
        }
        $item->checks = ['chosen_target' => $bottleUuid] + ($item->checks ?? []);
        $fresh = $this->reexamine($item);
        $item->update(['status' => $fresh['status'], 'checks' => $fresh['checks'], 'matches' => $fresh['matches'],
            'diff' => $fresh['diff'], 'bottle_id' => $fresh['bottle_id'], 'decision' => $fresh['decision']]);
        AuditLog::record('import.target', $item->batch, ['record' => $item->record_id, 'bottle' => $bottleUuid]);

        return $item;
    }

    /**
     * Réanalyse des fiches non traitées d'un dossier (après import du catalogue ou
     * correction d'une bouteille cible). Le résultat du contrôle de format est conservé.
     *
     * @return array<string, int> nombre de fiches par statut après réanalyse
     */
    public function refresh(ImportBatch $batch): array
    {
        foreach ($batch->items()->whereIn('status', ['pending', 'blocked', 'draft'])->get() as $item) {
            $fresh = $this->reexamine($item);
            $item->update(['status' => $fresh['status'], 'checks' => $fresh['checks'], 'matches' => $fresh['matches'],
                'diff' => $fresh['diff'], 'bottle_id' => $fresh['bottle_id'], 'decision' => $fresh['decision']]);
        }
        AuditLog::record('import.refreshed', $batch, []);

        return $batch->items()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
    }
}
