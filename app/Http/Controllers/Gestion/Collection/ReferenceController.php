<?php

namespace App\Http\Controllers\Gestion\Collection;

use App\Advice\TastingSignals;
use App\Hosts\CurrentHost;
use App\Http\Controllers\Card\CardCatalogController;
use App\Http\Controllers\Controller;
use App\Models\AromaFamily;
use App\Models\AuditLog;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Setting;
use App\Models\Tag;
use App\Models\TagSynonym;
use App\Reference\CategoryCreator;
use App\Support\CategoryFields;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * « Plus » : réglages globaux de visibilité, aperçu invité, données de référence
 * (catégories, mots-clés, synonymes).
 */
class ReferenceController extends Controller
{
    public const SETTINGS = ['show_owner_scores', 'show_owner_comments'];

    /** Tout ce dont le formulaire et la liste ont besoin. */
    public function meta(): JsonResponse
    {
        // Une sous-catégorie a ses propres références, comptées par leur sous-catégorie.
        $inSub = Bottle::query()->whereNotNull('subcategory_id')->selectRaw('subcategory_id, COUNT(*) AS n')->groupBy('subcategory_id')->pluck('n', 'subcategory_id');

        return response()->json([
            'categories' => Category::query()->with('parent:id,slug')->withCount('bottles')->orderBy('sort_order')->orderBy('name')->get()
                ->map(fn (Category $c) => [
                    'key' => $c->slug, 'label' => $c->name, 'parent' => $c->parent?->slug,
                    'bottles' => $c->parent_id === null ? $c->bottles_count : (int) ($inSub[$c->id] ?? 0),
                ])->values(),
            'axes' => Axis::query()->orderBy('sort_order')->get(['key', 'label']),
            'families' => AromaFamily::query()->orderBy('sort_order')->get(['key', 'label']),
            'typeFields' => CategoryFields::definitions(),
            'signals' => TastingSignals::catalogue(),
            'tags' => Tag::query()->with(['aromaFamily:id,key', 'synonyms:id,tag_id,term,kind'])->withCount('bottles')->orderBy('label')->get()
                ->map(fn (Tag $t) => [
                    'id' => $t->id, 'label' => $t->label, 'family' => $t->aromaFamily?->key, 'bottles' => $t->bottles_count,
                    'synonyms' => $t->synonyms->map(fn (TagSynonym $s) => ['id' => $s->id, 'term' => $s->term, 'kind' => $s->kind])->values(),
                ])->values(),
        ]);
    }

    /**
     * Ancienne voie (v0.18) des réglages « mes notes / mes commentaires sur la carte » : ce sont ceux de l'hôte
     * principal. Revue ChatGPT de la PR 66 : réservée à l'hôte principal, en lecture comme en écriture ; chaque
     * hôte règle les siens par PUT /gestion/api/hotes/moi.
     */
    private function ownerOnly(): void
    {
        abort_unless(CurrentHost::get()->is_owner, 403, 'Réglage de l’hôte principal : réglez les vôtres dans Paramètres.');
    }

    public function settings(): JsonResponse
    {
        $this->ownerOnly();

        return response()->json(['settings' => $this->currentSettings()]);
    }

    public function updateSettings(Request $request): JsonResponse
    {
        $this->ownerOnly();
        $data = $request->validate(collect(self::SETTINGS)->mapWithKeys(fn ($k) => [$k => ['sometimes', 'boolean']])->all());
        foreach ($data as $key => $value) {
            Setting::put($key, (bool) $value);
            AuditLog::record('setting.updated', null, ['key' => $key, 'value' => (bool) $value]);
        }

        return response()->json(['settings' => $this->currentSettings()]);
    }

    /** Aperçu invité : exactement la réponse de la carte (même contrôleur, même liste blanche). */
    public function preview(Request $request, CardCatalogController $catalog): JsonResponse
    {
        return $catalog->index($request);
    }

    public function storeCategory(Request $request): JsonResponse
    {
        $data = $request->validate([
            'label' => ['required', 'string', 'max:80'],
            'parent' => ['nullable', 'string', Rule::exists('categories', 'slug')->whereNull('parent_id')],
            // Proposition de Charles validée par l'hôte pendant un ajout : sa justification est gardée au journal.
            'justification' => ['sometimes', 'string', 'min:10', 'max:300'],
        ]);
        $parent = isset($data['parent']) ? Category::query()->where('slug', $data['parent'])->first() : null;
        $why = isset($data['justification']) ? trim($data['justification']) : null;
        $created = CategoryCreator::create($data['label'], $parent, $why);
        $meta = $this->meta();

        return $meta->setData(['created' => $created->slug] + (array) $meta->getData())->setStatusCode(201);
    }

    /** Renommer seulement : la clé (slug) reste stable pour l'import et les caractéristiques par type. */
    public function updateCategory(Request $request, Category $category): JsonResponse
    {
        $data = $request->validate(['label' => ['required', 'string', 'max:80'], 'sort_order' => ['sometimes', 'integer', 'min:0', 'max:999']]);
        $category->update(['name' => trim($data['label'])] + (isset($data['sort_order']) ? ['sort_order' => $data['sort_order']] : []));
        AuditLog::record('category.updated', $category);

        return $this->meta();
    }

    public function destroyCategory(Category $category): JsonResponse
    {
        abort_if(
            $category->bottles()->exists() || Category::query()->where('parent_id', $category->id)->exists()
            || Bottle::query()->where('subcategory_id', $category->id)->exists(),
            422, 'Catégorie utilisée : déplacez d\'abord les références.'
        );
        AuditLog::record('category.deleted', $category, ['slug' => $category->slug]);
        $category->delete();

        return $this->meta();
    }

    public function updateTag(Request $request, Tag $tag): JsonResponse
    {
        $data = $request->validate([
            'label' => ['sometimes', 'string', 'min:1', 'max:60', Rule::unique('tags', 'label')->ignore($tag->id)],
            'family' => ['sometimes', 'nullable', Rule::exists('aroma_families', 'key')],
        ]);
        if (array_key_exists('label', $data)) {
            $tag->label = trim($data['label']);
        }
        if (array_key_exists('family', $data)) {
            $tag->aroma_family_id = $data['family'] ? AromaFamily::query()->where('key', $data['family'])->value('id') : null;
        }
        $tag->save();

        return $this->meta();
    }

    /** Supprimer un mot-clé le retire des références (les fiches restent). */
    public function destroyTag(Tag $tag): JsonResponse
    {
        AuditLog::record('tag.deleted', null, ['label' => $tag->label]);
        $tag->delete();

        return $this->meta();
    }

    public function storeSynonym(Request $request, Tag $tag): JsonResponse
    {
        $data = $request->validate([
            'term' => ['required', 'string', 'min:2', 'max:60'],
            'kind' => ['sometimes', Rule::in(TagSynonym::KINDS)],
        ]);
        $term = trim($data['term']);
        abort_if(Str::lower($term) === Str::lower($tag->label), 422, 'Le synonyme doit différer du mot-clé.');
        $synonym = $tag->synonyms()->firstOrCreate(['term' => $term], ['kind' => $data['kind'] ?? TagSynonym::SYNONYM]);
        if (isset($data['kind']) && $synonym->kind !== $data['kind']) {
            $synonym->update(['kind' => $data['kind']]);
        }

        return $this->meta()->setStatusCode(201);
    }

    /** Requalifie un équivalent : vrai synonyme ou association aromatique (lot 6d). */
    public function updateSynonym(Request $request, TagSynonym $synonym): JsonResponse
    {
        $data = $request->validate(['kind' => ['required', Rule::in(TagSynonym::KINDS)]]);
        $synonym->update(['kind' => $data['kind']]);

        return $this->meta();
    }

    public function destroySynonym(TagSynonym $synonym): JsonResponse
    {
        $synonym->delete();

        return $this->meta();
    }

    /** @return array<string, bool> */
    private function currentSettings(): array
    {
        return collect(self::SETTINGS)->mapWithKeys(fn ($k) => [$k => Setting::bool($k)])->all();
    }
}
