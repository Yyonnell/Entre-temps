<?php

namespace App\Reference;

use App\Models\Category;
use App\Models\Tag;
use App\Models\TagSynonym;
use Illuminate\Support\Str;

/**
 * Référentiel contrôlé (lot 9B, décision 0049). Une catégorie est un TYPE de spiritueux ; une
 * sous-catégorie, une classification pertinente dans ce type. Une notion proposée n'est réutilisée que
 * si elle correspond exactement (même nom normalisé, ou synonyme déclaré pour un mot-clé). Une notion
 * voisine (fumé et tourbé, gourmand et sucré) est signalée comme association possible, jamais confondue.
 * Rien n'est créé ni modifié ici : le matcher décrit, l'hôte décide.
 */
final class ReferenceMatcher
{
    /** Associations possibles, jamais équivalentes : chaque paire reste deux notions distinctes. */
    public const ASSOCIATIONS = [['fume', 'tourbe'], ['gourmand', 'sucre']];

    public static function normalize(string $label): string
    {
        $s = Str::lower(Str::ascii(trim($label)));
        $s = (string) preg_replace('/[^a-z0-9]+/', ' ', $s);
        $words = array_map(fn ($w) => strlen($w) > 3 ? (string) preg_replace('/(?<=[a-z])[sx]$/', '', $w) : $w, array_filter(explode(' ', $s)));

        return implode(' ', $words);
    }

    /**
     * Sous-catégorie proposée pour une catégorie (type) donnée.
     *
     * @return array{status: string, label: string, match: ?array{slug: string, name: string}, candidates: list<array{slug: string, name: string, parent: ?string}>}
     */
    public static function subcategory(string $label, Category $type): array
    {
        $n = self::normalize($label);
        $out = ['label' => trim($label), 'match' => null, 'candidates' => []];
        if (mb_strlen($n) < 2) {
            return ['status' => 'uncertain'] + $out;
        }
        $all = Category::query()->get(['id', 'parent_id', 'slug', 'name']);
        $same = $all->filter(fn (Category $c) => self::normalize($c->name) === $n);
        $parents = $all->keyBy('id');
        $out['candidates'] = $same->map(fn (Category $c) => ['slug' => $c->slug, 'name' => $c->name, 'parent' => $c->parent_id ? $parents[$c->parent_id]?->name : null])->values()->all();
        // Un type de spiritueux (« Rhum ») n'est jamais une classification, même s'il existe à tort comme sous-catégorie.
        if ($same->contains(fn (Category $c) => $c->parent_id === null)) {
            return ['status' => 'incompatible', 'reason' => 'C’est un type de spiritueux'] + $out;
        }
        $here = $same->filter(fn (Category $c) => $c->parent_id === $type->id)->values();
        if ($here->count() > 1) {
            // Doublon du référentiel dans ce type : signalé, jamais choisi au hasard.
            return ['status' => 'uncertain', 'reason' => 'Plusieurs sous-catégories presque identiques dans ce type'] + $out;
        }
        if ($here->count() === 1) {
            return ['status' => 'exact', 'match' => ['slug' => $here[0]->slug, 'name' => $here[0]->name], 'candidates' => []] + $out;
        }

        return ['status' => $same->isNotEmpty() ? 'homonym' : 'new'] + $out;
    }

    /**
     * Type de spiritueux (catégorie racine) proposé. Un type inconnu est « nouveau » : l'hôte seul peut le créer (décision 0102).
     *
     * @return array{status: string, label: string, match: ?array{slug: string, name: string}, candidates: list<array<string, mixed>>}
     */
    public static function type(string $label): array
    {
        $n = self::normalize($label);
        $out = ['label' => trim($label), 'match' => null, 'candidates' => []];
        $same = Category::query()->whereNull('parent_id')->get(['slug', 'name'])->filter(fn (Category $c) => self::normalize($c->name) === $n)->values();
        if ($same->count() === 1) {
            return ['status' => 'exact', 'match' => ['slug' => $same[0]->slug, 'name' => $same[0]->name]] + $out;
        }

        if ($same->isNotEmpty() || mb_strlen($n) < 2) {
            return ['status' => 'uncertain', 'reason' => 'Plusieurs types presque identiques, ou nom trop court'] + $out;
        }
        $subs = Category::query()->whereNotNull('parent_id')->with('parent:id,name')->get()->filter(fn (Category $c) => self::normalize($c->name) === $n)
            ->map(fn (Category $c) => ['slug' => $c->slug, 'name' => $c->name, 'parent' => $c->parent?->name])->values()->all();

        return ['status' => $subs === [] ? 'new' : 'homonym', 'candidates' => $subs] + $out;
    }

    /**
     * Mot-clé (descripteur) proposé.
     *
     * @return array{status: string, label: string, match: ?array{id: int, label: string}, candidates: list<array{id: int, label: string}>}
     */
    public static function tag(string $label): array
    {
        $n = self::normalize($label);
        $out = ['label' => trim($label), 'match' => null, 'candidates' => []];
        if (mb_strlen($n) < 2) {
            return ['status' => 'uncertain'] + $out;
        }
        $tags = Tag::query()->get(['id', 'label']);
        $exact = $tags->filter(fn (Tag $t) => self::normalize($t->label) === $n)->values();
        $syn = TagSynonym::query()->with('tag:id,label')->get()->filter(fn (TagSynonym $s) => self::normalize($s->term) === $n)
            ->pluck('tag')->filter()->unique('id')->values();
        if ($exact->count() > 1) {
            // Doublon existant du référentiel : signalé, jamais choisi au hasard.
            return ['status' => 'uncertain', 'reason' => 'Plusieurs mots-clés presque identiques', 'candidates' => $exact->map(fn (Tag $t) => ['id' => $t->id, 'label' => $t->label])->all()] + $out;
        }
        if ($exact->count() === 1) {
            // Un terme qui est à la fois un mot-clé et le synonyme d'un AUTRE mot-clé est ambigu : rien n'est réutilisé.
            $others = $syn->filter(fn (Tag $t) => $t->id !== $exact[0]->id);
            if ($others->isNotEmpty()) {
                return ['status' => 'uncertain', 'reason' => 'Mot-clé qui est aussi le synonyme d’un autre', 'candidates' => $exact->merge($others)->map(fn (Tag $t) => ['id' => $t->id, 'label' => $t->label])->values()->all()] + $out;
            }

            return ['status' => 'exact', 'match' => ['id' => $exact[0]->id, 'label' => $exact[0]->label]] + $out;
        }
        if ($syn->count() === 1) {
            return ['status' => 'synonym', 'match' => ['id' => $syn[0]->id, 'label' => $syn[0]->label]] + $out;
        }
        if ($syn->count() > 1) {
            return ['status' => 'uncertain', 'candidates' => $syn->map(fn (Tag $t) => ['id' => $t->id, 'label' => $t->label])->all()] + $out;
        }
        $near = [];
        foreach (self::ASSOCIATIONS as [$a, $b]) {
            $other = $n === $a ? $b : ($n === $b ? $a : null);
            if ($other !== null) {
                foreach ($tags as $t) {
                    if (self::normalize($t->label) === $other) {
                        $near[] = ['id' => $t->id, 'label' => $t->label];
                    }
                }
            }
        }

        return ['status' => $near ? 'associated' : 'new', 'candidates' => $near] + $out;
    }

    /**
     * Incohérences du référentiel existant : signalées seulement, jamais fusionnées ni modifiées.
     *
     * @return list<array{code: string, label: string, items: list<string>}>
     */
    public static function inconsistencies(): array
    {
        $out = [];
        $tags = Tag::query()->orderBy('label')->get(['id', 'label']);
        foreach ($tags->groupBy(fn (Tag $t) => self::normalize($t->label))->filter(fn ($g) => $g->count() > 1) as $g) {
            $out[] = ['code' => 'tag_duplicate', 'label' => 'Mots-clés presque identiques', 'items' => $g->pluck('label')->all()];
        }
        $byNorm = $tags->keyBy(fn (Tag $t) => self::normalize($t->label));
        $synonyms = TagSynonym::query()->with('tag:id,label')->get();
        foreach ($synonyms as $s) {
            $owner = $byNorm->get(self::normalize($s->term));
            if ($owner && $owner->id !== $s->tag_id) {
                $out[] = ['code' => 'synonym_is_tag', 'label' => 'Synonyme qui est aussi un autre mot-clé', 'items' => ["{$s->term} → {$s->tag?->label}", $owner->label]];
            }
        }
        foreach ($synonyms->groupBy(fn (TagSynonym $s) => self::normalize($s->term))->filter(fn ($g) => $g->pluck('tag_id')->unique()->count() > 1) as $g) {
            $out[] = ['code' => 'synonym_ambiguous', 'label' => 'Synonyme rattaché à plusieurs mots-clés', 'items' => $g->map(fn ($s) => "{$s->term} → {$s->tag?->label}")->values()->all()];
        }
        $cats = Category::query()->orderBy('sort_order')->get(['id', 'parent_id', 'name']);
        $types = $cats->whereNull('parent_id')->keyBy(fn (Category $c) => self::normalize($c->name));
        foreach ($cats->whereNotNull('parent_id') as $c) {
            if ($types->has(self::normalize($c->name))) {
                $out[] = ['code' => 'subcategory_is_type', 'label' => 'Sous-catégorie qui porte le nom d’un type de spiritueux', 'items' => [$c->name]];
            }
        }
        foreach ($cats->whereNotNull('parent_id')->groupBy(fn (Category $c) => $c->parent_id.'|'.self::normalize($c->name))->filter(fn ($g) => $g->count() > 1) as $g) {
            $out[] = ['code' => 'subcategory_duplicate', 'label' => 'Sous-catégories presque identiques dans un même type', 'items' => $g->pluck('name')->all()];
        }

        return $out;
    }
}
