<?php

namespace App\Support;

use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Category;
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

            // L'histoire n'est montrée aux invités qu'après validation explicite ; un texte modifié doit être revalidé.
            $storyChanged = $bottle->exists && $bottle->story_text !== ($attrs['story_text'] ?? null);
            $validated = (bool) ($data['story_validated'] ?? false) && ! empty($attrs['story_text']);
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
                $bottle->sources()->delete();
                foreach ($data['sources'] as $s) {
                    Source::query()->create([
                        'bottle_id' => $bottle->id, 'type' => $s['type'], 'title' => $s['title'],
                        'url' => $s['url'] ?? null, 'publisher' => $s['publisher'] ?? null,
                        'retrieved_at' => $s['retrieved_at'] ?? null, 'notes' => $s['notes'] ?? null,
                    ]);
                }
            }

            return $bottle->refresh();
        });
    }

    /** @param  array<string, array{value?: int|null, certainty?: string|null}>  $axes */
    private static function axes(Bottle $bottle, array $axes): void
    {
        $known = Axis::query()->pluck('id', 'key');
        BottleAxisValue::query()->where('bottle_id', $bottle->id)->delete();
        foreach ($axes as $key => $v) {
            $value = $v['value'] ?? null;
            if (! isset($known[$key]) || $value === null) {
                continue; // inconnu : aucune ligne (jamais 0 par défaut)
            }
            $certainty = $v['certainty'] ?? 'estimated';
            BottleAxisValue::query()->create([
                'bottle_id' => $bottle->id, 'axis_id' => $known[$key], 'value' => (int) $value,
                'certainty' => $certainty === 'unknown' ? 'estimated' : $certainty,
            ]);
        }
    }
}
