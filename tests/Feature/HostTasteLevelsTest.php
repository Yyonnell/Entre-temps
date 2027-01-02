<?php

namespace Tests\Feature;

use App\Advice\PurchaseAnalysis;
use App\Advice\PurchaseSuggestion;
use App\Advice\SommelierReading;
use App\Advice\TasteInsight;
use App\Advice\TasteProfile;
use App\Hosts\CurrentHost;
use App\Models\Category;
use App\Models\Host;
use App\Models\OwnerRating;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** Jauges ajustables de « Mes goûts » côté hôtes (décision 0098). Données fictives. */
class HostTasteLevelsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    private function axis(array $profile, string $key): ?array
    {
        return collect($profile['axes'])->firstWhere('key', $key);
    }

    private function levels(array $levels, string $scope = 'global')
    {
        return $this->actingAs($this->admin)->putJson('/gestion/api/conseils/niveaux', ['scope' => $scope, 'levels' => $levels]);
    }

    /** Deux types peu évalués dans une même demande : le réglage propre à chacun garde son nom, le reste n'est dit qu'une fois. */
    public function test_two_rarely_rated_types_keep_their_own_settings_in_the_same_request(): void
    {
        OwnerRating::query()->delete();
        $this->levels(['epices' => 5])->assertOk();
        $this->levels(['fume' => 5], 'rhum')->assertOk();
        $this->levels(['fume' => 1], 'gin')->assertOk();
        $r = PurchaseSuggestion::suggest(['request' => 'un rhum ou un gin']);
        $about = fn (string $word) => array_values(array_filter([...$r['seek'], ...$r['avoid']], fn (string $l) => str_contains($l, $word)));
        $this->assertCount(2, $about('Fumé'));
        $this->assertStringStartsWith('Rhum : Fumé présent', $about('Fumé')[0]);
        $this->assertStringStartsWith('Gin : Fumé marqué', $about('Fumé')[1]);
        $this->assertCount(1, $about('pic'));
        $this->assertStringStartsWith('Tous types : ', $about('pic')[0]);
        $this->assertSame('global', $r['scope']);
    }

    public function test_levels_are_kept_by_host_and_scope_without_touching_means_or_ratings(): void
    {
        $ratings = OwnerRating::query()->orderBy('id')->get()->toArray();
        $before = $this->actingAs($this->admin)->getJson('/gestion/api/conseils/profil')->assertOk()->json('profile');
        $after = $this->levels(['fume' => 5, 'boise' => 'ignore'])->assertOk()->json();
        $fume = $this->axis($after['profile'], 'fume');
        $this->assertSame(5, $fume['correction']);
        $this->assertEquals(5, $fume['target']);
        $this->assertSame($this->axis($before, 'fume')['liked_mean'] ?? null, $fume['liked_mean']);
        $this->assertSame('ignore', $this->axis($after['profile'], 'boise')['correction']);
        $this->assertNull($this->axis($after['profile'], 'boise')['target']);
        // Un autre profil n'est pas touché ; les retours d'avant restent à part.
        foreach ($after['by_category'] as $c) {
            $this->assertSame([], array_filter(array_column($c['axes'], 'correction')));
        }
        $this->assertSame([], $after['feedback']);
        $this->levels(['fume' => 2], 'whisky')->assertOk();
        $this->assertSame(5, $this->axis(TasteProfile::build(), 'fume')['correction']);
        // Retour à la déduction : l'envoi remplace les réglages de ce seul profil.
        $this->levels([])->assertOk();
        $this->assertNull($this->axis(TasteProfile::build(), 'boise')['correction'] ?? null);
        $this->assertSame(1, DB::table('taste_feedback')->count());
        $this->assertSame($ratings, OwnerRating::query()->orderBy('id')->get()->toArray());

        config(['entretemps.hosts.second_enabled' => true]);
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $this->app['auth']->forgetGuards();
        app()->forgetInstance(CurrentHost::class);
        $own = $this->actingAs($second)->getJson('/gestion/api/conseils/profil')->assertOk()->json();
        foreach ([$own['profile'], ...$own['by_category']] as $p) {
            $this->assertSame([], array_filter(array_column($p['axes'], 'correction')));
        }
    }

    public function test_manual_level_leads_local_and_ai_advice_and_is_never_refined(): void
    {
        $this->levels(['fume' => 5, 'boise' => 1])->assertOk();
        $profile = TasteProfile::build();
        $facts = TasteInsight::hostFacts($profile, []);
        $this->assertTrue($facts['axe:fume']['fixed']);
        $this->assertSame(5, $facts['axe:fume']['level']);
        $keys = array_column(SommelierReading::context()['conclusions'], 'key');
        $this->assertContains('axe:fume:liked', $keys);
        $this->assertContains('axe:boise:disliked', $keys);
        $a = PurchaseAnalysis::analyse(['name' => 'Essai fictif', 'category' => 'calvados', 'axes' => ['fume' => 5, 'boise' => 5]]);
        $text = json_encode($a, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertStringContainsString('Fumé 5/5, proche du niveau que vous avez fixé (5/5)', $text);
        $this->assertStringContainsString('Boisé 5/5, loin du niveau que vous avez fixé (1/5)', $text);
        // Réglage propre à un type encore peu évalué : il prime sur le profil global qui sert d'indication.
        $this->levels(['fume' => 1], 'calvados')->assertOk();
        $this->assertSame(1, $this->axis(TasteProfile::forAdvice('calvados')['profile'], 'fume')['correction']);
        $this->assertSame(1, $this->axis(TasteProfile::forAdvice('calvados')['profile'], 'boise')['correction']);
    }

    /** Revue ChatGPT 1/2 de la PR 116 : 3/5 est une préférence moyenne, distincte d'« ignorer ». */
    public function test_middle_level_counts_as_a_preference_unlike_ignore(): void
    {
        $fume = function (int|string $level, int $bottle): array {
            $this->levels(['fume' => $level])->assertOk();
            $a = PurchaseAnalysis::analyse(['name' => 'Essai fictif', 'category' => 'calvados', 'axes' => ['fume' => $bottle]]);

            return [$a['dimensions']['affinite']['level'], implode(' ', [...$a['reasons'], ...$a['counter']])];
        };
        foreach ([1, 2, 3, 4, 5] as $level) {
            [$match, $text] = $fume($level, $level);
            $this->assertSame('favorable', $match, "niveau {$level}");
            $this->assertStringContainsString("Fumé {$level}/5, proche du niveau que vous avez fixé ({$level}/5)", $text);
        }
        [$match, $text] = $fume(3, 5);
        $this->assertSame('défavorable', $match);
        $this->assertStringContainsString('loin du niveau que vous avez fixé (3/5)', $text);
        $said = collect(SommelierReading::forTypes([])['conclusions'])->firstWhere('key', 'axe:fume:moyen');
        $this->assertSame(['moyen', 'Fumé moyen', 3], [$said['side'], $said['statement'], $said['level']]);
        $seek = $this->actingAs($this->admin)->postJson('/gestion/api/conseils/suggestion', [])->assertOk()->json('suggestion.seek');
        $this->assertContains('Fumé moyen (votre réglage : 3/5)', $seek);

        [$match, $text] = $fume('ignore', 5);
        $this->assertStringNotContainsString('Fumé', $text);
        $this->assertStringNotContainsString('axe:fume', json_encode(SommelierReading::forTypes([])));
    }

    public function test_type_setting_wins_over_the_global_one_and_stays_personal(): void
    {
        $calvados = Category::query()->where('slug', 'calvados')->firstOrFail();
        $keys = fn () => array_values(array_filter(array_column(SommelierReading::forTypes([$calvados])['conclusions'], 'key'), fn ($k) => str_starts_with($k, 'axe:fume')));
        $this->levels(['fume' => 5])->assertOk();
        $this->assertSame(['axe:fume:liked'], $keys());
        $this->levels(['fume' => 3], 'calvados')->assertOk();
        $this->assertSame(['axe:fume:moyen'], $keys());
        $this->levels(['fume' => 'ignore'], 'calvados')->assertOk();
        $this->assertSame([], $keys());

        config(['entretemps.hosts.second_enabled' => true]);
        $second = User::query()->create(['name' => 'Hôte', 'email' => 'second@test.invalid', 'password' => self::ADMIN_PASSWORD]);
        $second->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        Host::query()->create(['user_id' => $second->id, 'display_name' => 'Hôte fictif B', 'is_owner' => false]);
        $this->levels(['fume' => 3])->assertOk();
        $this->app['auth']->forgetGuards();
        app()->forgetInstance(CurrentHost::class);
        $this->actingAs($second)->getJson('/gestion/api/conseils/profil')->assertOk();
        $this->assertSame([], $keys());
        $this->assertStringNotContainsString('que vous avez fixé', json_encode(PurchaseAnalysis::analyse(['name' => 'Essai fictif', 'category' => 'calvados', 'axes' => ['fume' => 3]]), JSON_UNESCAPED_UNICODE));
    }

    public function test_levels_are_validated_and_admin_only(): void
    {
        foreach ([['fume' => 0], ['fume' => 6], ['fume' => '3'], ['inconnu' => 3]] as $bad) {
            $this->levels($bad)->assertUnprocessable();
        }
        $this->levels(['fume' => 3], 'type-inexistant')->assertNotFound();
        $this->levels(['fume' => 3], 'global/islay')->assertUnprocessable();
        $this->assertSame(0, DB::table('taste_feedback')->count());
        $this->app['auth']->forgetGuards();
        $this->putJson('/gestion/api/conseils/niveaux', ['scope' => 'global', 'levels' => []])->assertUnauthorized();
    }
}
