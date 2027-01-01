<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\Category;
use App\Models\Tag;
use App\Models\TagSynonym;
use App\Models\User;
use App\Reference\ReferenceMatcher;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lot 9B (décision 0049) : référentiel contrôlé. Réutilisation exacte seulement, notions voisines
 * signalées sans équivalence, création explicite et justifiée, incohérences signalées sans correction.
 */
class ReferenceClassificationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Bottle $bottle;

    private Category $whisky;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(ReferenceDataSeeder::class);
        $this->admin = $this->makeAdmin();
        $this->whisky = Category::query()->where('slug', 'whisky')->firstOrFail();
        $rhum = Category::query()->where('slug', 'rhum')->firstOrFail();
        Category::query()->create(['name' => 'Single malt', 'slug' => 'whisky-single-malt', 'parent_id' => $this->whisky->id]);
        Category::query()->create(['name' => 'Agricole', 'slug' => 'rhum-agricole', 'parent_id' => $rhum->id]);
        $tourbe = Tag::query()->create(['label' => 'Tourbé']);
        Tag::query()->create(['label' => 'Vanille']);
        TagSynonym::query()->create(['tag_id' => $tourbe->id, 'term' => 'peaty']);
        $this->bottle = Bottle::query()->create([
            'uuid' => (string) Str::uuid7(), 'category_id' => $this->whisky->id, 'name' => 'Glen Fictif Single Malts 12',
            'description' => 'Notes de vanille et d’agrumes, un côté fumé et peaty, très agricole.',
        ]);
    }

    private function apply(array $body)
    {
        return $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/classement", $body);
    }

    public function test_matching_distinguishes_exact_synonym_neighbour_homonym_incompatible_and_new(): void
    {
        $this->assertSame('exact', ReferenceMatcher::subcategory('single-malts', $this->whisky)['status']);
        $this->assertSame('homonym', ReferenceMatcher::subcategory('Agricole', $this->whisky)['status'], 'même nom, autre type : jamais réutilisé');
        $this->assertSame('incompatible', ReferenceMatcher::subcategory('Rhum', $this->whisky)['status'], 'un type n’est pas une classification');
        $this->assertSame('new', ReferenceMatcher::subcategory('Blended malt', $this->whisky)['status']);
        $this->assertSame('uncertain', ReferenceMatcher::subcategory(' - ', $this->whisky)['status']);

        $this->assertSame(['exact', 'Tourbé'], [ReferenceMatcher::tag('tourbe')['status'], ReferenceMatcher::tag('tourbe')['match']['label']]);
        $this->assertSame(['synonym', 'Tourbé'], [ReferenceMatcher::tag('Peaty')['status'], ReferenceMatcher::tag('Peaty')['match']['label']]);
        $fume = ReferenceMatcher::tag('Fumé');
        $this->assertSame('associated', $fume['status'], 'fumé ≠ tourbé : association possible, jamais équivalence');
        $this->assertNull($fume['match']);
        $this->assertSame(['Tourbé'], array_column($fume['candidates'], 'label'));
        $this->assertSame('new', ReferenceMatcher::tag('Agrumes')['status']);

        // La recherche exacte (correspondance) est distincte des suggestions.
        $r = $this->actingAs($this->admin)->postJson('/gestion/api/collection/referentiel/correspondance', ['category' => 'whisky', 'subcategory' => 'Agricole', 'tags' => ['peaty', 'fumé']])->assertOk();
        $this->assertSame(['homonym', 'synonym', 'associated'], [$r->json('subcategory.status'), $r->json('tags.0.status'), $r->json('tags.1.status')]);
        $s = $this->actingAs($this->admin)->getJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/classement")->assertOk()->json('classement');
        $this->assertStringContainsString('simulé', $s['source']);
        $this->assertContains('exact', array_column($s['subcategories'], 'status'));
        foreach (['exact', 'synonym', 'associated', 'new'] as $status) {
            $this->assertContains($status, array_column($s['tags'], 'status'));
        }
    }

    public function test_reuse_applies_only_an_exact_notion_and_never_changes_the_referential(): void
    {
        $counts = [Category::query()->count(), Tag::query()->count()];
        $this->apply(['kind' => 'subcategory', 'label' => 'Single malts', 'action' => 'reuse'])->assertOk()->assertJsonPath('applied.slug', 'whisky-single-malt');
        $this->assertSame('whisky-single-malt', $this->bottle->fresh()->subcategory->slug);
        $this->apply(['kind' => 'tag', 'label' => 'peaty', 'action' => 'reuse'])->assertOk()->assertJsonPath('applied.label', 'Tourbé');
        $this->assertSame(['Tourbé'], $this->bottle->tags()->pluck('label')->all());
        // Homonyme d'un autre type, voisin, nouveau : jamais réutilisés.
        $this->apply(['kind' => 'subcategory', 'label' => 'Agricole', 'action' => 'reuse'])->assertStatus(409);
        $this->apply(['kind' => 'tag', 'label' => 'Fumé', 'action' => 'reuse'])->assertStatus(409);
        $this->apply(['kind' => 'tag', 'label' => 'Agrumes', 'action' => 'reuse'])->assertStatus(409);
        $this->assertSame($counts, [Category::query()->count(), Tag::query()->count()]);
    }

    public function test_creation_is_explicit_justified_never_duplicated_and_refused_when_incompatible(): void
    {
        $why = 'Classification courante des whiskies.';
        // Validation refusée (pas de justification) : rien n'est créé.
        $this->apply(['kind' => 'subcategory', 'label' => 'Blended malt', 'action' => 'create'])->assertUnprocessable();
        $this->assertFalse(Category::query()->where('name', 'Blended malt')->exists());
        // Création justifiée, puis répétée : la seconde est refusée (doublon), même écrite autrement.
        $this->apply(['kind' => 'subcategory', 'label' => 'Blended malt', 'action' => 'create', 'justification' => $why])->assertOk();
        $this->apply(['kind' => 'subcategory', 'label' => 'blended-malts', 'action' => 'create', 'justification' => $why])->assertStatus(409);
        $this->assertSame(1, Category::query()->where('parent_id', $this->whisky->id)->where('name', 'Blended malt')->count());
        $this->assertDatabaseHas('audit_log', ['action' => 'category.created']);
        // Un type de spiritueux n'est jamais créé comme sous-catégorie ; une notion incertaine n'est pas forcée.
        $this->apply(['kind' => 'subcategory', 'label' => 'Rhum', 'action' => 'create', 'justification' => $why])->assertUnprocessable();
        $this->apply(['kind' => 'tag', 'label' => '--', 'action' => 'create', 'justification' => $why])->assertUnprocessable();
        // Homonyme d'un autre type : création possible, distincte, sous le bon type.
        // La fiche a déjà « Blended malt » : sans choix explicite, rien n'est remplacé ni créé (transaction annulée).
        $this->apply(['kind' => 'subcategory', 'label' => 'Agricole', 'action' => 'create', 'justification' => 'Usage local, distinct du rhum agricole.'])
            ->assertStatus(409)->assertJsonPath('code', 'replace_required')->assertJsonPath('current', 'Blended malt');
        $this->assertSame(1, Category::query()->where('name', 'Agricole')->count());
        $this->apply(['kind' => 'subcategory', 'label' => 'Agricole', 'action' => 'create', 'justification' => 'Usage local, distinct du rhum agricole.', 'replace' => true])->assertOk();
        $this->assertSame(2, Category::query()->where('name', 'Agricole')->count());
        $this->assertSame($this->whisky->id, $this->bottle->fresh()->subcategory->parent_id);

        // Mot-clé voisin : confirmation explicite exigée ; jamais confondu avec Tourbé.
        $this->apply(['kind' => 'tag', 'label' => 'Fumé', 'action' => 'create', 'justification' => $why])->assertStatus(409);
        $this->apply(['kind' => 'tag', 'label' => 'Fumé', 'action' => 'create', 'justification' => 'Fumée de bois, pas de tourbe.', 'confirm_distinct' => true])->assertOk();
        $this->assertSame(['Fumé', 'Tourbé', 'Vanille'], Tag::query()->orderBy('label')->pluck('label')->all());
        $this->apply(['kind' => 'tag', 'label' => 'fume', 'action' => 'create', 'justification' => $why, 'confirm_distinct' => true])->assertStatus(409);
        $this->apply(['kind' => 'tag', 'label' => 'peaty', 'action' => 'create', 'justification' => $why])->assertStatus(409);
        $this->assertSame(3, Tag::query()->count());
    }

    public function test_ambiguous_or_incompatible_matches_are_refused_without_any_change(): void
    {
        // Doublon normalisé dans le même type, type racine aussi présent comme sous-catégorie, mot-clé qui est
        // aussi le synonyme d'un autre : la correspondance est incertaine ou incompatible, rien n'est réutilisé.
        Category::query()->create(['name' => 'Single-malt', 'slug' => 'whisky-single-malt-bis', 'parent_id' => $this->whisky->id]);
        Category::query()->create(['name' => 'Gin', 'slug' => 'whisky-gin', 'parent_id' => $this->whisky->id]);
        $vanille = Tag::query()->where('label', 'Vanille')->first();
        TagSynonym::query()->create(['tag_id' => $vanille->id, 'term' => 'Tourbé']);
        $this->assertSame('uncertain', ReferenceMatcher::subcategory('single malt', $this->whisky)['status']);
        $this->assertSame('incompatible', ReferenceMatcher::subcategory('Gin', $this->whisky)['status']);
        $this->assertSame('uncertain', ReferenceMatcher::tag('tourbé')['status']);
        $before = [DB::table('categories')->orderBy('id')->get()->toArray(), DB::table('tags')->orderBy('id')->get()->toArray(), DB::table('bottle_tag')->get()->toArray(), $this->bottle->fresh()->toArray()];
        foreach ([
            ['kind' => 'subcategory', 'label' => 'Single malt', 'action' => 'reuse'],
            ['kind' => 'subcategory', 'label' => 'Gin', 'action' => 'reuse'],
            ['kind' => 'tag', 'label' => 'Tourbé', 'action' => 'reuse'],
            ['kind' => 'subcategory', 'label' => 'Single malt', 'action' => 'create', 'justification' => 'Une justification longue.'],
            ['kind' => 'tag', 'label' => 'Tourbé', 'action' => 'create', 'justification' => 'Une justification longue.'],
        ] as $body) {
            $this->assertContains($this->apply($body)->status(), [409, 422], json_encode($body));
        }
        $this->assertEquals($before, [DB::table('categories')->orderBy('id')->get()->toArray(), DB::table('tags')->orderBy('id')->get()->toArray(), DB::table('bottle_tag')->get()->toArray(), $this->bottle->fresh()->toArray()]);
        // Création manuelle : une sous-catégorie ne porte pas le nom d'un type.
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/categories', ['label' => 'Cognac', 'parent' => 'whisky'])->assertUnprocessable();
    }

    public function test_two_creations_of_the_same_notion_give_a_single_notion(): void
    {
        // Les écritures de gestion sont sérialisées (verrou commun) : la seconde demande voit la première et est refusée.
        $other = Bottle::query()->create(['uuid' => (string) Str::uuid7(), 'category_id' => $this->whisky->id, 'name' => 'Autre fictive']);
        $body = ['kind' => 'tag', 'label' => 'Agrumes', 'action' => 'create', 'justification' => 'Descripteur fréquent des gins.'];
        $this->apply($body)->assertOk();
        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$other->uuid}/classement", $body)->assertStatus(409);
        $this->actingAs($this->admin)->postJson("/gestion/api/collection/bottles/{$other->uuid}/classement", ['action' => 'reuse'] + $body)->assertOk();
        $this->assertSame(1, Tag::query()->where('label', 'Agrumes')->count());
        $this->assertContains('serialize.writes', app('router')->getRoutes()->match(request()->create("/gestion/api/collection/bottles/{$other->uuid}/classement", 'POST'))->gatherMiddleware());
    }

    public function test_type_is_proposed_during_an_addition_only_and_existing_values_are_kept_without_choice(): void
    {
        $draft = Bottle::query()->create([
            'uuid' => (string) Str::uuid7(), 'category_id' => $this->whisky->id, 'subcategory_id' => Category::query()->where('slug', 'whisky-single-malt')->value('id'),
            'name' => 'Rhum fictif agricole', 'draft_source' => 'photo_ia',
        ]);
        $s = $this->actingAs($this->admin)->getJson("/gestion/api/collection/bottles/{$draft->uuid}/classement")->assertOk()->json('classement');
        $this->assertSame(['Rhum', 'exact'], [$s['types'][0]['label'], $s['types'][0]['status']]);
        $url = "/gestion/api/collection/bottles/{$draft->uuid}/classement";
        $this->actingAs($this->admin)->postJson($url, ['kind' => 'category', 'label' => 'Rhum', 'action' => 'reuse'])->assertStatus(409)->assertJsonPath('current', 'Whisky');
        $this->assertSame($this->whisky->id, $draft->fresh()->category_id);
        $this->actingAs($this->admin)->postJson($url, ['kind' => 'category', 'label' => 'Rhum', 'action' => 'reuse', 'replace' => true])->assertOk();
        $fresh = $draft->fresh();
        $this->assertSame('rhum', $fresh->category->slug);
        $this->assertNull($fresh->subcategory_id, 'la sous-catégorie du whisky ne suit pas vers le rhum');
        // Deux types cités (dont celui de la fiche) : aucun type n'est présenté comme unique.
        $two = Bottle::query()->create(['uuid' => (string) Str::uuid7(), 'category_id' => $this->whisky->id, 'name' => 'Whisky fini en fût de rhum', 'draft_source' => 'photo_ia']);
        $t = $this->actingAs($this->admin)->getJson("/gestion/api/collection/bottles/{$two->uuid}/classement")->assertOk()->json('classement.types');
        $this->assertSame('uncertain', $t[0]['status']);
        $this->assertNull($t[0]['match']);
        // Fiche enregistrée (hors ajout) : le type se change dans « Modifier ».
        $this->apply(['kind' => 'category', 'label' => 'Rhum', 'action' => 'reuse', 'replace' => true])->assertUnprocessable();
        $this->assertSame($this->whisky->id, $this->bottle->fresh()->category_id);
    }

    public function test_existing_inconsistencies_are_reported_but_never_fixed(): void
    {
        Tag::query()->create(['label' => 'Tourbé !']);
        $vanille = Tag::query()->where('label', 'Vanille')->first();
        TagSynonym::query()->create(['tag_id' => $vanille->id, 'term' => 'Tourbé']);
        Category::query()->create(['name' => 'Gin', 'slug' => 'whisky-gin', 'parent_id' => $this->whisky->id]);
        $before = [DB::table('tags')->orderBy('id')->get()->toArray(), DB::table('tag_synonyms')->orderBy('id')->get()->toArray(), DB::table('categories')->orderBy('id')->get()->toArray()];

        $codes = collect($this->actingAs($this->admin)->getJson('/gestion/api/collection/referentiel/incoherences')->assertOk()->json('incoherences'))->pluck('code')->all();
        foreach (['tag_duplicate', 'synonym_is_tag', 'subcategory_is_type'] as $code) {
            $this->assertContains($code, $codes);
        }
        $this->assertEquals($before, [DB::table('tags')->orderBy('id')->get()->toArray(), DB::table('tag_synonyms')->orderBy('id')->get()->toArray(), DB::table('categories')->orderBy('id')->get()->toArray()]);
        // Doublon existant : la correspondance reste incertaine, rien n'est choisi au hasard.
        $this->assertSame('uncertain', ReferenceMatcher::tag('Tourbé')['status']);
    }

    public function test_manual_category_creation_also_refuses_a_duplicate_notion(): void
    {
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/categories', ['label' => 'single-malts', 'parent' => 'whisky'])->assertStatus(409);
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/categories', ['label' => 'RHUM'])->assertStatus(409);
        $this->actingAs($this->admin)->postJson('/gestion/api/collection/categories', ['label' => 'Single malt', 'parent' => 'rhum'])->assertCreated();
        $this->assertSame(2, Category::query()->where('name', 'Single malt')->count());
    }

    public function test_a_new_type_proposed_during_an_addition_is_created_only_on_explicit_approval(): void
    {
        $draft = Bottle::query()->create([
            'uuid' => (string) Str::uuid7(), 'category_id' => $this->whisky->id, 'subcategory_id' => Category::query()->where('slug', 'whisky-single-malt')->value('id'),
            'name' => 'Pisco fictif des Andes', 'draft_source' => 'photo_ia',
        ]);
        $url = "/gestion/api/collection/bottles/{$draft->uuid}/classement";
        $before = Category::query()->count();
        $t = $this->actingAs($this->admin)->getJson($url)->assertOk()->json('classement.types.0');
        $this->assertSame(['Pisco', 'new'], [$t['label'], $t['status']]);
        $this->assertGreaterThanOrEqual(10, mb_strlen($t['justification']), 'la raison est fournie, l’hôte n’a pas à l’écrire');
        $this->assertSame($before, Category::query()->count(), 'proposer ne crée rien');
        $body = ['kind' => 'category', 'label' => 'Pisco', 'action' => 'create', 'justification' => $t['justification']];
        // Sans raison, ou sans accord pour remplacer le type actuel : rien n'est créé.
        $this->postJson($url, ['justification' => ''] + $body)->assertUnprocessable();
        $this->postJson($url, $body)->assertStatus(409)->assertJsonPath('code', 'replace_required');
        $this->assertSame($before, Category::query()->count());
        $this->postJson($url, $body + ['replace' => true])->assertOk()->assertJsonPath('applied.slug', 'pisco');
        $fresh = $draft->fresh();
        $this->assertSame('pisco', $fresh->category->slug);
        $this->assertNull($fresh->category->parent_id);
        $this->assertNull($fresh->subcategory_id);
        // Doublon normalisé, nom déjà pris comme sous-catégorie, fiche enregistrée : refusés.
        $this->postJson($url, ['label' => 'PISCOS'] + $body + ['replace' => true])->assertStatus(409);
        $this->postJson($url, ['label' => 'Single malts'] + $body + ['replace' => true])->assertStatus(409);
        $this->apply($body + ['replace' => true])->assertUnprocessable();
        $this->assertSame($before + 1, Category::query()->count());
    }

    public function test_a_category_proposed_by_charles_keeps_its_reason_and_never_duplicates_a_subcategory(): void
    {
        $url = '/gestion/api/collection/categories';
        $why = 'L’étiquette dit « Aquavit », absent des types existants.';
        $this->actingAs($this->admin)->postJson($url, ['label' => 'Aquavit', 'justification' => $why])->assertCreated()->assertJsonPath('created', 'aquavit');
        $this->assertSame($why, AuditLog::query()->where('action', 'category.created')->latest('id')->first()->context['justification'] ?? null);
        $this->postJson($url, ['label' => 'aquavits', 'justification' => $why])->assertStatus(409);
        $this->postJson($url, ['label' => 'Single malt', 'justification' => $why])->assertStatus(409);
        $this->postJson($url, ['label' => 'Genièvre', 'justification' => 'court'])->assertUnprocessable();
        // Une sous-catégorie compte ses propres références.
        $sub = Category::query()->where('slug', 'whisky-single-malt')->firstOrFail();
        $this->bottle->forceFill(['category_id' => $this->whisky->id, 'subcategory_id' => $sub->id])->save();
        $n = collect($this->getJson('/gestion/api/collection/meta')->json('categories'))->firstWhere('key', 'whisky-single-malt')['bottles'];
        $this->assertSame(Bottle::query()->where('subcategory_id', $sub->id)->count(), $n);
    }

    public function test_admin_only(): void
    {
        $this->app['auth']->forgetGuards();
        $this->getJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/classement")->assertUnauthorized();
        $this->postJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/classement", ['kind' => 'tag', 'label' => 'x', 'action' => 'create'])->assertUnauthorized();
        $this->getJson('/gestion/api/collection/referentiel/incoherences')->assertUnauthorized();
    }
}
