<?php

namespace Tests\Feature;

use App\Ai\AiPayload;
use App\Ai\AiProviders;
use App\Ai\AiSettings;
use App\Ai\AnthropicApiProvider;
use App\Ai\Api\ApiReply;
use App\Ai\Api\MessagesClient;
use App\Ai\Api\SdkMessagesClient;
use App\Ai\DispatchRefused;
use App\Ai\Label\LabelRequest;
use App\Ai\Label\LabelResponse;
use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\User;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Décision 0030 : moteurs interchangeables (registre) et moteur « API Anthropic » verrouillé,
 * avec la lecture d'étiquette préparée. Aucun appel réseau : le client de l'API est remplacé
 * par un faux qui enregistre les demandes.
 */
class AiApiProviderTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $tmp;

    /** @var list<array<string, mixed>> */
    private array $calls = [];

    /** @var \Closure(array<string, mixed>): ApiReply */
    private \Closure $reply;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/et-api-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        Storage::forgetDisk('local');
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        $this->reply = fn () => $this->answer(['readable' => true, 'note' => '', 'fields' => []]);
        $test = $this;
        $this->app->bind(MessagesClient::class, fn () => new class($test) implements MessagesClient
        {
            public function __construct(private AiApiProviderTest $test) {}

            public function create(array $params): ApiReply
            {
                return $this->test->record($params);
            }
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    /** @param  array<string, mixed>  $params */
    public function record(array $params): ApiReply
    {
        $this->calls[] = $params;

        return ($this->reply)($params);
    }

    private function answer(array $data, string $stop = 'end_turn', string $model = LabelRequest::MODEL): ApiReply
    {
        return new ApiReply($stop, json_encode($data), $model, 3500, 600);
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    /** Déverrouillage réservé aux tests : en production, `api_unlocked` est figé à false. */
    private function unlock(): void
    {
        Config::set('entretemps.ai.api_unlocked', true);
        Config::set('entretemps.ai.api_key', 'cle-fictive-de-test');
    }

    /** Brouillon créé par photo (bouteille sombre sur fond clair, 2000 × 3000 px). */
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

    public function test_registry_lists_every_engine_and_settings_accept_only_those(): void
    {
        $this->assertSame(AiProviders::names(), AiSettings::PROVIDERS);
        $this->assertSame(AiProviders::DEFAULT, AiSettings::all()['provider']);
        $this->admin()->getJson('/gestion/api/ia')->assertOk()
            ->assertJsonPath('providers.0.name', 'simule')
            ->assertJsonPath('providers.0.unavailable', null)
            ->assertJsonPath('providers.2.name', 'api_gemini')
            ->assertJsonPath('providers.2.billable', true)
            ->assertJsonPath('providers.2.unavailable', fn ($m) => str_contains($m, 'TEST seulement'))
            ->assertJsonPath('providers.3.name', 'api_anthropic')
            ->assertJsonPath('providers.3.billable', true)
            ->assertJsonPath('providers.3.unavailable', fn ($m) => str_contains($m, 'verrouillé'));
        $base = ['enabled' => true, 'monthly_cap_chf' => 0, 'job_cap_chf' => 0, 'alert_percent' => 80, 'daily_jobs' => 10, 'batch_size' => 5, 'max_attempts' => 2];
        $this->admin()->putJson('/gestion/api/ia/reglages', $base + ['provider' => 'autre'])->assertUnprocessable();
        $this->admin()->putJson('/gestion/api/ia/reglages', $base + ['provider' => 'api_anthropic'])->assertOk()->assertJsonPath('settings.provider', 'api_anthropic');
    }

    public function test_api_engine_stays_locked_whatever_the_key_and_the_lock_is_frozen_in_code(): void
    {
        $this->assertFalse(config('entretemps.ai.api_unlocked'));
        $this->assertStringContainsString("'api_unlocked' => false,", File::get(config_path('entretemps.php')));
        Config::set('entretemps.ai.api_key', 'cle-fictive-de-test');
        AiSettings::put(['enabled' => true, 'provider' => 'api_anthropic', 'monthly_cap_chf' => 10, 'job_cap_chf' => 1]);
        $this->photoJob();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertUnprocessable()->assertJsonPath('errors.launch.0', fn ($m) => str_contains($m, 'verrouillé'));
        $this->assertSame([], $this->calls);
        $this->assertSame(0, DB::table('ai_ledger')->count());
    }

    public function test_unlocked_engine_is_still_stopped_by_the_zero_budget(): void
    {
        $this->unlock();
        AiSettings::put(['enabled' => true, 'provider' => 'api_anthropic']);
        $this->photoJob();
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 0)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'plafond'));
        $this->assertSame([], $this->calls);
        $this->assertSame(0, DB::table('ai_ledger')->count());
    }

    public function test_label_reading_builds_a_bounded_request_and_stores_only_valid_proposals(): void
    {
        $this->unlock();
        AiSettings::put(['enabled' => true, 'provider' => 'api_anthropic', 'monthly_cap_chf' => 5, 'job_cap_chf' => 1]);
        $job = $this->photoJob();
        $this->reply = fn () => $this->answer(['readable' => true, 'note' => '', 'fields' => [
            ['field' => 'name', 'value' => 'Glen Fictif 12', 'confidence' => 0.95, 'seen_on_label' => true],
            ['field' => 'abv', 'value' => '46 % vol.', 'confidence' => 0.9, 'seen_on_label' => true],
            ['field' => 'volume_ml', 'value' => '70 cl', 'confidence' => 0.9, 'seen_on_label' => true],
            ['field' => 'age_years', 'value' => '12 ans', 'confidence' => 0.8, 'seen_on_label' => true],
            ['field' => 'country', 'value' => 'Écosse', 'confidence' => 0.9, 'seen_on_label' => false],
            ['field' => 'description', 'value' => 'Inventé', 'confidence' => 1, 'seen_on_label' => true],
            ['field' => 'vintage', 'value' => 'quarante', 'confidence' => 0.9, 'seen_on_label' => true],
        ]]);
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 1);

        $this->assertCount(1, $this->calls);
        $p = $this->calls[0];
        $this->assertSame([LabelRequest::MODEL, LabelRequest::MAX_TOKENS], [$p['model'], $p['maxTokens']]);
        $this->assertSame([['model' => LabelRequest::FALLBACK_MODEL]], $p['fallbacks']);
        $this->assertSame('json_schema', $p['outputConfig']['format']['type']);
        [$image, $text] = $p['messages'][0]['content'];
        $size = getimagesizefromstring(base64_decode($image['source']['data']));
        $this->assertSame('image/jpeg', $size['mime']);
        $this->assertSame(LabelRequest::PHOTO_SIDE, max($size[0], $size[1]));
        // La fiche envoyée ne contient que des champs de la liste blanche.
        $card = json_decode(substr($text['text'], strpos($text['text'], '{')), true);
        $this->assertSame([], array_diff(array_keys($card), [...AiPayload::FIELDS, 'category']));

        $job->refresh();
        $this->assertSame(AiJob::DONE, $job->status);
        $proposals = $job->proposals()->get()->keyBy('field');
        $this->assertSame(['abv', 'age_years', 'country', 'name', 'volume_ml'], $proposals->keys()->sort()->values()->all());
        $this->assertEquals(46, $proposals['abv']->value);
        $this->assertEquals(700, $proposals['volume_ml']->value);
        $this->assertEquals(12, $proposals['age_years']->value);
        $this->assertSame(LabelResponse::SOURCE_INFERRED, $proposals['country']->source_label);
        $this->assertEquals(0.5, $proposals['country']->confidence);
        $this->assertTrue($proposals->every(fn ($x) => $x->is_estimate));
        // Coût mesuré affiché ; la réservation (borne) n'est pas abaissée sans facture.
        $this->assertEqualsWithDelta(AnthropicApiProvider::cost(LabelRequest::MODEL, 3500, 600), (float) $job->actual_cost_chf, 0.0001);
        $this->assertEqualsWithDelta(0.26, (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->sum('amount_chf'), 0.0001);
    }

    public function test_refusal_truncation_and_unreadable_labels_close_the_job_without_proposals(): void
    {
        $this->unlock();
        AiSettings::put(['enabled' => true, 'provider' => 'api_anthropic', 'monthly_cap_chf' => 5, 'job_cap_chf' => 1, 'daily_jobs' => 10]);
        foreach ([
            ['refusal', 'refusée'], ['max_tokens', 'tronquée'], ['end_turn', 'illisible'],
        ] as [$stop, $expected]) {
            $job = $this->photoJob();
            $this->reply = fn () => $this->answer(['readable' => false, 'note' => 'reflet', 'fields' => []], $stop);
            $this->admin()->postJson('/gestion/api/ia/envois')->assertOk();
            $job->refresh();
            $this->assertSame(AiJob::FAILED, $job->status);
            $this->assertStringContainsString($expected, $job->error);
            $this->assertSame(0, $job->proposals()->count());
        }
    }

    public function test_certain_refusal_requeues_and_uncertain_failure_keeps_the_reservation(): void
    {
        $this->unlock();
        AiSettings::put(['enabled' => true, 'provider' => 'api_anthropic', 'monthly_cap_chf' => 5, 'job_cap_chf' => 1, 'max_attempts' => 2]);
        $job = $this->photoJob();
        $this->reply = fn () => throw new DispatchRefused('API Anthropic : refus HTTP 401.');
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk()->assertJsonPath('sent', 0)->assertJsonPath('left', 1);
        $this->assertSame(AiJob::PENDING, $job->fresh()->status);
        $this->assertEqualsWithDelta(0, (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->sum('amount_chf'), 0.0001);

        $this->reply = fn () => throw new \RuntimeException('API Anthropic : réponse HTTP 500, prise en compte inconnue.');
        $this->admin()->postJson('/gestion/api/ia/envois')->assertOk();
        $job->refresh();
        $this->assertSame(AiJob::SENT, $job->status);
        $this->assertStringContainsString('incertain', $job->error);
        $this->assertEqualsWithDelta(0.26, (float) DB::table('ai_ledger')->where('job_uuid', $job->uuid)->sum('amount_chf'), 0.0001);
    }

    public function test_estimate_is_an_upper_bound_and_sdk_client_refuses_without_a_key(): void
    {
        $provider = $this->app->make(AnthropicApiProvider::class);
        $this->assertSame(0.26, $provider->estimate(new AiJob));
        // Repli facturé au tarif le plus élevé connu ; modèle inconnu, idem.
        $this->assertGreaterThan(AnthropicApiProvider::cost(LabelRequest::MODEL, 1000, 1000), AnthropicApiProvider::cost('modele-inconnu', 1000, 1000));
        $this->expectException(DispatchRefused::class);
        (new SdkMessagesClient(''))->create(LabelRequest::params(Bottle::query()->firstOrFail(), 'x'));
    }

    public function test_request_schema_is_strict_and_label_fields_are_proposable(): void
    {
        $this->assertSame([], array_diff(LabelRequest::FIELDS, array_keys(AiPayload::PROPOSABLE)));
        foreach (['description', 'nose', 'palate', 'finish', 'character'] as $never) {
            $this->assertNotContains($never, LabelRequest::FIELDS);
        }
        $schema = LabelRequest::schema();
        $this->assertFalse($schema['additionalProperties']);
        $this->assertFalse($schema['properties']['fields']['items']['additionalProperties']);
        $this->assertSame(LabelRequest::FIELDS, $schema['properties']['fields']['items']['properties']['field']['enum']);
    }

    public function test_response_parser_normalises_values_and_never_trusts_the_engine(): void
    {
        $row = fn (string $field, $value, $conf = 0.9, $seen = true) => ['field' => $field, 'value' => $value, 'confidence' => $conf, 'seen_on_label' => $seen];
        $out = LabelResponse::parse(json_encode(['readable' => true, 'note' => str_repeat('n', 300), 'fields' => [
            $row('abv', '43,5 %'), $row('volume_ml', '0,7 l'), $row('vintage', '2012'), $row('bottled_year', '2099'),
            $row('name', 'Premier', 0.4), $row('name', 'Second', 0.8), $row('brand', "\x01"), $row('cask', str_repeat('x', 201)),
            $row('inconnu', 'x'), $row('age_years', '12.5'), $row('region', 'Speyside', 7), $row('batch', 'B1', 'haut'),
        ]]));
        $byField = collect($out['items'])->keyBy('field');
        $this->assertSame(43.5, $byField['abv']['value']);
        $this->assertSame(700, $byField['volume_ml']['value']);
        $this->assertSame(2012, $byField['vintage']['value']);
        $this->assertSame('Second', $byField['name']['value']);
        $this->assertSame(1.0, $byField['region']['confidence']);
        $this->assertSame(['abv', 'name', 'region', 'vintage', 'volume_ml'], $byField->keys()->sort()->values()->all());
        $this->assertSame(7, $out['skipped']);
        $this->assertSame(200, mb_strlen($out['note']));
        $this->expectException(\UnexpectedValueException::class);
        LabelResponse::parse('pas du json');
    }
}
