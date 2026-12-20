<?php

namespace App\Import;

use Illuminate\Support\Facades\DB;

/**
 * Empreinte d'une ligne telle que l'import l'a écrite. À l'annulation, une ligne
 * dont l'empreinte actuelle diffère a été modifiée depuis : elle est conservée.
 * Aucune heure n'intervient (pas de seuil arbitraire) : seules les valeurs comptent.
 */
final class ImportSnapshot
{
    private const IGNORED = ['created_at', 'updated_at'];

    /** @return array<string, mixed>|null null = ligne disparue */
    public static function take(string $table, int $id): ?array
    {
        $row = DB::table($table)->where('id', $id)->first();
        if ($row === null) {
            return null;
        }
        $out = [];
        foreach ((array) $row as $k => $v) {
            if (! in_array($k, self::IGNORED, true)) {
                $out[$k] = $v === null ? null : (string) $v;
            }
        }
        // Ensembles liés sans identifiant propre : comparés avec la ligne.
        if ($table === 'bottles') {
            $out['_axes'] = DB::table('bottle_axis_values')->where('bottle_id', $id)->orderBy('axis_id')
                ->get(['axis_id', 'value', 'certainty'])->map(fn ($r) => "{$r->axis_id}:{$r->value}:{$r->certainty}")->all();
            $out['_families'] = DB::table('bottle_aroma_family')->where('bottle_id', $id)->orderBy('aroma_family_id')->pluck('aroma_family_id')->map(fn ($v) => (string) $v)->all();
            $out['_tags'] = DB::table('bottle_tag')->where('bottle_id', $id)->orderBy('tag_id')->pluck('tag_id')->map(fn ($v) => (string) $v)->all();
        }
        if ($table === 'field_provenance') {
            $out['_sources'] = DB::table('field_provenance_source')->where('field_provenance_id', $id)->orderBy('source_id')->pluck('source_id')->map(fn ($v) => (string) $v)->all();
        }

        return $out;
    }

    /** @param  array<string, mixed>|null  $snapshot */
    public static function unchanged(string $table, int $id, ?array $snapshot): bool
    {
        return $snapshot !== null && self::take($table, $id) === $snapshot;
    }

    /**
     * Tables rattachées à une bouteille par une colonne bottle_id et un identifiant :
     * toute ligne non écrite par l'import est un historique ultérieur (évaluation,
     * achat, note, photo, carnet d'invité futur…). Lu dans le schéma : une table
     * ajoutée plus tard est couverte sans modifier ce code.
     *
     * @return list<string>
     */
    public static function bottleTables(): array
    {
        static $tables = null;

        return $tables ??= collect(DB::select(
            "SELECT c.table_name AS t FROM information_schema.columns c
             WHERE c.table_schema = DATABASE() AND c.column_name = 'bottle_id'
               AND EXISTS (SELECT 1 FROM information_schema.columns i WHERE i.table_schema = c.table_schema AND i.table_name = c.table_name AND i.column_name = 'id')"
        ))->map(fn ($r) => $r->t ?? $r->T ?? $r->TABLE_NAME)->reject(fn ($t) => $t === 'import_items')->values()->all();
    }
}
