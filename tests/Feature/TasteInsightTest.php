<?php

namespace Tests\Feature;

use App\Advice\GuestTasteProfile;
use App\Advice\TasteInsight;
use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\GeminiApiProvider;
use App\Ai\TrialScope;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Category;
use App\Models\Guest;
use App\Models\GuestTasting;
use App\Models\OwnerRating;
use App\Models\TasteEnrichment;
use App\Models\User;
use App\Services\GuestIdentity;
use App\Support\WriteLock;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Décision 0096 : analyse de Charles gardée dans le profil, une par nouvelle évaluation d'un invité. Moteur factice. */
class TasteInsightTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Guest $guest;

    private string $card;

    /** @var list<array<string, mixed>> données reçues par le faux moteur */
    private array $calls = [];

    /** @var \Closure(array<string, mixed>): array<string, mixed> */
    private \Closure $reply;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        Cache::flush();
        config(['entretemps.guest.notebook' => true, 'entretemps.guest_ai.enabled' => true, 'entretemps.ai.gemini_environments' => ['testing'],
            'entretemps.ai.gemini_api_key' => 'cle-fictive-de-test', 'entretemps.ai.lasting_opening_environments' => ['testing'], 'entretemps.ai.guests_environments' => ['testing'], 'entretemps.write_lock_wait' => 0]);
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        TrialScope::open($this->admin);
        AiSettings::put(['enabled' => true, 'provider' => GeminiApiProvider::NAME, 'guests_enabled' => true, 'cap_invites_chf' => null, 'monthly_cap_chf' => 5, 'job_cap_chf' => 0.5, 'daily_jobs' => 50]);
        [, $token] = $this->newLink();
        $this->card = $this->openCardSession($token);
        $this->guest = $this->newGuest('alice@exemple.ch');
        $this->reply = fn (array $sent) => ['profils' => array_map(fn (array $p) => $this->echoed($p), $sent['profils'])];
        $test = $this;
        $this->app->bind(GeminiClient::class, fn () => new class($test) implements GeminiClient
        {
            public function __construct(private TasteInsightTest $test) {}

            public function generate(string $model, array $body, ?int $timeout = null): ApiReply
            {
                return new ApiReply('end_turn', json_encode($this->test->answer($body)), GeminiLabelRequest::MODEL, 1000, 200, true);
            }
        });
    }

    /** @param  array<string, mixed>  $body */
    public function answer(array $body): array
    {
        $this->calls[] = $sent = json_decode($body['contents'][0]['parts'][0]['text'], true);

        return ($this->reply)($sent);
    }

    /** Réponse plausible : chaque constat repris, un cran plus haut. */
    private function echoed(array $p): array
    {
        return ['ref' => $p['ref'], 'synthese' => 'Synthèse '.$p['perimetre'], 'contradictions' => [], 'pistes' => ['Une piste.'],
            'gouts' => array_map(fn (array $c) => ['cle' => $c['cle'], 'sens' => $c['sens'], 'niveau' => isset($c['niveau_sur_5']) ? min(5, $c['niveau_sur_5'] + 1) : null, 'nuance' => 'Nuance.'], $p['constats'])];
    }

    private function newGuest(string $email): Guest
    {
        $guest = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => $email, 'first_name' => 'Prénomcanari']);
        $guest->profile()->create(['enabled' => true, 'shared' => true]);

        return $guest;
    }

    private function as(?Guest $guest = null): static
    {
        $guest ??= $this->guest;
        $this->app['auth']->forgetGuards();
        [$cookie] = app(GuestIdentity::class)->openSession($guest);
        $this->unencryptedCookies = [];
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card)->withUnencryptedCookie(config('entretemps.guest.cookie'), $cookie)
            ->withHeader('X-Carnet-Ref', $guest->interfaceRef());

        return $this;
    }

    private function profile(string $type = ''): array
    {
        return $this->as()->getJson('/api/card/moi/carnet/profil'.($type === '' ? '' : '?type='.$type))->assertOk()->json();
    }

    private function analyse(?Guest $guest = null)
    {
        $this->travel(61)->seconds();

        return $this->as($guest)->postJson('/api/card/moi/carnet/profil/analyse');
    }

    private function bottle(string $category, int $n = 0, array $axes = ['fruite' => 3]): Bottle
    {
        $b = Bottle::query()->whereRelation('category', 'slug', $category)->orderBy('id')->skip($n)->first()
            ?? Bottle::query()->orderBy('id')->firstOrFail()->replicate(['uuid'])->forceFill(['uuid' => (string) Str::uuid7(), 'name' => "Fictive {$category} {$n}", 'category_id' => Category::query()->where('slug', $category)->value('id')]);
        $b->save();
        foreach ($axes as $key => $value) {
            BottleAxisValue::query()->updateOrInsert(['bottle_id' => $b->id, 'axis_id' => Axis::query()->where('key', $key)->value('id')], ['value' => $value, 'certainty' => 'sourced']);
        }

        return $b;
    }

    private function taste(Bottle $b, ?int $rating, ?Guest $guest = null): GuestTasting
    {
        return ($guest ?? $this->guest)->tastings()->create(['uuid' => (string) Str::uuid7(), 'client_key' => (string) Str::uuid(), 'bottle_id' => $b->id, 'bottle_name' => $b->name, 'tasted_on' => '2026-12-30', 'rating' => $rating, 'comment' => 'Commentaire canari']);
    }

    private function axis(array $profile, string $key): array
    {
        return collect($profile['axes'])->firstWhere('key', $key);
    }

    public function test_a_guest_gets_one_analysis_per_new_marked_rating_and_nothing_else_unlocks_another(): void
    {
        // Sans avis, puis avec un avis neutre : rien à approfondir.
        $this->assertFalse($this->profile()['can_deepen']);
        $neutral = $this->taste($this->bottle('gin'), 3);
        $this->assertFalse($this->profile()['can_deepen']);
        $first = $this->taste($this->bottle('rhum'), 5);
        $this->taste($this->bottle('rhum', 1), 5);
        $this->assertTrue($this->profile()['can_deepen']);

        // Plusieurs avis : une seule analyse, gardée, puis relue sans appel.
        $p = $this->analyse()->assertOk()->json();
        $this->assertCount(1, $this->calls);
        $this->assertFalse($p['can_deepen']);
        $this->assertSame(['a_jour', 'Synthèse tous les spiritueux'], [$p['insight']['state'], $p['insight']['summary']]);
        $this->assertSame($p['insight'], $this->profile()['insight']);
        $this->analyse()->assertOk();
        $this->assertCount(1, $this->calls, 'une seconde demande rend la première analyse');

        // Ni édition, ni suppression, ni changement de type ne rouvrent un appel.
        $neutral->update(['rating' => 5]);
        $first->update(['rating' => 1]);
        $this->assertFalse($this->profile()['can_deepen']);
        $first->delete();
        $this->assertFalse($this->profile('rhum')['can_deepen']);
        $this->analyse()->assertOk();
        $this->assertCount(1, $this->calls);

        // Un nouvel avis, oui ; l'analyse précédente reste lisible, et le dit.
        $this->taste($this->bottle('whisky'), 4);
        $this->assertTrue($this->profile()['can_deepen']);
        $this->analyse()->assertOk()->assertJsonPath('insight.state', TasteInsight::FRESH);
        $this->assertCount(2, $this->calls);
    }

    public function test_only_anonymous_findings_leave_and_each_scope_stays_apart(): void
    {
        foreach ([0, 1, 2] as $i) {
            $this->taste($this->bottle('rhum', $i, ['fume' => 5]), 5);
            $this->taste($this->bottle('whisky', $i, ['fume' => 1]), 5);
        }
        $this->taste($this->bottle('gin'), 5);
        $p = $this->analyse()->assertOk()->json();
        $sent = json_encode($this->calls, JSON_UNESCAPED_UNICODE);
        foreach (['Prénomcanari', 'alice', 'canari', '2026', 'bouteille', ...Bottle::query()->pluck('name'), $this->guest->uuid, $this->guest->interfaceRef()] as $leak) {
            $this->assertStringNotContainsStringIgnoringCase((string) $leak, $sent, (string) $leak);
        }
        // Un appel pour tous les profils assez étayés ; le gin, avec un seul avis, n'emprunte rien.
        $this->assertCount(1, $this->calls);
        $this->assertEqualsCanonicalizing(['global', 'rhum', 'whisky'], TasteEnrichment::query()->pluck('scope')->all());
        $this->assertSame(5, $this->axis($this->profile('rhum'), 'fume')['refined']);
        $this->assertSame(2, $this->axis($this->profile('whisky'), 'fume')['refined']);
        $this->assertNull($this->profile('gin')['insight']);
        // Utilisée par les recommandations suivantes, type par type.
        $this->assertSame([5, 2], [$p['by_type']['rhum']['fume'], $p['by_type']['whisky']['fume']]);
        $levels = GuestTasteProfile::levels($this->guest->fresh());
        $this->assertSame(2, $levels['types']['whisky']['fume']);
        // Jamais dans la vue des hôtes, qui ne voient pas tous les souvenirs dont elle est tirée.
        $this->assertSame(1, GuestTasteProfile::levels($this->guest->fresh(), forHosts: true)['types']['whisky']['fume']);
        $this->assertStringNotContainsString('Synthèse', $this->actingAs($this->admin)->getJson('/gestion/api/avis')->assertOk()->getContent());
        // Un autre carnet n'y a aucun accès.
        $other = $this->newGuest('bob@exemple.ch');
        $this->assertNull($this->as($other)->getJson('/api/card/moi/carnet/profil')->json('insight'));
        $this->assertCount(3, $this->as()->getJson('/api/card/moi/carnet/export')->json('profile.analyses'));
    }

    public function test_a_failed_or_empty_reply_keeps_the_right_and_a_rating_saved_meanwhile_stays_to_analyse(): void
    {
        $this->taste($this->bottle('rhum'), 5);
        $good = $this->reply;
        foreach ([fn () => [], fn () => ['profils' => [['ref' => 'p9', 'synthese' => 'Inconnu', 'gouts' => []]]], fn () => throw new \RuntimeException('coupure')] as $bad) {
            $this->reply = $bad;
            $this->analyse()->assertStatus(503);
            $this->assertTrue($this->profile()['can_deepen']);
        }
        $this->assertSame(0, TasteEnrichment::query()->count());

        // Pendant l'appel : aucun verrou d'écriture tenu, seconde demande refusée sans appel, nouvel avis gardé pour la suite.
        $during = [];
        $this->reply = function (array $sent) use ($good, &$during) {
            $during['lock'] = DB::selectOne('SELECT IS_USED_LOCK(?) AS u', [WriteLock::NAME])->u;
            $during['second'] = Cache::lock('analyse-profil:'.$this->guest->id, 5)->get();
            $this->taste($this->bottle('whisky'), 5);

            return $good($sent);
        };
        $before = count($this->calls);
        $p = $this->analyse()->assertOk()->json();
        $this->assertSame([null, false], [$during['lock'], $during['second']]);
        $this->assertCount($before + 1, $this->calls);
        $this->assertTrue($p['can_deepen'], 'l’avis arrivé pendant l’appel n’est pas compté comme analysé');
        $this->assertNotSame(TasteInsight::FRESH, $p['insight']['state']);

        // Profil désactivé pendant l'appel : rien n'est gardé.
        $this->reply = function (array $sent) use ($good) {
            $this->guest->profile()->update(['enabled' => false]);

            return $good($sent);
        };
        $this->analyse()->assertStatus(409);
        $this->assertSame(1, TasteEnrichment::query()->count());
    }

    public function test_corrections_win_and_a_conclusion_without_its_ratings_is_dropped(): void
    {
        $a = $this->taste($this->bottle('rhum', 0, ['fruite' => 3, 'boise' => 3]), 5);
        $this->taste($this->bottle('rhum', 1, ['fruite' => 3, 'boise' => 3]), 5);
        $this->as()->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['boise' => 1]])->assertOk();
        $p = $this->analyse()->assertOk()->json();
        $this->assertSame([4, 4], [$this->axis($p, 'fruite')['refined'], $this->axis($p, 'fruite')['effective']]);
        $this->assertSame([null, 1], [$this->axis($p, 'boise')['refined'], $this->axis($p, 'boise')['effective']]);
        // Corrigé après coup : la correction l'emporte aussitôt.
        $p = $this->as()->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['fruite' => 2]])->assertOk()->json();
        $this->assertSame(2, $this->axis($p, 'fruite')['effective']);
        $this->assertNotContains('axe:fruite', array_column($p['insight']['tastes'], 'key'));

        // Avis supprimé : la synthèse n'est plus justifiée, aucun appel n'est relancé.
        $a->delete();
        $p = $this->profile();
        $this->assertSame([TasteInsight::UNFOUNDED, null, []], [$p['insight']['state'], $p['insight']['summary'], $p['insight']['leads']]);
        $this->assertCount(1, $this->calls);

        // Profil désactivé, puis carnet supprimé : rien ne reste.
        $this->as()->putJson('/api/card/moi/carnet/profil', ['enabled' => false])->assertOk();
        $this->assertSame(0, TasteEnrichment::query()->count());
    }

    public function test_a_summary_without_any_valid_finding_neither_replaces_the_analysis_nor_uses_the_right(): void
    {
        foreach ([0, 1, 2] as $i) {
            $this->taste($this->bottle('rhum', $i), 5);
        }
        $good = $this->reply;
        $this->analyse()->assertOk();
        $kept = TasteEnrichment::query()->orderBy('id')->get(['scope', 'data', 'proofs'])->toArray();
        $this->assertSame(['global', 'rhum'], array_column($kept, 'scope'));

        $this->taste($this->bottle('rhum', 3), 5);
        $hollow = fn (array $p) => ['gouts' => [['cle' => 'axe:invente', 'sens' => 'apprecie', 'niveau' => 5, 'nuance' => 'Inventé.'], ['cle' => $p['constats'][0]['cle'], 'sens' => 'retourne', 'niveau' => 3, 'nuance' => 'x']]] + $this->echoed($p);
        $this->reply = fn (array $sent) => ['profils' => array_map($hollow, $sent['profils'])];
        $this->analyse()->assertStatus(503);
        $this->assertSame($kept, TasteEnrichment::query()->orderBy('id')->get(['scope', 'data', 'proofs'])->toArray());
        $this->assertTrue($this->profile()['can_deepen'], 'le droit reste');

        // Réponse exploitable pour le profil global seulement : l'analyse du rhum n'est pas perdue.
        $this->reply = fn (array $sent) => ['profils' => array_map(fn (array $p) => $p['ref'] === 'p1' ? $this->echoed($p) : $hollow($p), $sent['profils'])];
        $this->analyse()->assertOk()->assertJsonPath('insight.state', TasteInsight::FRESH)->assertJsonPath('can_deepen', false);
        $this->assertSame(TasteInsight::DATED, $this->profile('rhum')['insight']['state']);
        $this->reply = $good;
    }

    public function test_changed_evidence_drops_the_free_text_and_lowers_the_confidence_without_reopening_the_right(): void
    {
        // Deux avis concordants, puis un seul : même sens, même niveau, fiabilité en baisse.
        $a = $this->taste($this->bottle('rhum', 0), 5);
        $b = $this->taste($this->bottle('rhum', 1), 5);
        $p = $this->analyse()->assertOk()->json();
        $kept = fn (array $p) => collect($p['insight']['tastes'])->firstWhere('key', 'axe:fruite');
        $this->assertSame(['moyenne', 4], [$kept($p)['confidence'], $this->axis($p, 'fruite')['effective']]);
        $a->delete();
        $p = $this->profile();
        $this->assertSame([TasteInsight::UNFOUNDED, null, []], [$p['insight']['state'], $p['insight']['summary'], $p['insight']['leads']]);
        $this->assertSame(['faible', null, 3], [$kept($p)['confidence'], $this->axis($p, 'fruite')['refined'], $this->axis($p, 'fruite')['effective']], 'un seul avis ne garde pas le niveau précisé');
        $this->assertFalse($p['can_deepen']);

        // Ressenti modifié à note identique, même sans effet sur le niveau affiché.
        $this->taste($this->bottle('rhum', 2), 5);
        $this->analyse()->assertOk()->assertJsonPath('insight.state', TasteInsight::FRESH);
        $b->update(['perceptions' => ['fruite' => 3]]);
        $p = $this->profile();
        $this->assertSame([TasteInsight::UNFOUNDED, null, [], false], [$p['insight']['state'], $p['insight']['summary'], $p['insight']['leads'], $p['can_deepen']]);
        $b->update(['comment' => 'Un autre mot, jamais envoyé']);
        $b->update(['perceptions' => null]);
        $this->assertSame(TasteInsight::FRESH, $this->profile()['insight']['state'], 'avis revenu à l’identique');

        // Correction de l'invité après l'analyse.
        $p = $this->as()->putJson('/api/card/moi/carnet/profil', ['enabled' => true, 'corrections' => ['fruite' => 1]])->assertOk()->json();
        $this->assertSame([TasteInsight::UNFOUNDED, null, [], false], [$p['insight']['state'], $p['insight']['summary'], $p['insight']['leads'], $p['can_deepen']]);
        $this->assertCount(2, $this->calls);
    }

    public function test_a_reply_can_only_qualify_what_was_sent(): void
    {
        $facts = ['axe:fume' => ['label' => 'Fumé', 'side' => 'moins', 'level' => 2, 'fixed' => false, 'confidence' => 'moyenne'],
            'axe:boise' => ['label' => 'Boisé', 'side' => 'niveau', 'level' => 4, 'fixed' => true, 'confidence' => 'bonne']];
        $taste = fn (string $key, string $side, mixed $level, string $nuance = 'x') => ['cle' => $key, 'sens' => $side, 'niveau' => $level, 'nuance' => $nuance];
        $ok = fn (array $tastes) => TasteInsight::validate(['profils' => [['ref' => 'p1', 'synthese' => '<b>Doux</b> https://site.test', 'gouts' => $tastes]]], ['p1' => ['scope' => 'global', 'facts' => $facts]])['global'];
        $this->assertSame('Doux', $ok([$taste('axe:fume', 'moins', 2)])['summary']);
        // Goût inventé, sens retourné, constat corrigé : ignorés ; niveau trop éloigné : inconnu.
        $this->assertSame(['axe:fume'], array_column($ok([$taste('axe:floral', 'apprecie', 5), $taste('axe:boise', 'niveau', 5), $taste('axe:fume', 'moins', 2)])['tastes'], 'key'));
        // Une synthèse dont tous les constats sont rejetés n'est rattachée à rien : ce n'est pas une analyse.
        $this->assertSame([], TasteInsight::validate(['profils' => [['ref' => 'p1', 'synthese' => 'Belle phrase.', 'pistes' => ['Une piste.'], 'gouts' => [$taste('axe:floral', 'apprecie', 5), $taste('axe:fume', 'apprecie', 2)]]]], ['p1' => ['scope' => 'global', 'facts' => $facts]]));
        $this->assertNull($ok([$taste('axe:fume', 'moins', 5)])['tastes'][0]['level']);
        $this->assertSame(['partage', 1], [$ok([$taste('axe:fume', 'partage', 1)])['tastes'][0]['side'], $ok([$taste('axe:fume', 'moins', 1)])['tastes'][0]['level']]);
        $this->assertSame([], TasteInsight::validate(null, []));
        $this->assertSame([], TasteInsight::levels(['tastes' => [['key' => 'axe:fume', 'side' => 'moins', 'level' => 1, 'confidence' => 'faible']]]), 'un seul avis ne guide aucun conseil');
    }

    public function test_closed_to_guests_disabled_or_unshared_profile_never_calls(): void
    {
        $this->taste($this->bottle('rhum'), 5);
        $this->guest->profile->update(['shared' => false]);
        $this->assertFalse($this->profile()['can_deepen']);
        $this->analyse()->assertStatus(409);
        $this->guest->profile->update(['shared' => true]);
        AiSettings::put(['guests_enabled' => false]);
        $this->assertFalse($this->profile()['can_deepen']);
        $this->analyse()->assertStatus(503);
        AiSettings::put(['guests_enabled' => true]);
        config(['entretemps.guest_ai.per_session_per_day' => 0]);
        $this->analyse()->assertStatus(429);
        config(['entretemps.guest_ai.enabled' => false]);
        $this->analyse()->assertNotFound();
        $this->unencryptedCookies = [];
        config(['entretemps.guest_ai.enabled' => true]);
        $this->postJson('/api/card/moi/carnet/profil/analyse')->assertUnauthorized();
        $this->assertSame([], $this->calls);
    }

    public function test_a_hosts_analysis_is_kept_for_its_scope_and_used_by_later_advice(): void
    {
        foreach ([0, 1, 2] as $i) {
            OwnerRating::query()->create(['bottle_id' => $this->bottle('rhum', $i, ['fume' => 4])->id, 'rated_on' => now()->toDateString(), 'score_100' => 92]);
        }
        foreach ([0, 1, 2] as $i) {
            OwnerRating::query()->create(['bottle_id' => $this->bottle('whisky', $i, ['fume' => 1])->id, 'rated_on' => now()->toDateString(), 'score_100' => 50]);
        }
        $this->actingAs($this->admin)->postJson('/gestion/api/ia-directe/lecture', ['categorie' => null])->assertOk()->assertJsonPath('insight.state', TasteInsight::FRESH)->assertJsonPath('message', null);
        $this->assertCount(1, $this->calls);
        $r = $this->getJson('/gestion/api/conseils/profil')->assertOk()->json();
        $this->assertSame('Synthèse tous les spiritueux', $r['profile']['insight']['summary']);
        $this->assertSame([null], array_values(array_unique(array_column($r['by_category'], 'insight'))), 'aucun type n’hérite de l’analyse globale');
        $this->assertNotNull(collect($r['profile']['axes'])->firstWhere('key', 'fume')['refined']);
        $this->assertStringContainsString('Nuance.', $this->getJson('/gestion/api/conseils/lecture')->getContent());
        // Un indice envoyé change (rachat, mot reconnu d'un commentaire) : la phrase libre n'est plus étayée ; une virgule, si.
        $rating = OwnerRating::query()->orderBy('id')->firstOrFail();
        $rating->update(['comment' => 'Avec une amie, au chalet']);
        $this->assertSame(TasteInsight::FRESH, $this->getJson('/gestion/api/conseils/profil')->json('profile.insight.state'));
        $rating->update(['comment' => 'Très fumé']);
        $r = $this->getJson('/gestion/api/conseils/profil')->json('profile.insight');
        $this->assertSame([TasteInsight::UNFOUNDED, null], [$r['state'], $r['summary']]);
        $rating->update(['comment' => null]);
        // « À corriger » écarte aussitôt le constat, sans appel.
        $this->putJson('/gestion/api/conseils/retours', ['scope' => 'global', 'conclusion' => 'axe:fume:liked', 'statement' => 'Fumé', 'verdict' => 'wrong'])->assertOk();
        $this->assertNull(collect($this->getJson('/gestion/api/conseils/profil')->json('profile.axes'))->firstWhere('key', 'fume')['refined']);
        $this->assertCount(1, $this->calls);
        // Une réponse vide ne remplace rien.
        OwnerRating::query()->create(['bottle_id' => $this->bottle('whisky', 9)->id, 'rated_on' => now()->toDateString(), 'score_100' => 95]);
        $this->reply = fn () => [];
        $this->postJson('/gestion/api/ia-directe/lecture', [])->assertOk()->assertJsonPath('insight.state', TasteInsight::UNFOUNDED)->assertJsonPath('message', fn ($m) => is_string($m));
        $this->assertNotSame([], $this->getJson('/gestion/api/conseils/profil')->json('profile.insight.tastes'));
    }
}
