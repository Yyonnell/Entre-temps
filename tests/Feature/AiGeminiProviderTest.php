<?php

namespace Tests\Feature;

use App\Ai\AiPayload;
use App\Ai\AiSettings;
use App\Ai\Api\ApiReply;
use App\Ai\DispatchRefused;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\Gemini\HttpGeminiClient;
use App\Ai\GeminiApiProvider;
use App\Ai\Label\LabelRequest;
use App\Ai\TrialScope;
use App\Models\AiJob;
use App\Models\User;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Lot 9A (décisions 0046 et 0065) : moteur « API Gemini » permis sur TEST seulement, interchangeable avec les autres
 * (même file, mêmes plafonds, même relecture). Aucun appel réseau : le client est remplacé par un
 * faux, et le client HTTP n'est essayé qu'à travers Http::fake().
 */
class AiGeminiProviderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $tmp;

    /** @var list<array{model: string, body: array<string, mixed>}> */
    private array $calls = [];

    /** @var \Closure(): ApiReply */
    private \Closure $reply;

    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
        $this->tmp = sys_get_temp_dir().'/et-gemini-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        Storage::forgetDisk('local');
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        $this->reply = fn () => $this->answer(['readable' => true, 'note' => '', 'fields' => []]);
        $test = $this;
        $this->app->bind(GeminiClient::class, fn () => new class($test) implements GeminiClient
        {
            public function __construct(private AiGeminiProviderTest $test) {}

            public function generate(string $model, array $body, ?int $timeout = null): ApiReply
            {
                return $this->test->record($model, $body);
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $body */
    public function record(string $model, array $body): ApiReply
    {
        $this->calls[] = ['model' => $model, 'body' => $body];

        return ($this->reply)();
    }

    private function answer(array $data, string $stop = 'end_turn'): ApiReply
    {
        return new ApiReply($stop, json_encode($data), GeminiLabelRequest::MODEL, 3500, 900, true);
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    private function unlock(): void
    {
        Config::set('entretemps.ai.gemini_environments', ['testing']);
        TrialScope::open($this->admin);
        Config::set('entretemps.ai.gemini_api_key', 'cle-fictive-de-test');
    }

    private function photoJob(): AiJob
    {
        $img = imagecreatetruecolor(2000, 3000);
        imagefill($img, 0, 0, imagecolorallocate($img, 240, 240, 236));
        imagefilledrectangle($img, 760, 300, 1240, 2760, imagecolorallocate($img, 70, 40, 20));
        $path = $this->tmp.'/photo.png';
        imagepng($img, $path);
        $r = $this->admin()->post('/gestion/api/ia/photos', ['photos' => [new UploadedFile($path, 'bouteille.png', 'image/png', null, true)], 'category' => 'whisky'], ['Accept' => 'application/json'])
            ->assertCreated();

        return AiJob::query()->where('uuid', $r->json('created.0.job'))->firstOrFail();
    }

    public function test_engine_is_locked_outside_test_whatever_the_key_and_never_called(): void
    {
        // Valeurs figées dans le code, jamais lues de .env : TEST seulement.
        $this->assertStringContainsString("'gemini_environments' => ['test'],", File::get(config_path('entretemps.php')));
        $this->assertStringContainsString("'monthly_ceiling_chf' => 5.0,", File::get(config_path('entretemps.php')));
        Config::set('entretemps.ai.gemini_api_key', 'cle-fictive-de-test');
        AiSettings::put(['enabled' => true, 'provider' => 'api_gemini', 'monthly_cap_chf' => 5, 'job_cap_chf' => 1]);
        $this->photoJob();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertUnprocessable()->assertJsonPath('errors.launch.0', fn ($m) => str_contains($m, 'TEST seulement'));
        $this->app->detectEnvironment(fn () => 'production');
        $this->assertStringContainsString('TEST seulement', (string) $this->app->make(GeminiApiProvider::class)->unavailableReason());
        $this->app->detectEnvironment(fn () => 'test');
        $this->assertStringContainsString('Vous n’avez pas ouvert l’IA', (string) $this->app->make(GeminiApiProvider::class)->unavailableReason());
        TrialScope::open($this->admin);
        $this->assertNull($this->app->make(GeminiApiProvider::class)->unavailableReason());
        $this->app->detectEnvironment(fn () => 'testing');
        $this->assertSame([], $this->calls);
        $this->assertSame(0, DB::table('ai_ledger')->count());
    }

    public function test_default_settings_never_allow_a_billable_request_even_unlocked(): void
    {
        $this->unlock();
        // Plafond mensuel cible de 5 CHF, mais plafond par demande nul tant que Lionel n'a pas activé.
        AiSettings::put(['enabled' => true, 'provider' => 'api_gemini']);
        $this->assertSame([5.0, 0.0], [AiSettings::all()['monthly_cap_chf'], AiSettings::all()['job_cap_chf']]);
        $this->photoJob();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 0)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'plafond'));
        $this->assertSame([], $this->calls);
        $this->assertSame(0, DB::table('ai_ledger')->count());
    }

    public function test_label_reading_is_bounded_minimal_and_relies_on_the_shared_validation(): void
    {
        $this->unlock();
        AiSettings::put(['enabled' => true, 'provider' => 'api_gemini', 'monthly_cap_chf' => 5, 'job_cap_chf' => 0.5]);
        $job = $this->photoJob();
        $this->reply = fn () => $this->answer(['readable' => true, 'note' => '', 'fields' => [
            ['field' => 'name', 'value' => 'Glen Fictif 12', 'confidence' => 0.95, 'seen_on_label' => true],
            ['field' => 'abv', 'value' => '46 % vol.', 'confidence' => 0.9, 'seen_on_label' => true],
            ['field' => 'country', 'value' => 'Écosse', 'confidence' => 0.9, 'seen_on_label' => false],
            ['field' => 'description', 'value' => 'Inventé', 'confidence' => 1, 'seen_on_label' => true],
        ]]);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 1);

        $this->assertCount(1, $this->calls);
        ['model' => $model, 'body' => $body] = $this->calls[0];
        $this->assertSame(GeminiLabelRequest::MODEL, $model);
        $this->assertSame(GeminiLabelRequest::MAX_OUTPUT_TOKENS, $body['generationConfig']['maxOutputTokens']);
        $this->assertSame(LabelRequest::schema(), $body['generationConfig']['responseJsonSchema']);
        $this->assertSame(LabelRequest::SYSTEM, $body['systemInstruction']['parts'][0]['text']);
        [$image, $text] = $body['contents'][0]['parts'];
        $size = getimagesizefromstring(base64_decode($image['inlineData']['data']));
        $this->assertSame(['image/jpeg', LabelRequest::PHOTO_SIDE], [$size['mime'], max($size[0], $size[1])]);
        // Minimisation : seule la liste blanche de la fiche part, sans identifiant.
        $card = json_decode(substr($text['text'], strpos($text['text'], '{')), true);
        $this->assertSame([], array_diff(array_keys($card), [...AiPayload::FIELDS, 'category']));
        $this->assertArrayNotHasKey('uuid', $card);

        $job->refresh();
        $this->assertSame(AiJob::DONE, $job->status);
        $this->assertSame(['abv', 'country', 'name'], $job->proposals()->pluck('field')->sort()->values()->all());
        $this->assertTrue($job->proposals()->get()->every(fn ($p) => $p->is_estimate));
        $this->assertEqualsWithDelta(GeminiApiProvider::cost(GeminiLabelRequest::MODEL, 3500, 900), (float) $job->actual_cost_chf, 0.0001);
        // Réponse complète : coût mesuré et marge de moitié (décision 0080), avec une seule régularisation.
        $this->assertEqualsWithDelta(1.5 * GeminiApiProvider::cost(GeminiLabelRequest::MODEL, 3500, 900), (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->sum('amount_chf'), 0.0001);
    }

    public function test_refusal_truncation_and_unexpected_stops_close_the_job_without_proposals(): void
    {
        $this->unlock();
        AiSettings::put(['enabled' => true, 'provider' => 'api_gemini', 'monthly_cap_chf' => 5, 'job_cap_chf' => 0.6, 'daily_jobs' => 10]);
        foreach ([['refusal', 'refusée'], ['max_tokens', 'tronquée'], ['other', 'inattendue'], ['end_turn', 'illisible']] as [$stop, $expected]) {
            $job = $this->photoJob();
            $this->reply = fn () => $this->answer(['readable' => false, 'note' => '', 'fields' => []], $stop);
            $this->admin()->postJson('/gestion/api/ia/envois')->assertOk();
            $job->refresh();
            $this->assertSame(AiJob::FAILED, $job->status);
            $this->assertStringContainsString($expected, $job->error);
            $this->assertSame(0, $job->proposals()->count());
        }
    }

    public function test_estimate_is_an_upper_bound_with_margin_and_unknown_models_cost_the_most(): void
    {
        $provider = $this->app->make(GeminiApiProvider::class);
        // Décision 0080 : (80 000 jetons lus × 0,25 + 65 536 écrits × 1,50) / 1e6 USD × change 1 × marge 1,25 → 0,148 CHF.
        $this->assertSame(0.148, $provider->estimate(new AiJob));
        $this->assertGreaterThanOrEqual(GeminiApiProvider::cost(GeminiLabelRequest::MODEL, GeminiApiProvider::MAX_TEXT_BYTES + GeminiApiProvider::MAX_IMAGES * GeminiApiProvider::IMAGE_TOKENS_BOUND, GeminiApiProvider::MODEL_OUTPUT_LIMIT), $provider->estimate(new AiJob));
        $this->assertGreaterThan(GeminiApiProvider::cost(GeminiLabelRequest::MODEL, 1000, 1000), GeminiApiProvider::cost('modele-inconnu', 1000, 1000));
        // Une marge configurée sous 1,2 n'est jamais appliquée.
        Config::set('entretemps.ai.cost_margin', 0.5);
        $this->assertSame(0.142, $provider->estimate(new AiJob));
    }

    public function test_http_client_refuses_without_a_key_or_with_an_invalid_model(): void
    {
        Http::fake();
        foreach ([['', GeminiLabelRequest::MODEL], ['cle-fictive-de-test', '../autre']] as [$key, $model]) {
            try {
                (new HttpGeminiClient($key))->generate($model, []);
                $this->fail('demande acceptée');
            } catch (DispatchRefused $e) {
                $this->assertNotSame('', $e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    /** Revue de la PR 99 : un relevé dont le total ne concorde pas n'abaisse jamais la réservation ; l'écart est compté en sortie. */
    public function test_an_incoherent_token_report_is_never_taken_as_complete(): void
    {
        $read = fn (array $usage) => HttpGeminiClient::reply(GeminiLabelRequest::MODEL, ['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => '{}']]]]], 'usageMetadata' => $usage]);
        $in = ['promptTokenCount' => 1200];
        // Sans réflexion, le compteur est absent et le total concorde.
        $r = $read($in + ['candidatesTokenCount' => 80, 'totalTokenCount' => 1280]);
        $this->assertSame([true, 80], [$r->usageComplete, $r->outputTokens]);
        foreach ([
            [$in + ['candidatesTokenCount' => 80, 'totalTokenCount' => 9000], 7800],
            [$in + ['thoughtsTokenCount' => 300, 'totalTokenCount' => 1580], 380],
            [$in + ['candidatesTokenCount' => 80], 80],
            // Total inférieur aux compteurs : relevé inexploitable, la somme lue reste comptée en entier.
            [$in + ['candidatesTokenCount' => 80, 'thoughtsTokenCount' => 300, 'totalTokenCount' => 1000], 380],
            [['candidatesTokenCount' => 80, 'totalTokenCount' => 80], 80],
            [[], 0],
        ] as [$usage, $out]) {
            $r = $read($usage);
            $this->assertSame([false, $out], [$r->usageComplete, $r->outputTokens], (string) json_encode($usage));
        }
    }

    public function test_http_client_request_and_reply_mapping(): void
    {
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::sequence()
                ->push(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'réflexion', 'thought' => true], ['text' => '{"readable":true}']]]]],
                    'usageMetadata' => ['promptTokenCount' => 1200, 'candidatesTokenCount' => 80, 'thoughtsTokenCount' => 300, 'totalTokenCount' => 1580], 'modelVersion' => 'gemini-3.1-flash-lite'])
                ->push(['error' => ['status' => 'PERMISSION_DENIED']], 403)
                ->push('erreur', 503)
                ->push(['promptFeedback' => ['blockReason' => 'SAFETY'], 'usageMetadata' => ['promptTokenCount' => 10]])
                ->push(['error' => ['status' => 'INVALID_ARGUMENT', 'message' => "The schema has too many states:\n\"Rhum \\\"privé\\\" fictif\" key cle-fictive-de-test"]], 400),
        ]);
        $client = new HttpGeminiClient('cle-fictive-de-test');

        $reply = $client->generate(GeminiLabelRequest::MODEL, ['contents' => []]);
        $this->assertSame(['end_turn', '{"readable":true}', 1200, 380], [$reply->stopReason, $reply->text, $reply->inputTokens, $reply->outputTokens]);
        $this->assertTrue($reply->usageComplete);
        Http::assertSent(fn (Request $r) => $r->hasHeader('x-goog-api-key', 'cle-fictive-de-test')
            && str_ends_with($r->url(), '/models/gemini-3.1-flash-lite:generateContent') && ! str_contains($r->url(), 'cle-fictive'));

        try {
            $client->generate(GeminiLabelRequest::MODEL, []);
            $this->fail('403 accepté');
        } catch (DispatchRefused $e) {
            $this->assertStringContainsString('PERMISSION_DENIED', $e->getMessage());
        }
        try {
            $client->generate(GeminiLabelRequest::MODEL, []);
            $this->fail('503 accepté');
        } catch (\RuntimeException $e) {
            $this->assertNotInstanceOf(DispatchRefused::class, $e);
            $this->assertStringContainsString('inconnue', $e->getMessage());
        }
        $this->assertSame('refusal', $client->generate(GeminiLabelRequest::MODEL, [])->stopReason);
        try {
            $client->generate(GeminiLabelRequest::MODEL, []);
            $this->fail('400 accepté');
        } catch (DispatchRefused $e) {
            // Détail gardé pour le journal, sans clé ni texte cité de la demande.
            $this->assertSame([400, 'The schema has too many states: … key …'], [$e->status, $e->detail]);
            $this->assertStringNotContainsString('states', $e->getMessage());
        }
        $this->assertSame('max_tokens', HttpGeminiClient::reply('m', ['candidates' => [['finishReason' => 'MAX_TOKENS']]])->stopReason);
        $this->assertSame('refusal', HttpGeminiClient::reply('m', ['candidates' => [['finishReason' => 'RECITATION']]])->stopReason);
    }
}
