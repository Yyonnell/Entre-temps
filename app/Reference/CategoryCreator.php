<?php

namespace App\Reference;

use App\Models\AuditLog;
use App\Models\Category;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Création d'un type d'alcool ou d'une sous-catégorie, toujours sur un geste de l'hôte (décision 0102). Le contrôle
 * du doublon est refait ici, catégories verrouillées, au moment d'écrire : deux validations simultanées ne créent
 * qu'une notion. Une création proposée par Charles (avec justification) est refusée si le nom existe déjà dans un autre type.
 */
final class CategoryCreator
{
    public static function create(string $label, ?Category $parent, ?string $why = null): Category
    {
        $label = trim($label);
        $norm = ReferenceMatcher::normalize($label);

        return DB::transaction(function () use ($label, $norm, $parent, $why) {
            $all = Category::query()->lockForUpdate()->get(['id', 'parent_id', 'slug', 'name', 'sort_order']);
            $same = $all->filter(fn (Category $c) => ReferenceMatcher::normalize($c->name) === $norm);
            $twin = $same->first(fn (Category $c) => $c->parent_id === $parent?->id);
            abort_if($twin !== null, 409, "« {$twin?->name} » existe déjà à ce niveau.");
            // Un type de spiritueux n'est jamais la sous-catégorie d'un autre type (revue ChatGPT 1/2, PR 72).
            abort_if($parent && $same->contains(fn (Category $c) => $c->parent_id === null), 422, 'C’est un type de spiritueux, pas une classification de ce type.');
            if (! $parent && $why !== null && $same->isNotEmpty()) {
                $in = $all->firstWhere('id', $same->first()->parent_id)?->name;
                abort(409, "« {$same->first()->name} » est déjà une sous-catégorie de « {$in} » : rien n’est créé.");
            }
            $base = Str::slug(($parent ? $parent->slug.'-' : '').$label);
            abort_if($norm === '' || $base === '', 422, 'Nom de catégorie invalide.');
            $slug = $base;
            for ($i = 2; $all->contains('slug', $slug); $i++) {
                $slug = "$base-$i";
            }
            $category = Category::query()->create(['name' => $label, 'slug' => $slug, 'parent_id' => $parent?->id, 'sort_order' => (int) $all->max('sort_order') + 1]);
            AuditLog::record('category.created', $category, ['slug' => $slug] + ($why === null ? [] : ['justification' => $why]));

            return $category;
        });
    }
}
