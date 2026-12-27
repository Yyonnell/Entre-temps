<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\Media;
use App\Models\User;
use Database\Seeders\ReferenceDataSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Mandat ergonomie du 27.12 : correction manuelle du cadrage de la photo publiable. L'original reste
 * privé et intact ; rien n'est déformé (cadrage 4:5 « contain » de la zone retenue).
 */
class PhotoFramingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Bottle $bottle;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(ReferenceDataSeeder::class);
        $this->admin = $this->makeAdmin();
        Storage::fake('local');
        $id = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', ['category' => 'whisky', 'name' => 'Glen Fictif 12 ans', 'published' => true])
            ->assertCreated()->json('bottle.id');
        $this->bottle = Bottle::query()->where('uuid', $id)->firstOrFail();
        // Moitié gauche rouge, moitié droite bleue : la zone retenue se lit à la couleur du centre.
        $img = imagecreatetruecolor(1000, 1000);
        imagefilledrectangle($img, 0, 0, 499, 999, imagecolorallocate($img, 220, 20, 20));
        imagefilledrectangle($img, 500, 0, 999, 999, imagecolorallocate($img, 20, 20, 220));
        $path = tempnam(sys_get_temp_dir(), 'et-cadrage').'.png';
        imagepng($img, $path);
        $this->actingAs($this->admin)->post($this->url('photo'), ['photo' => new UploadedFile($path, 'photo.png', 'image/png', null, true)], ['Accept' => 'application/json'])->assertOk();
        @unlink($path);
    }

    private function url(string $end): string
    {
        return "/gestion/api/collection/bottles/{$this->bottle->uuid}/{$end}";
    }

    /** @return array{0: int, 1: int, 2: int} */
    private function centre(Media $m): array
    {
        $img = imagecreatefromstring(Storage::disk('local')->get($m->path));
        $c = imagecolorat($img, intdiv(imagesx($img), 2), intdiv(imagesy($img), 2));

        return [($c >> 16) & 0xFF, ($c >> 8) & 0xFF, $c & 0xFF];
    }

    private function master(): Media
    {
        return Media::query()->where('bottle_id', $this->bottle->id)->where('kind', 'harmonized')->where('variant', 'master')->firstOrFail();
    }

    public function test_reframing_rebuilds_the_publishable_photo_from_the_untouched_private_original(): void
    {
        $original = Media::query()->where('kind', 'original')->firstOrFail();
        $originalBytes = Storage::disk('local')->get($original->path);
        $before = Media::query()->where('kind', 'harmonized')->pluck('path')->all();

        $r = $this->actingAs($this->admin)->postJson($this->url('photo/cadrage'), ['rotate' => 0, 'crop' => ['x' => 0.5, 'y' => 0, 'w' => 0.5, 'h' => 1]])->assertOk();

        // L'original n'a pas changé ; les trois tailles publiables sont recalculées, les anciennes effacées.
        $this->assertSame($originalBytes, Storage::disk('local')->get($original->fresh()->path));
        $this->assertSame(1, Media::query()->where('kind', 'original')->count());
        $this->assertSame(3, Media::query()->where('kind', 'harmonized')->count());
        foreach ($before as $p) {
            Storage::disk('local')->assertMissing($p);
        }
        $master = $this->master();
        $this->assertSame([1600, 2000], [$master->width, $master->height], 'toujours 4:5');
        [$red, , $blue] = $this->centre($master);
        $this->assertGreaterThan($red, $blue, 'seule la moitié bleue est retenue');
        $this->assertTrue($master->guest_visible && $master->is_primary);
        $this->assertSame($original->id, $master->derived_from_id);
        $this->assertEquals(['rotate' => 0, 'crop' => ['x' => 0.5, 'y' => 0, 'w' => 0.5, 'h' => 1]], $master->processing['framing']);
        $this->assertNotNull(collect($r->json('bottle.photos'))->where('kind', 'harmonized')->firstWhere('variant', 'master')['framing']);
        $this->assertDatabaseHas('audit_log', ['action' => 'bottle.photo_reframed', 'target_id' => $this->bottle->uuid]);

        // Pas de déformation : une zone carrée (500 × 1000 tournée d'un quart) reste entière, centrée.
        $this->actingAs($this->admin)->postJson($this->url('photo/cadrage'), ['rotate' => 90, 'crop' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]])->assertOk();
        $this->assertSame(1, Media::query()->where('kind', 'original')->count());
        $this->assertSame(3, Media::query()->where('kind', 'harmonized')->count());
    }

    public function test_invalid_zones_are_refused_and_nothing_changes(): void
    {
        $paths = Media::query()->pluck('path')->sort()->values()->all();
        foreach ([
            ['rotate' => 45, 'crop' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]],
            ['rotate' => 0, 'crop' => ['x' => 0, 'y' => 0, 'w' => 0.1, 'h' => 1]],
            ['rotate' => 0, 'crop' => ['x' => 0.6, 'y' => 0, 'w' => 0.6, 'h' => 1]],
            ['rotate' => 0, 'crop' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1, 'autre' => 1]],
            ['rotate' => 0],
        ] as $body) {
            $this->actingAs($this->admin)->postJson($this->url('photo/cadrage'), $body)->assertUnprocessable();
        }
        $this->assertSame($paths, Media::query()->pluck('path')->sort()->values()->all());
    }

    public function test_only_the_photo_from_the_original_can_be_reframed_and_only_by_the_host(): void
    {
        $zone = ['rotate' => 0, 'crop' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]];
        // Un visuel détouré ou importé suit la bouteille : pas de recadrage manuel.
        Media::query()->where('kind', 'harmonized')->update(['processing_method' => 'segmentation_composite']);
        $this->actingAs($this->admin)->postJson($this->url('photo/cadrage'), $zone)->assertUnprocessable()
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'détouré'));

        $this->app['auth']->forgetGuards();
        $this->postJson($this->url('photo/cadrage'), $zone)->assertUnauthorized();
    }

    public function test_raw_variants_left_behind_an_approved_cutout_are_never_reframed(): void
    {
        // Cas réel : après l'approbation d'un détourage, les dérivés bruts de l'original restent en base, non principaux.
        $original = Media::query()->where('kind', 'original')->firstOrFail();
        Media::query()->where('kind', 'harmonized')->update(['is_primary' => false, 'guest_visible' => false]);
        foreach (['master', 'detail', 'thumb'] as $variant) {
            Storage::disk('local')->put("media/{$this->bottle->uuid}/cutout-{$variant}.webp", 'x');
            Media::query()->create([
                'uuid' => (string) Str::uuid7(), 'bottle_id' => $this->bottle->id, 'kind' => 'harmonized', 'variant' => $variant,
                'path' => "media/{$this->bottle->uuid}/cutout-{$variant}.webp", 'mime' => 'image/webp', 'width' => 10, 'height' => 10, 'has_alpha' => true,
                'sha256' => str_repeat('a', 64), 'guest_visible' => true, 'is_primary' => true, 'origin' => 'derived',
                'processing_method' => 'segmentation_composite', 'derived_from_id' => $original->id, 'rights_holder' => 'Lionel',
            ]);
        }
        $before = Media::query()->orderBy('id')->get(['id', 'path', 'is_primary', 'guest_visible'])->toArray();

        $this->actingAs($this->admin)->postJson($this->url('photo/cadrage'), ['rotate' => 0, 'crop' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]])
            ->assertUnprocessable()->assertJsonPath('message', fn ($m) => str_contains($m, 'détouré'));
        $this->assertSame($before, Media::query()->orderBy('id')->get(['id', 'path', 'is_primary', 'guest_visible'])->toArray());
    }
}
