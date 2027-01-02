<?php

namespace App\Support;

use App\Ai\Label\BottleReading;
use App\Ai\Label\LabelFact;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Category;
use App\Models\FieldProvenance;
use App\Models\Source;
use App\Models\Tag;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Écrit une référence saisie à la main (données déjà validées par BottleRequest). */
final class BottleWriter
{
    private const FIELDS = [
        'name', 'brand', 'expression', 'producer', 'distillery', 'bottler', 'bottler_type', 'country', 'country_code',
        'region', 'abv', 'age_years', 'age_statement', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'volume_ml',
        'character', 'description', 'nose', 'palate', 'finish', 'story_title', 'story_text',
    ];

    public const LABEL_NOTE = 'Confirmé par l’étiquette : « ';

    private const AXIS_NOTE = 'Estimé par IA d’après : « ';

    /** @param  array<string, mixed>  $data */
    public static function attributes(array $data): array
    {
        $category = Category::query()->where('slug', $data['category'])->firstOrFail();
        $attrs = ['category_id' => $category->id];
        if (array_key_exists('subcategory', $data)) {
            // Une sous-catégorie n'est retenue que si elle appartient à la catégorie choisie.
            $attrs['subcategory_id'] = $data['subcategory'] === null ? null : Category::query()
                ->where('slug', $data['subcategory'])->where('parent_id', $category->id)->value('id');
        }
        foreach (self::FIELDS as $f) {
            if (array_key_exists($f, $data)) {
                $v = $data[$f];
                $attrs[$f] = is_string($v) && trim($v) === '' ? null : (is_string($v) ? trim($v) : $v);
            }
        }
        $attrs['type_details'] = CategoryFields::sanitize($category->slug, $data['type_details'] ?? []) ?: null;

        return $attrs;
    }

    /** @param  array<string, mixed>  $data */
    public static function save(?Bottle $bottle, array $data): Bottle
    {
        return DB::transaction(function () use ($bottle, $data) {
            $attrs = self::attributes($data);
            $bottle ??= new Bottle(['uuid' => (string) Str::uuid7(), 'status' => Bottle::STATUS_AVAILABLE]);

            // L'histoire n'est montrée aux invités qu'après validation explicite. Un titre ou un texte
            // modifié perd sa validation : seule une revalidation explicite (story_revalidated), cochée
            // après la modification, la rétablit. La case restée cochée ne suffit pas.
            $newText = array_key_exists('story_text', $attrs) ? $attrs['story_text'] : $bottle->story_text;
            $newTitle = array_key_exists('story_title', $attrs) ? $attrs['story_title'] : $bottle->story_title;
            $storyChanged = $bottle->exists && ($bottle->story_text !== $newText || $bottle->story_title !== $newTitle);
            $hasStory = ! empty($newText);
            if ($storyChanged) {
                $validated = $hasStory && (bool) ($data['story_revalidated'] ?? false);
            } else {
                $validated = $hasStory && (bool) ($data['story_validated'] ?? ($bottle->story_validated_at !== null));
            }
            $attrs['story_validated_at'] = $validated
                ? ($storyChanged || ! $bottle->story_validated_at ? now() : $bottle->story_validated_at)
                : null;

            if (array_key_exists('published', $data)) {
                $attrs['published_at'] = $data['published'] ? ($bottle->published_at ?? now()) : null;
            }

            $bottle->fill($attrs)->save();

            if (array_key_exists('families', $data)) {
                $bottle->aromaFamilies()->sync(AromaFamily::query()->whereIn('key', $data['families'])->pluck('id'));
            }
            if (array_key_exists('tags', $data)) {
                $ids = collect($data['tags'])->map(fn ($l) => trim((string) $l))->filter()->unique(fn ($l) => Str::lower($l))
                    ->map(fn ($l) => Tag::query()->firstOrCreate(['label' => $l])->id);
                $bottle->tags()->sync($ids);
            }
            if (array_key_exists('axes', $data)) {
                self::axes($bottle, $data['axes']);
            }
            if (array_key_exists('sources', $data)) {
                self::sources($bottle, $data['sources']);
            }
            self::axisProofs($bottle, $data['ai_choices']['axes'] ?? []);

            if (! empty($data['ai_origins'])) {
                self::origins($bottle, $data['ai_origins'], $data['ai_page'] ?? null, $data['ai_sources'] ?? [], $data['ai_proofs'] ?? [], $data['ai_choices'] ?? [], $data['ai_certain'] ?? []);
            }

            return $bottle->refresh();
        });
    }

    /**
     * Origine des champs lus par l'IA et non corrigés (décision 0078) : « sourcé » d'après la page, sinon « estimé ». Une
     * valeur que l'hôte a vérifiée garde sa certitude.
     *
     * @param  array<string, string>  $origins
     * @param  array<string, string>  $pages  adresse propre à un champ (décision 0079) ; sinon la page collée
     * @param  array<string, string>  $proofs  passage lu qui justifie la valeur (décision 0084)
     * @param  array<string, list<array{key: string, url: string, passage: string}>>  $choices  preuve de chaque valeur classée, avec son site
     * @param  list<string>  $certain  champs lus sans hésitation sur l'étiquette (décision 0104) ; le passage est recontrôlé ici
     */
    private static function origins(Bottle $bottle, array $origins, ?string $pasted, array $pages, array $proofs, array $choices, array $certain = []): void
    {
        $sources = [];
        $source = function (?string $url) use ($bottle, &$sources): int {
            return $sources[$url ?? 'label'] ??= Source::query()->firstOrCreate(
                ['bottle_id' => $bottle->id, 'url' => $url, 'title' => $url !== null ? mb_substr((string) preg_replace('/\Awww\./', '', (string) parse_url($url, PHP_URL_HOST)), 0, 200) : 'Étiquette de la bouteille'],
                ['type' => $url !== null ? 'other' : 'label', 'retrieved_at' => now()->toDateString()],
            )->id;
        };
        $keys = ['story_text' => 'story.text', 'families' => 'aromas.families', 'tags' => 'aromas.tags', 'subcategory' => 'identity.subcategory'];
        foreach ($origins as $field => $origin) {
            $empty = match ($field) {
                'families' => $bottle->aromaFamilies()->doesntExist(),
                'tags' => $bottle->tags()->doesntExist(),
                'subcategory' => $bottle->subcategory_id === null,
                default => in_array($bottle->getAttribute($field), [null, '', []], true),
            };
            if ($empty) {
                continue;
            }
            $key = $keys[$field] ?? (in_array($field, BottleReading::TEXTS, true) ? 'tasting.' : 'identity.').$field;
            $row = FieldProvenance::query()->firstOrNew(['bottle_id' => $bottle->id, 'field' => $key]);
            if ($row->certainty === 'verified_by_owner') {
                continue;
            }
            $page = $pages[$field] ?? $pasted;
            // Écrit en toutes lettres sur l'étiquette, ou recopié d'elle : sourcé, jamais « vérifié » à la place de l'hôte. Un texte
            // reformulé ou traduit reste une estimation à relire, avec son passage.
            $written = $origin === BottleReading::LABEL && isset($proofs[$field]) && (in_array($field, [...BottleReading::TEXTS, 'story_text'], true)
                ? LabelFact::quoted((string) $bottle->getAttribute($field), $proofs[$field])
                : in_array($field, $certain, true) && LabelFact::legible($field, $bottle->getAttribute($field) ?? '', $proofs[$field]));
            $sourced = $written || ($origin === BottleReading::PAGE && $page !== null);
            if ($field === 'story_text' && ! $sourced && ! ($origin === BottleReading::LABEL && isset($proofs[$field]))) {
                continue;
            }
            // Une déduction tirée d'une page citée reste une estimation, mais garde sa page et son passage.
            $cited = ! $written && ($sourced || isset($pages[$field]));
            $note = $written && in_array($field, $certain, true) ? self::LABEL_NOTE.mb_strimwidth($proofs[$field], 0, 255, '…').' »' : (isset($proofs[$field]) ? mb_strimwidth('Rédigé ou classé par IA d’après : « '.$proofs[$field], 0, 296, '…').' »' : ($cited ? 'Lecture de la page par IA' : 'Lecture des photos par IA'));
            $row->fill(['certainty' => $sourced ? 'sourced' : 'estimated', 'confidence' => $origin === BottleReading::DEDUCED ? 'low' : ($written && in_array($field, $certain, true) ? 'high' : 'medium'), 'note' => $note])->save();
            $id = $source($cited ? $page : null);
            $each = $choices[$field] ?? [];
            $row->sources()->sync($each === [] ? [$id] : array_values(array_unique(array_map(fn (array $c) => $source($c['url']), $each))));
            // Chaque valeur classée garde sa propre preuve : son passage, sa page.
            foreach (collect($each)->groupBy('key') as $value => $of) {
                $own = FieldProvenance::query()->firstOrNew(['bottle_id' => $bottle->id, 'field' => mb_substr($key.'.'.$value, 0, 60)]);
                if ($own->certainty !== 'verified_by_owner') {
                    $own->fill(['certainty' => 'estimated', 'confidence' => 'low', 'note' => mb_strimwidth('Classé par IA d’après : « '.$of->map(fn (array $c) => mb_strimwidth($c['passage'], 0, intdiv(260, count($of)), '…'))->implode(' » et « ').' »', 0, 298, '…')])->save();
                    $own->sources()->sync($of->map(fn (array $c) => $source($c['url']))->unique()->all());
                }
            }
            if ($field === 'story_text') {
                Source::query()->whereKey($id)->whereNull('notes')->update(['notes' => 'Source de l’anecdote']);
            }
        }
    }

    /**
     * Preuve propre à chaque intensité estimée par l'IA (décision 0088). Une intensité vérifiée, corrigée ou absente n'en reçoit pas.
     *
     * @param  list<array{key: string, url: string, passage: string}>  $proofs
     */
    private static function axisProofs(Bottle $bottle, array $proofs): void
    {
        $estimated = BottleAxisValue::query()->where('bottle_id', $bottle->id)->where('certainty', 'estimated')
            ->join('axes', 'axes.id', '=', 'bottle_axis_values.axis_id')->pluck('axes.key')->all();
        foreach (collect($proofs)->whereIn('key', $estimated) as $p) {
            $row = FieldProvenance::query()->firstOrNew(['bottle_id' => $bottle->id, 'field' => 'axes.'.$p['key']]);
            if ($row->certainty === 'verified_by_owner') {
                continue;
            }
            $row->fill(['certainty' => 'estimated', 'confidence' => 'low', 'note' => mb_strimwidth(self::AXIS_NOTE.$p['passage'], 0, 296, '…').' »'])->save();
            $row->sources()->sync([Source::query()->firstOrCreate(
                ['bottle_id' => $bottle->id, 'url' => $p['url'], 'title' => mb_substr((string) preg_replace('/\Awww\./', '', (string) parse_url($p['url'], PHP_URL_HOST)), 0, 200)],
                ['type' => 'other', 'retrieved_at' => now()->toDateString()],
            )->id]);
        }
    }

    /**
     * Sources : mise à jour sur place (par identifiant), ajout des nouvelles, retrait des seules
     * sources enlevées. Les identifiants, les liens avec les avis externes et la provenance des
     * champs (field_provenance_source) sont ainsi conservés.
     *
     * @param  list<array<string, mixed>>  $sources
     */
    private static function sources(Bottle $bottle, array $sources): void
    {
        $existing = $bottle->sources()->get()->keyBy('id');
        $kept = [];
        foreach ($sources as $s) {
            $values = [
                'type' => $s['type'], 'title' => $s['title'],
                'url' => $s['url'] ?? null, 'publisher' => $s['publisher'] ?? null,
                'retrieved_at' => $s['retrieved_at'] ?? null, 'notes' => $s['notes'] ?? null,
            ];
            $id = isset($s['id']) ? (int) $s['id'] : null;
            $source = $id !== null ? $existing->get($id) : null; // un id d'une autre bouteille est ignoré
            if ($source !== null) {
                $source->fill($values);
                if ($source->isDirty()) {
                    $source->save();
                }
            } else {
                $source = Source::query()->create(['bottle_id' => $bottle->id] + $values);
            }
            $kept[] = $source->id;
        }
        $bottle->sources()->whereNotIn('id', $kept)->delete();
    }

    /**
     * Axes : seule une valeur ou une certitude réellement modifiée est réécrite ; les autres
     * axes gardent leur certitude. Un axe retiré (valeur vide) est supprimé.
     *
     * @param  array<string, array{value?: int|null, certainty?: string|null}>  $axes
     */
    private static function axes(Bottle $bottle, array $axes): void
    {
        $known = Axis::query()->pluck('id', 'key');
        $current = BottleAxisValue::query()->where('bottle_id', $bottle->id)->get()->keyBy('axis_id');
        $seen = [];
        foreach ($axes as $key => $v) {
            if (! isset($known[$key])) {
                continue;
            }
            $axisId = $known[$key];
            $value = $v['value'] ?? null;
            if ($value === null) {
                continue; // inconnu : aucune ligne (jamais 0 par défaut)
            }
            $seen[] = $axisId;
            $row = $current->get($axisId);
            $certainty = $v['certainty'] ?? $row?->certainty ?? 'estimated';
            $certainty = $certainty === 'unknown' ? 'estimated' : $certainty;
            if ($row !== null && (int) $row->value === (int) $value && $row->certainty === $certainty) {
                continue; // inchangé : rien n'est réécrit
            }
            BottleAxisValue::query()->updateOrInsert(
                ['bottle_id' => $bottle->id, 'axis_id' => $axisId],
                ['value' => (int) $value, 'certainty' => $certainty],
            );
            // La preuve d'une ancienne estimation ne vaut plus pour une autre valeur.
            self::dropAxisProofs($bottle, [$key]);
        }
        // Seuls les axes explicitement envoyés vides sont retirés ; un axe absent de la requête est conservé.
        $cleared = collect($axes)->filter(fn ($v, $k) => isset($known[$k]) && ($v['value'] ?? null) === null)
            ->keys()->map(fn ($k) => $known[$k])->diff($seen);
        if ($cleared->isNotEmpty()) {
            BottleAxisValue::query()->where('bottle_id', $bottle->id)->whereIn('axis_id', $cleared)->delete();
            self::dropAxisProofs($bottle, $known->filter(fn ($id) => $cleared->contains($id))->keys()->all());
        }
    }

    /** @param  list<string>  $keys */
    private static function dropAxisProofs(Bottle $bottle, array $keys): void
    {
        FieldProvenance::query()->where('bottle_id', $bottle->id)->whereIn('field', array_map(fn (string $k) => 'axes.'.$k, $keys))
            ->where('note', 'like', self::AXIS_NOTE.'%')->get()->each(function (FieldProvenance $row) {
                $row->sources()->detach();
                $row->delete();
            });
    }
}
