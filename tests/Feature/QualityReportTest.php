<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\Media;
use App\Models\Source;
use App\Quality\QualityReport;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Décision 0032 : contrôle qualité déterministe, sans IA, en lecture seule. */
class QualityReportTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/gestion/api/qualite';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function report(): array
    {
        return $this->actingAs($this->makeAdmin())->getJson(self::URL)->assertOk()->json();
    }

    private function item(array $report, Bottle $b): ?array
    {
        return collect($report['items'])->firstWhere('id', $b->uuid);
    }

    private function codes(array $report, Bottle $b): array
    {
        return collect($this->item($report, $b)['issues'] ?? [])->pluck('code')->sort()->values()->all();
    }

    private function copy(Bottle $base, array $attrs): Bottle
    {
        return tap($base->replicate(['uuid']), fn (Bottle $b) => $b->forceFill(['uuid' => (string) Str::uuid7()] + $attrs)->saveQuietly());
    }

    public function test_requires_an_administrator_with_confirmed_two_factor(): void
    {
        $this->getJson(self::URL)->assertUnauthorized();
        $this->actingAs($this->makeAdmin(twoFactor: false))->getJson(self::URL)->assertStatus(403);
    }

    public function test_each_rule_is_reported_with_its_severity_and_nothing_is_written(): void
    {
        $base = Bottle::query()->whereNull('archived_at')->whereHas('media', fn ($q) => $q->where('kind', 'harmonized')->where('guest_visible', true))->orderBy('id')->firstOrFail();
        $dup = $this->copy($base, ['country' => null, 'description' => ' ', 'story_text' => 'Une histoire', 'story_validated_at' => null]);
        $sim = $this->copy($base, ['name' => 'Simulation', 'draft_source' => Bottle::DRAFT_SIMULATION]);
        $archived = $this->copy($base, ['name' => 'Archivée', 'archived_at' => now()]);
        Media::query()->create([
            'uuid' => (string) Str::uuid7(), 'bottle_id' => $dup->id, 'kind' => 'harmonized', 'variant' => 'detail', 'path' => 'x.webp', 'mime' => 'image/webp',
            'sha256' => str_repeat('a', 64), 'guest_visible' => false, 'needs_owner_review' => true,
        ]);
        $before = DB::table('bottles')->max('updated_at');

        $r = $this->report();
        $this->assertSame(['description_missing', 'duplicate', 'identity_missing', 'no_source', 'photo_missing', 'photo_pending', 'profile_missing', 'story_unvalidated', 'uncertain'], $this->codes($r, $dup));
        $item = $this->item($r, $dup);
        $this->assertSame('a_corriger', $item['worst']);
        $this->assertSame($this->item($r, $base)['state']['missing'] + 1, $item['state']['missing']);
        $this->assertStringContainsString('pays', collect($item['issues'])->firstWhere('code', 'identity_missing')['detail']);
        $this->assertStringContainsString($base->name, collect($item['issues'])->firstWhere('code', 'duplicate')['detail']);
        // Une simulation IA et une fiche archivée ne sont jamais contrôlées.
        $this->assertNull($this->item($r, $sim));
        $this->assertNull($this->item($r, $archived));
        $this->assertContains('duplicate', $this->codes($r, $base));
        // Vignette de gestion quand une image existe, sinon rien.
        $this->assertStringContainsString('/media/', (string) $this->item($r, $base)['thumb']);
        $this->assertSame($before, DB::table('bottles')->max('updated_at'));
        // Les items les plus graves d'abord.
        $rank = ['a_corriger' => 0, 'a_verifier' => 1, 'info' => 2];
        $order = array_map(fn ($i) => $rank[$i['worst']], $r['items']);
        $sorted = $order;
        sort($sorted);
        $this->assertSame($sorted, $order);
    }

    public function test_sourced_or_verified_fields_count_as_verified_and_an_absent_story_is_not_a_defect(): void
    {
        $b = Bottle::query()->whereNull('archived_at')->orderBy('id')->firstOrFail();
        $b->forceFill(['story_text' => null, 'brand' => 'Marque', 'country' => 'Écosse', 'abv' => 46, 'volume_ml' => 700])->saveQuietly();
        foreach (['identity.name', 'identity.country', 'identity.abv', 'identity.volume_ml', 'identity.brand'] as $i => $field) {
            FieldProvenance::query()->updateOrCreate(['bottle_id' => $b->id, 'field' => $field], ['certainty' => $i % 2 ? 'sourced' : 'verified_by_owner']);
        }
        Source::query()->create(['bottle_id' => $b->id, 'type' => 'official', 'title' => 'Site du producteur']);

        $item = $this->item($this->report(), $b);
        $codes = collect($item['issues'] ?? [])->pluck('code')->all();
        $this->assertNotContains('uncertain', $codes);
        $this->assertNotContains('identity_missing', $codes);
        $this->assertNotContains('no_source', $codes);
        $this->assertNotContains('story_unvalidated', $codes);
        if ($item) {
            $this->assertSame(['verified' => 5, 'uncertain' => 0, 'missing' => 0], $item['state']);
        }

        // Statut et provenance par champ (mandat du 27.12) : vérifié par moi ou sourcé ; estimé ; inconnu.
        FieldProvenance::query()->where('bottle_id', $b->id)->where('field', 'identity.country')->update(['certainty' => 'estimated']);
        $b->forceFill(['volume_ml' => null])->saveQuietly();
        $fields = collect(QualityReport::forBottle($b->fresh())['fields'])->keyBy('field');
        $this->assertSame(['name', 'country', 'abv', 'volume_ml', 'maker'], $fields->keys()->all());
        $this->assertSame(['verified', 'verified_by_owner'], [$fields['name']['status'], $fields['name']['provenance']]);
        $this->assertSame(['estimated', 'estimated'], [$fields['country']['status'], $fields['country']['provenance']]);
        $this->assertSame(['verified', 'verified_by_owner'], [$fields['abv']['status'], $fields['abv']['provenance']]);
        $this->assertSame(['unknown', null], [$fields['volume_ml']['status'], $fields['volume_ml']['provenance']]);
        $this->assertSame('verified', $fields['maker']['status']);
    }

    public function test_visuals_are_checked_like_the_card_variant_by_variant_and_on_disk(): void
    {
        Storage::fake('local');
        $base = Bottle::query()->whereNull('archived_at')->orderBy('id')->firstOrFail();
        $media = function (Bottle $b, string $variant, bool $alpha, bool $onDisk = true) {
            $path = 'media/'.Str::uuid7().'.webp';
            if ($onDisk) {
                Storage::disk('local')->put($path, 'x');
            }
            Media::query()->create([
                'uuid' => (string) Str::uuid7(), 'bottle_id' => $b->id, 'kind' => 'harmonized', 'variant' => $variant, 'path' => $path, 'mime' => 'image/webp',
                'sha256' => str_repeat('b', 64), 'guest_visible' => true, 'has_alpha' => $alpha, 'is_primary' => true,
            ]);
        };
        $mixed = $this->copy($base, ['name' => 'Miniature détourée, détail opaque']);
        $media($mixed, 'thumb', true);
        $media($mixed, 'detail', false);
        $lost = $this->copy($base, ['name' => 'Détail absent du disque']);
        $media($lost, 'thumb', true);
        $media($lost, 'detail', true, false);
        $half = $this->copy($base, ['name' => 'Miniature seule']);
        $media($half, 'thumb', true);
        $complete = $this->copy($base, ['name' => 'Visuel complet']);
        $media($complete, 'thumb', true);
        $media($complete, 'detail', true);

        $r = $this->report();
        $issue = fn (Bottle $b, string $code) => collect($this->item($r, $b)['issues'] ?? [])->firstWhere('code', $code);
        $this->assertSame('détail', $issue($mixed, 'photo_opaque')['detail']);
        $this->assertSame('a_verifier', $issue($mixed, 'photo_opaque')['severity']);
        $this->assertNull($issue($mixed, 'photo_incomplete'));
        $this->assertSame('détail : fichier introuvable', $issue($lost, 'photo_incomplete')['detail']);
        $this->assertSame('a_corriger', $issue($lost, 'photo_incomplete')['severity']);
        $this->assertSame('détail absente', $issue($half, 'photo_incomplete')['detail']);
        foreach (['photo_missing', 'photo_incomplete', 'photo_opaque'] as $code) {
            $this->assertNull($issue($complete, $code));
        }
    }

    public function test_the_page_is_served_to_the_administrator(): void
    {
        $this->actingAs($this->makeAdmin())->get('/gestion/qualite')->assertOk();
    }

    public function test_single_bottle_check_uses_the_same_rules_and_requires_two_factor(): void
    {
        $base = Bottle::query()->whereNull('archived_at')->whereHas('media', fn ($q) => $q->where('kind', 'harmonized')->where('guest_visible', true))->orderBy('id')->firstOrFail();
        $dup = $this->copy($base, ['country' => null, 'description' => ' ']);
        $url = fn (Bottle $b) => '/gestion/api/collection/bottles/'.$b->uuid.'/qualite';

        $this->getJson($url($dup))->assertUnauthorized();
        $admin = $this->makeAdmin();
        $this->actingAs($admin)->getJson('/gestion/api/collection/bottles/'.Str::uuid7().'/qualite')->assertNotFound();

        $report = $this->actingAs($admin)->getJson(self::URL)->assertOk()->json();
        $one = $this->actingAs($admin)->getJson($url($dup))->assertOk()->json('quality');
        $this->assertSame($dup->uuid, $one['id']);
        $this->assertSame($this->item($report, $dup)['issues'], $one['issues']);
        $this->assertContains('duplicate', array_column($one['issues'], 'code'));
        $this->assertContains('identity_missing', array_column($one['issues'], 'code'));

        // Une simulation n'est pas comptée comme doublon de la fiche ; la fiche simulée reste contrôlable.
        $sim = $this->copy($base, ['name' => 'Simulation', 'draft_source' => Bottle::DRAFT_SIMULATION]);
        $this->actingAs($admin)->getJson($url($sim))->assertOk()->assertJsonPath('quality.id', $sim->uuid);
    }
}
