<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Tag;
use App\Reference\ClassificationSuggester;
use App\Reference\ReferenceMatcher;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Classement contrôlé d'une fiche (lot 9B, décision 0049) : propositions (moteur simulé), réutilisation d'une
 * notion existante seulement si elle correspond exactement, création explicite et justifiée sinon. Le serveur
 * refait toujours la correspondance : une création qui doublonnerait une notion existante est refusée.
 */
class ClassificationController extends Controller
{
    public function suggest(Bottle $bottle): JsonResponse
    {
        return response()->json(['classement' => ClassificationSuggester::suggest($bottle->load('category'))]);
    }

    public function match(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', 'string', Rule::exists('categories', 'slug')->whereNull('parent_id')],
            'subcategory' => ['nullable', 'string', 'max:80'],
            'tags' => ['nullable', 'array', 'max:20'],
            'tags.*' => ['string', 'max:60'],
        ]);
        $type = Category::query()->where('slug', $data['category'])->firstOrFail();

        return response()->json([
            'subcategory' => isset($data['subcategory']) ? ReferenceMatcher::subcategory($data['subcategory'], $type) : null,
            'tags' => array_map(fn ($t) => ReferenceMatcher::tag($t), $data['tags'] ?? []),
        ]);
    }

    public function inconsistencies(): JsonResponse
    {
        return response()->json(['incoherences' => ReferenceMatcher::inconsistencies()]);
    }

    /**
     * Applique UNE proposition à la fiche, après décision explicite :
     * - `reuse` : notion existante désignée, qui doit correspondre exactement (ou être le synonyme déclaré) ;
     * - `create` : notion nouvelle, justification obligatoire ; refus si une notion exacte existe déjà, et
     *   confirmation explicite si une notion voisine existe (association, jamais équivalence).
     */
    public function apply(Request $request, Bottle $bottle): JsonResponse
    {
        $data = $request->validate([
            'kind' => ['required', Rule::in(['category', 'subcategory', 'tag'])],
            'label' => ['required', 'string', 'max:80'],
            'action' => ['required', Rule::in(['reuse', 'create'])],
            'justification' => ['nullable', 'string', 'max:300'],
            'confirm_distinct' => ['sometimes', 'boolean'],
            'replace' => ['sometimes', 'boolean'],
        ]);
        $bottle->load('category');
        abort_if($data['kind'] === 'tag' && mb_strlen($data['label']) > 60, 422, 'Mot-clé trop long (60 caractères au plus).');

        return DB::transaction(function () use ($bottle, $data) {
            $m = match ($data['kind']) {
                'category' => ReferenceMatcher::type($data['label']),
                'subcategory' => ReferenceMatcher::subcategory($data['label'], $bottle->category),
                default => ReferenceMatcher::tag($data['label']),
            };
            if ($data['kind'] === 'category') {
                // Le type d'une fiche enregistrée se change dans « Modifier » ; ici, seulement pendant la revue d'un ajout.
                if ($bottle->draft_source === null) {
                    return response()->json(['message' => 'Le type d’une fiche enregistrée se change dans « Modifier ».'], 422);
                }
                if ($data['action'] !== 'reuse') {
                    return response()->json(['message' => 'Les types de spiritueux sont fixes : aucun n’est créé ici.', 'correspondance' => $m], 422);
                }
            }
            if ($data['action'] === 'reuse') {
                if (! in_array($m['status'], ['exact', 'synonym'], true) || ! $m['match']) {
                    return response()->json(['message' => 'Aucune notion existante ne correspond exactement : rien n’est réutilisé.', 'correspondance' => $m], 409);
                }
                $target = $m['match'];
            } else {
                if (in_array($m['status'], ['exact', 'synonym'], true)) {
                    return response()->json(['message' => '« '.($m['match']['label'] ?? $m['match']['name']).' » existe déjà : réutilisez-le plutôt que d’en créer un doublon.', 'correspondance' => $m], 409);
                }
                if ($m['status'] === 'incompatible') {
                    return response()->json(['message' => 'C’est un type de spiritueux, pas une classification de ce type : rien n’est créé.', 'correspondance' => $m], 422);
                }
                if ($m['status'] === 'uncertain') {
                    return response()->json(['message' => 'Notion incertaine : rien n’est créé, le classement n’est pas forcé.', 'correspondance' => $m], 422);
                }
                if ($m['status'] === 'associated' && ! ($data['confirm_distinct'] ?? false)) {
                    return response()->json(['message' => 'Une notion voisine existe : confirmez qu’il s’agit bien d’une notion distincte.', 'correspondance' => $m], 409);
                }
                $why = trim((string) ($data['justification'] ?? ''));
                if (mb_strlen($why) < 10) {
                    return response()->json(['message' => 'Justification requise (10 caractères au moins) pour créer une notion.', 'errors' => ['justification' => ['Justification requise.']]], 422);
                }
                $target = $data['kind'] === 'tag' ? $this->createTag($data['label'], $why) : $this->createSubcategory($data['label'], $bottle->category, $why);
            }

            // Une valeur déjà présente n'est remplacée que sur choix explicite (`replace`).
            // Exception (et non réponse) : la transaction est annulée, une notion tout juste créée comprise.
            $replaceNeeded = fn (?string $current) => throw new HttpResponseException(response()->json([
                'message' => "La fiche a déjà « {$current} » : confirmez le remplacement.", 'code' => 'replace_required', 'current' => $current,
            ], 409));
            if ($data['kind'] === 'category') {
                $cat = Category::query()->where('slug', $target['slug'])->whereNull('parent_id')->firstOrFail();
                if ($cat->id !== $bottle->category_id && ! ($data['replace'] ?? false)) {
                    $replaceNeeded($bottle->category?->name);
                }
                $bottle->load('subcategory');
                $clear = $bottle->subcategory && $bottle->subcategory->parent_id !== $cat->id;
                $bottle->forceFill(['category_id' => $cat->id] + ($clear ? ['subcategory_id' => null] : []))->save();
            } elseif ($data['kind'] === 'subcategory') {
                $sub = Category::query()->where('slug', $target['slug'])->firstOrFail();
                abort_if($sub->parent_id !== $bottle->category_id, 422, 'Sous-catégorie d’un autre type de spiritueux.');
                $bottle->load('subcategory');
                if ($bottle->subcategory_id !== null && $bottle->subcategory_id !== $sub->id && ! ($data['replace'] ?? false)) {
                    $replaceNeeded($bottle->subcategory?->name);
                }
                $bottle->forceFill(['subcategory_id' => $sub->id])->save();
            } else {
                $bottle->tags()->syncWithoutDetaching([$target['id']]);
                $bottle->touch();
            }
            AuditLog::record('bottle.classification_applied', $bottle, ['kind' => $data['kind'], 'action' => $data['action'], 'status' => $m['status'], 'label' => trim($data['label'])]);

            return response()->json(['applied' => $target, 'status' => $m['status']]);
        });
    }

    /** @return array{id: int, label: string} */
    private function createTag(string $label, string $why): array
    {
        $tag = Tag::query()->create(['label' => trim($label)]);
        AuditLog::record('tag.created', null, ['label' => $tag->label, 'justification' => $why]);

        return ['id' => $tag->id, 'label' => $tag->label];
    }

    /** @return array{slug: string, name: string} */
    private function createSubcategory(string $label, Category $type, string $why): array
    {
        $base = Str::slug($type->slug.'-'.$label);
        abort_if($base === '', 422, 'Nom de sous-catégorie invalide.');
        $slug = $base;
        for ($i = 2; Category::query()->where('slug', $slug)->exists(); $i++) {
            $slug = "$base-$i";
        }
        $c = Category::query()->create(['name' => trim($label), 'slug' => $slug, 'parent_id' => $type->id, 'sort_order' => (int) Category::query()->max('sort_order') + 1]);
        AuditLog::record('category.created', $c, ['slug' => $slug, 'justification' => $why]);

        return ['slug' => $c->slug, 'name' => $c->name];
    }
}
