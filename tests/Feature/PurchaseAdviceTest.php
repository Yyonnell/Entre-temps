<?php

namespace Tests\Feature;

use App\Advice\TasteProfile;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\OwnerBottleNote;
use App\Models\OwnerRating;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Conseils d'achat (lot 4, socle local) : profil explicable et analyse critique sans recherche externe. */
class PurchaseAdviceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    /** Profils de la démonstration : fruité, boisé, douceur, épices, fumé, intensité, complexité, fraîcheur. */
    private const SIERRA = ['fruite' => 1, 'boise' => 1, 'douceur' => 1, 'epices' => 3, 'fume' => 5, 'intensite' => 4, 'complexite' => 4, 'fraicheur' => 4];

    private const GLEN = ['fruite' => 4, 'boise' => 4, 'douceur' => 3, 'epices' => 2, 'fume' => 0, 'intensite' => 3, 'complexite' => 4, 'fraicheur' => 1];

    private const KUMO = ['fruite' => 4, 'boise' => 2, 'douceur' => 3, 'epices' => 2, 'fume' => 1, 'intensite' => 2, 'complexite' => 4, 'fraicheur' => 3];

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        OwnerRating::query()->create(['bottle_id' => $this->bottle('Sierra de Niebla')->id, 'rated_on' => '2026-11-02', 'score_100' => 60, 'comment' => 'Trop fumé pour moi.']);
    }

    private function bottle(string $name): Bottle
    {
        return Bottle::query()->where('name', $name)->firstOrFail();
    }

    private function analyse(array $body): array
    {
        return $this->actingAs($this->admin)->postJson('/gestion/api/conseils/analyse', $body)->assertOk()->json('analysis');
    }

    public function test_profile_is_explained_includes_archives_and_never_treats_unrated_as_negative(): void
    {
        $this->bottle('Kumo Harmony')->forceFill(['status' => Bottle::STATUS_FINISHED, 'archived_at' => now()])->save();
        $p = $this->actingAs($this->admin)->getJson('/gestion/api/conseils/profil')->assertOk()->json('profile');

        $liked = collect($p['liked'])->pluck('name');
        $this->assertTrue($liked->contains('Kumo Harmony'));
        $this->assertTrue(collect($p['liked'])->firstWhere('name', 'Kumo Harmony')['archived']);
        $this->assertSame(['Sierra de Niebla'], collect($p['disliked'])->pluck('name')->all());
        // Références non évaluées : ni appréciées ni moins appréciées.
        foreach (['Casa Azur Reposado', 'Maison d’Ambre XO'] as $unrated) {
            $this->assertFalse($liked->contains($unrated));
            $this->assertNotContains($unrated, collect($p['disliked'])->pluck('name'));
        }
        $this->assertGreaterThanOrEqual(2, $p['missing']['active_unrated']);
        // Tendance justifiée : le fumé est discret dans les références appréciées, avec les bouteilles citées.
        $fume = collect($p['axes'])->firstWhere('key', 'fume');
        $this->assertSame('plutôt discret', $fume['trend']);
        $this->assertSame([['name' => 'Sierra de Niebla', 'value' => 5]], $fume['disliked']);
        $this->assertContains('Glen d’Or 18 ans', collect($fume['liked'])->pluck('name'));
    }

    public function test_close_to_a_disliked_profile_gets_a_motivated_reserve_and_no_financial_verdict(): void
    {
        $a = $this->analyse(['name' => 'Mezcal fumé de test', 'category' => 'mezcal', 'axes' => self::SIERRA, 'families' => ['fume', 'mineral']]);
        $this->assertSame('À découvrir avant de décider', $a['verdict']);
        $this->assertStringContainsString('Sierra de Niebla (60/100)', implode(' ', $a['counter']));
        $this->assertSame('Aucun prix : pas de verdict financier.', $a['dimensions']['prix']);
        $this->assertStringContainsString('Non documentée', $a['dimensions']['qualite']);
    }

    public function test_redundancy_with_an_active_bottle_is_flagged(): void
    {
        $a = $this->analyse(['name' => 'Autre single malt', 'category' => 'whisky', 'axes' => self::GLEN, 'families' => ['fruite', 'boise', 'gourmand']]);
        $this->assertSame('Peu d’intérêt pour votre collection', $a['verdict']);
        $this->assertStringContainsString('Alerte de redondance', implode(' ', $a['counter']));
        $this->assertSame('risque de doublon', $a['dimensions']['complementarite']);
        $this->assertSame('Glen d’Or 18 ans', $a['similar'][0]['name']);
    }

    public function test_close_to_a_finished_bottle_wanted_again_is_worth_considering(): void
    {
        $kumo = $this->bottle('Kumo Harmony');
        $kumo->forceFill(['status' => Bottle::STATUS_FINISHED, 'archived_at' => now()])->save();
        OwnerBottleNote::query()->updateOrCreate(['bottle_id' => $kumo->id], ['repurchase_intent' => 'yes']);
        $a = $this->analyse(['name' => 'Blend japonais', 'category' => 'whisky', 'axes' => self::KUMO, 'families' => ['fruite', 'floral']]);
        $this->assertSame('À envisager', $a['verdict']);
        $this->assertStringContainsString('intention de rachat', implode(' ', $a['reasons']));
    }

    public function test_insufficient_information_unverified_identity_and_price_without_conclusion(): void
    {
        $a = $this->analyse(['name' => 'Glen d’Or 18 ans', 'price_chf' => 79.9]);
        $this->assertSame('Informations insuffisantes', $a['verdict']);
        $this->assertSame('à confirmer', $a['identity']['status']);
        $this->assertStringContainsString('non vérifié', $a['dimensions']['prix']);
        $this->assertStringContainsString('ne juge pas le prix', $a['dimensions']['prix']);
        $this->assertContains('profil gustatif (aucun axe renseigné)', $a['missing']);
        // Rien n'est écrit : l'analyse ne crée ni bouteille ni évaluation.
        $this->assertSame(8, Bottle::query()->count());
    }

    public function test_admin_only_and_strict_validation(): void
    {
        $this->getJson('/gestion/api/conseils/profil')->assertUnauthorized();
        $this->postJson('/gestion/api/conseils/analyse', ['name' => 'x'])->assertUnauthorized();
        $this->actingAs($this->admin)->postJson('/gestion/api/conseils/analyse', ['name' => 'x', 'axes' => ['inconnu' => 3]])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/gestion/api/conseils/analyse', ['name' => 'x', 'axes' => ['fume' => 9]])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson('/gestion/api/conseils/analyse', ['name' => 'x', 'families' => ['nope']])->assertUnprocessable();
        // Une adresse n'est jamais prise pour un nom (elle n'est pas consultée).
        foreach (['https://exemple.test/offre', ' www.exemple.test/offre'] as $url) {
            $this->actingAs($this->admin)->postJson('/gestion/api/conseils/analyse', ['name' => $url])->assertUnprocessable()->assertJsonValidationErrors('name');
        }
    }

    public function test_other_or_missing_category_is_aromatic_proximity_not_redundancy(): void
    {
        $a = $this->analyse(['name' => 'Rhum au profil de malt', 'category' => 'rhum', 'axes' => self::GLEN, 'families' => ['fruite', 'boise']]);
        $this->assertStringNotContainsString('Alerte de redondance', implode(' ', $a['counter']));
        $this->assertStringContainsString('pas un doublon établi', implode(' ', $a['counter']));
        $this->assertNotSame('risque de doublon', $a['dimensions']['complementarite']);

        $b = $this->analyse(['name' => 'Sans catégorie', 'axes' => self::GLEN]);
        $this->assertStringNotContainsString('Alerte de redondance', implode(' ', $b['counter']));
        $this->assertSame('indéterminée : catégorie non précisée', $b['dimensions']['complementarite']);
        // Type inconnu : aucune bouteille d'un type quelconque n'est présentée comme proche, et l'avis reste réservé.
        $this->assertSame([[], 'À découvrir avant de décider'], [$b['similar'], $b['verdict']]);
        $this->assertStringContainsString('Type de spiritueux non précisé', implode(' ', $b['counter']));
        $this->assertStringNotContainsString('Glen', implode(' ', [...$b['counter'], ...$b['reasons']]));
        // Ni goûts de l'hôte, ni motif personnel ; les faits de la bouteille restent.
        $this->assertNotSame([], $this->analyse(['name' => 'Avec catégorie', 'category' => 'whisky', 'axes' => self::GLEN])['reasons'], 'l’hôte a bien un profil');
        $this->assertSame(['inconnue', 'aucun', [], null], [$b['dimensions']['affinite']['level'], $b['dimensions']['affinite']['scope'], $b['reasons'], $b['goal']]);
        $this->assertSame([], array_filter(array_column($b['scales'], 'host'), fn ($v) => $v !== null));
        $this->assertCount(count(self::GLEN), array_filter(array_column($b['scales'], 'bottle'), fn ($v) => $v !== null));
        // Autre type : jamais dans les bouteilles proches ; les échelles gardent l'inconnu absent.
        $this->assertNotContains('Whisky', array_column($a['similar'], 'category'));
        $this->assertNull(collect($this->analyse(['name' => 'Un axe', 'category' => 'rhum', 'axes' => ['fruite' => 0]])['scales'])->firstWhere('key', 'boise')['bottle']);
        $this->assertSame(0, collect($this->analyse(['name' => 'Un axe', 'category' => 'rhum', 'axes' => ['fruite' => 0]])['scales'])->firstWhere('key', 'fruite')['bottle']);
    }

    public function test_partial_profile_or_family_alone_never_establishes_closeness(): void
    {
        $a = $this->analyse(['name' => 'Parcellaire', 'category' => 'whisky', 'axes' => ['fruite' => 4, 'boise' => 4], 'families' => ['fruite']]);
        $this->assertStringNotContainsString('redondance', implode(' ', $a['counter']));
        $this->assertStringStartsWith('indéterminée : aucune comparaison possible', $a['dimensions']['complementarite']);
        $this->assertNull($a['goal']);
        $this->assertSame([], $a['similar']);
    }

    public function test_high_global_confidence_with_weak_local_evidence_gives_no_strong_verdict(): void
    {
        foreach (['Casa Azur Reposado' => 88, 'Maison d’Ambre XO' => 90] as $name => $score) {
            OwnerRating::query()->create(['bottle_id' => $this->bottle($name)->id, 'rated_on' => '2026-12-01', 'score_100' => $score]);
        }
        $profile = $this->actingAs($this->admin)->getJson('/gestion/api/conseils/profil')->json('profile');
        $this->assertSame('élevée', $profile['confidence']);
        // Une seule déduction (fumé discret), sans comparaison possible.
        $a = $this->analyse(['name' => 'Une seule donnée', 'category' => 'whisky', 'axes' => ['fume' => 1]]);
        $this->assertSame('favorable', $a['dimensions']['affinite']['level']);
        $this->assertNotSame('Très pertinent', $a['verdict']);
        $this->assertStringStartsWith('indéterminée', $a['dimensions']['complementarite']);
    }

    public function test_profiles_by_category_separate_owned_from_liked_with_specific_dimensions_and_evolution(): void
    {
        // Le Glen d’Or est réévalué à la baisse : l'évolution est visible, la dernière note fait foi.
        OwnerRating::query()->create(['bottle_id' => $this->bottle('Glen d’Or 18 ans')->id, 'rated_on' => '2026-12-20', 'score_100' => 78]);
        $r = $this->actingAs($this->admin)->getJson('/gestion/api/conseils/profil')->assertOk();
        $whisky = collect($r->json('by_category'))->firstWhere('scope.category', 'whisky');

        $this->assertSame('Whisky', $whisky['scope']['category_name']);
        $this->assertSame(['Kumo Harmony'], collect($whisky['liked'])->pluck('name')->all());
        $this->assertSame(2, $whisky['owned']['available']);
        $this->assertSame(2, $whisky['owned']['rated']);
        $this->assertSame(1, $whisky['owned']['liked']);
        $this->assertSame('faible', $whisky['confidence']);
        // Dimension propre au whisky : la tourbe, avec les références qui la justifient.
        $peat = collect($whisky['specific'])->firstWhere('key', 'peat_level');
        $this->assertSame('Tourbe', $peat['label']);
        $this->assertSame(['Kumo Harmony'], collect($peat['options'])->firstWhere('value', 'light')['liked']);
        // Évolution des appréciations : 90 puis 78.
        $glen = collect($whisky['evolution'])->firstWhere('name', 'Glen d’Or 18 ans');
        $this->assertSame([90, 78], array_column($glen['points'], 'score'));
        $this->assertSame(-12, $glen['delta']);
        // Une catégorie ne contient que ses bouteilles : aucun rhum dans le profil whisky.
        $this->assertNotContains('Port Royal Réserve', collect($whisky['liked'])->pluck('name'));
        // Pas de dimension propre au profil global, et pas de sous-catégorie sans assez d'évaluations.
        $this->assertSame([], $r->json('profile.specific'));
        $this->assertSame([], $whisky['subcategories']);
        $this->assertSame(TasteProfile::SUBCATEGORY_MIN, $r->json('subcategory_min'));
    }

    public function test_advice_in_a_category_relies_on_that_category_when_its_ratings_suffice(): void
    {
        // Trois avis en rhum (deux appréciés, un moins apprécié) : le conseil s'appuie sur le profil rhum.
        $extra = Bottle::query()->create(['uuid' => (string) Str::uuid(), 'slug' => 'rhum-test', 'name' => 'Rhum test moins apprécié', 'category_id' => $this->bottle('Port Royal Réserve')->category_id, 'status' => Bottle::STATUS_AVAILABLE]);
        OwnerRating::query()->create(['bottle_id' => $extra->id, 'rated_on' => '2026-12-01', 'score_100' => 62]);
        $rhum = $this->analyse(['name' => 'Rhum envisagé', 'category' => 'rhum']);
        $this->assertSame('Rhum', $rhum['dimensions']['affinite']['scope']);
        $this->assertStringContainsString('catégorie Rhum (3)', $rhum['dimensions']['affinite']['basis']);

        // Whisky : deux avis seulement, le profil global sert de repli et le dit.
        $whisky = $this->analyse(['name' => 'Whisky envisagé', 'category' => 'whisky']);
        $this->assertSame('global', $whisky['dimensions']['affinite']['scope']);
        $this->assertStringContainsString('trop peu d’évaluations en Whisky', $whisky['dimensions']['affinite']['basis']);
        $this->assertSame('aucun', $this->analyse(['name' => 'Sans catégorie'])['dimensions']['affinite']['scope']);
    }

    /** Revue ChatGPT de la PR 53 : des goûts divergents entre catégories ne s'imposent pas l'un à l'autre. */
    public function test_a_disliked_whisky_does_not_veto_a_rum_judged_on_the_rum_profile(): void
    {
        $rhum = $this->bottle('Port Royal Réserve');
        $axes = ['fruite' => 5, 'boise' => 2, 'douceur' => 3, 'epices' => 4, 'fume' => 0, 'intensite' => 5, 'complexite' => 5, 'fraicheur' => 2];
        $axisIds = Axis::query()->pluck('id', 'key');
        $make = function (string $name, int $categoryId, array $profile, int $score) use ($axisIds): Bottle {
            $b = Bottle::query()->create(['uuid' => (string) Str::uuid(), 'slug' => Str::slug($name), 'name' => $name, 'category_id' => $categoryId, 'status' => Bottle::STATUS_AVAILABLE]);
            foreach ($profile as $key => $v) {
                DB::table('bottle_axis_values')->insert(['bottle_id' => $b->id, 'axis_id' => $axisIds[$key], 'value' => $v, 'certainty' => 'sourced']);
            }
            OwnerRating::query()->create(['bottle_id' => $b->id, 'rated_on' => '2026-12-01', 'score_100' => $score]);

            return $b;
        };
        // Un whisky moins apprécié au profil identique au candidat, et un troisième avis en rhum (éloigné).
        $make('Whisky épais', $this->bottle('Glen d’Or 18 ans')->category_id, $axes, 55);
        $make('Rhum sec', $rhum->category_id, ['fruite' => 1, 'boise' => 5, 'douceur' => 0, 'epices' => 1, 'fume' => 3, 'intensite' => 2, 'complexite' => 1, 'fraicheur' => 5], 60);
        // Le rhum apprécié est terminé, avec une intention de rachat : candidat à envisager.
        $rhum->forceFill(['status' => Bottle::STATUS_FINISHED, 'archived_at' => now()])->save();
        OwnerBottleNote::query()->updateOrCreate(['bottle_id' => $rhum->id], ['repurchase_intent' => 'yes']);

        $inRum = $this->analyse(['name' => 'Rhum candidat', 'category' => 'rhum', 'axes' => $axes, 'families' => ['fruite', 'epice']]);
        $this->assertSame('Rhum', $inRum['dimensions']['affinite']['scope']);
        $this->assertSame('À envisager', $inRum['verdict']);
        $this->assertStringContainsString('hors catégorie', implode(' ', $inRum['counter']));
        $this->assertStringNotContainsString('Réserve : profil proche de Whisky épais', implode(' ', $inRum['counter']));

        // Sans catégorie, aucune conclusion personnelle (décision 0086) : la réserve reste.
        $global = $this->analyse(['name' => 'Candidat sans catégorie', 'axes' => $axes, 'families' => ['fruite', 'epice']]);
        $this->assertSame('aucun', $global['dimensions']['affinite']['scope']);
        $this->assertSame('À découvrir avant de décider', $global['verdict']);
    }
}
