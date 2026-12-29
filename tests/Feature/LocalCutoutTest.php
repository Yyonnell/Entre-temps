<?php

namespace Tests\Feature;

use App\Cutout\LocalCutout;
use App\Models\Bottle;
use App\Models\Media;
use App\Models\User;
use App\Support\BottlePhoto;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Décision 0029 : détourage automatique local, sans IA externe ni abonnement. */
class LocalCutoutTest extends TestCase
{
    use RefreshDatabase;

    private string $tmp;

    private $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir().'/et-cut-'.bin2hex(random_bytes(4));
        mkdir($this->tmp.'/storage/app/private', 0700, true);
        $this->app->useStoragePath($this->tmp.'/storage');
        Config::set('filesystems.disks.local.root', $this->tmp.'/storage/app/private');
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->tmp);
        parent::tearDown();
    }

    private function admin(): static
    {
        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    /** Photo fictive 400 × 600 : bouteille sombre (70/40/20) sur fond clair. */
    private function photo(int $w = 400, int $h = 600): \GdImage
    {
        $img = imagecreatetruecolor($w, $h);
        imagefill($img, 0, 0, imagecolorallocate($img, 240, 240, 236));
        imagefilledrectangle($img, (int) ($w * 0.38), (int) ($h * 0.1), (int) ($w * 0.62), (int) ($h * 0.92), imagecolorallocate($img, 70, 40, 20));

        return $img;
    }

    /** Masque en luminance (blanc = bouteille), éventuellement réduit. */
    private function mask(int $w = 400, int $h = 600): \GdImage
    {
        $m = imagecreatetruecolor($w, $h);
        imagefilledrectangle($m, (int) ($w * 0.38), (int) ($h * 0.1), (int) ($w * 0.62), (int) ($h * 0.92), imagecolorallocate($m, 255, 255, 255));

        return $m;
    }

    private function file(\GdImage $img, string $format = 'png'): UploadedFile
    {
        $path = $this->tmp.'/'.bin2hex(random_bytes(4)).'.'.$format;
        $format === 'png' ? imagepng($img, $path) : imagejpeg($img, $path);

        return new UploadedFile($path, 'masque.'.$format, $format === 'png' ? 'image/png' : 'image/jpeg', null, true);
    }

    /** @return array{0: Bottle, 1: Media} fiche avec photo fictive (original privé) */
    private function bottleWithPhoto(): array
    {
        $bottle = Bottle::query()->whereNull('archived_at')->orderBy('id')->firstOrFail();
        $this->admin()->post("/gestion/api/collection/bottles/{$bottle->uuid}/photo", ['photo' => $this->file($this->photo(), 'jpg')], ['Accept' => 'application/json'])->assertOk();

        return [$bottle, Media::query()->where('bottle_id', $bottle->id)->where('kind', 'original')->sole()];
    }

    private function send(Bottle $bottle, Media $original, \GdImage|UploadedFile $mask, array $extra = [])
    {
        return $this->admin()->post("/gestion/api/collection/bottles/{$bottle->uuid}/detourage", $extra + [
            'masque' => $mask instanceof UploadedFile ? $mask : $this->file($mask),
            'original' => $original->uuid,
            'photo_sha256' => hash_file('sha256', Storage::disk('local')->path($original->path)),
            'model' => 'u2netp',
        ], ['Accept' => 'application/json']);
    }

    public function test_requires_an_administrator_with_confirmed_two_factor(): void
    {
        [$bottle] = $this->bottleWithPhoto();
        $this->app['auth']->forgetGuards();
        $this->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/detourage")->assertUnauthorized();
        User::query()->delete();
        $this->actingAs($this->makeAdmin(twoFactor: false))->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/detourage")->assertStatus(403);
    }

    public function test_a_reduced_mask_becomes_a_private_faithful_visual_then_the_primary_photo(): void
    {
        [$bottle, $original] = $this->bottleWithPhoto();
        $before = Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('is_primary', true)->pluck('id');

        // Masque calculé à résolution réduite (même proportions) : accepté, visuel privé en attente.
        $r = $this->send($bottle, $original, $this->mask(320, 480))->assertOk();
        $source = $r->json('source');
        $pending = LocalCutout::pending($bottle)->get();
        $this->assertCount(3, $pending);
        $this->assertTrue($pending->every(fn (Media $m) => ! $m->guest_visible && ! $m->is_primary && $m->has_alpha));
        $this->assertSame(['source' => $source, 'model' => 'u2netp'], collect($r->json('bottle.photos'))->firstWhere('variant', 'master')['cutout'] ?? collect($r->json('bottle.photos'))->whereNotNull('cutout')->first()['cutout']);
        Http::assertNothingSent();

        // Fidélité : la partie opaque garde la couleur de la photo (à la compression WebP près).
        $master = BottlePhoto::decode(Storage::disk('local')->path($pending->firstWhere('variant', 'master')->path));
        [$sum, $n] = [[0, 0, 0], 0];
        for ($y = 0; $y < imagesy($master); $y += 7) {
            for ($x = 0; $x < imagesx($master); $x += 7) {
                $p = imagecolorat($master, $x, $y);
                if ((($p >> 24) & 0x7F) === 0) {
                    $n++;
                    $sum = [$sum[0] + (($p >> 16) & 0xFF), $sum[1] + (($p >> 8) & 0xFF), $sum[2] + ($p & 0xFF)];
                }
            }
        }
        $this->assertGreaterThan(100, $n);
        $this->assertEqualsWithDelta([70, 40, 20], array_map(fn ($v) => $v / $n, $sum), 8);

        // Le visuel ne passe pas par la validation des visuels importés.
        $this->admin()->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/visuals/{$pending->first()->uuid}/approve")->assertNotFound();
        // Validation : empreinte exacte exigée ; il devient la photo principale, l'ancienne ne l'est plus.
        $this->admin()->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/detourage/validation", ['source' => str_repeat('0', 64)])->assertUnprocessable();
        $this->admin()->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/detourage/validation", ['source' => $source])->assertOk();
        $this->assertSame(3, Media::query()->whereIn('id', $pending->pluck('id'))->where('is_primary', true)->where('guest_visible', true)->where('needs_owner_review', false)->count());
        $this->assertSame(0, Media::query()->whereIn('id', $before)->where('is_primary', true)->count());
        $this->assertSame(0, LocalCutout::pending($bottle)->count());
        $this->assertDatabaseHas('audit_log', ['action' => 'bottle.cutout_approved']);
    }

    public function test_doubtful_or_stale_masks_are_refused_and_a_refusal_deletes_only_the_proposal(): void
    {
        [$bottle, $original] = $this->bottleWithPhoto();
        $this->send($bottle, $original, $this->mask(300, 600))->assertUnprocessable()->assertJsonValidationErrors('masque'); // proportions
        $this->send($bottle, $original, $this->mask(200, 300))->assertUnprocessable()->assertJsonValidationErrors('masque'); // trop petit
        $this->send($bottle, $original, $this->file($this->mask(), 'jpg'))->assertUnprocessable()->assertJsonValidationErrors('masque'); // pas un PNG
        $full = imagecreatetruecolor(400, 600);
        imagefill($full, 0, 0, imagecolorallocate($full, 255, 255, 255));
        $this->send($bottle, $original, $full)->assertUnprocessable()->assertJsonPath('errors.visual.0', fn ($m) => str_contains($m, 'transparent'));
        $this->send($bottle, $original, $this->mask(), ['photo_sha256' => str_repeat('a', 64)])->assertUnprocessable()->assertJsonValidationErrors('photo_sha256');
        $this->send($bottle, $original, $this->mask(), ['model' => 'service-en-ligne'])->assertUnprocessable()->assertJsonValidationErrors('model');
        $other = Bottle::query()->whereNull('archived_at')->where('id', '<>', $bottle->id)->orderBy('id')->firstOrFail();
        $this->admin()->post("/gestion/api/collection/bottles/{$other->uuid}/detourage", [
            'masque' => $this->file($this->mask()), 'original' => $original->uuid,
            'photo_sha256' => hash_file('sha256', Storage::disk('local')->path($original->path)), 'model' => 'u2netp',
        ], ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('photo_sha256'); // original d'une autre fiche
        $this->assertSame(0, LocalCutout::pending($bottle)->count());

        // Un nouveau détourage remplace le précédent ; le refus supprime seulement la proposition.
        $first = $this->send($bottle, $original, $this->mask())->json('source');
        $paths = LocalCutout::pending($bottle)->pluck('path');
        $second = $this->send($bottle, $original, $this->mask(320, 480))->json('source');
        $this->assertCount(3, LocalCutout::pending($bottle)->get());
        $this->admin()->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/detourage/refus", ['source' => $first])->assertUnprocessable();
        foreach ($paths as $p) {
            Storage::disk('local')->assertMissing($p);
        }
        $this->admin()->postJson("/gestion/api/collection/bottles/{$bottle->uuid}/detourage/refus", ['source' => $second])->assertOk();
        $this->assertSame(0, LocalCutout::pending($bottle)->count());
        $this->assertSame(1, Media::query()->where('bottle_id', $bottle->id)->where('kind', 'original')->count());
        $this->assertSame(3, Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('is_primary', true)->count());
    }

    public function test_a_pending_cutout_never_reaches_the_card(): void
    {
        [$bottle, $original] = $this->bottleWithPhoto();
        $bottle->forceFill(['published_at' => now()])->save();
        $this->send($bottle, $original, $this->mask())->assertOk();
        $pending = LocalCutout::pending($bottle)->get();
        [, $token] = $this->newLink();
        $cookie = $this->openCardSession($token);
        $this->app['auth']->forgetGuards();
        $json = $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $cookie)->getJson('/api/card/bottles')->assertOk()->getContent();
        foreach ($pending as $m) {
            $this->assertStringNotContainsString($m->uuid, (string) $json);
        }
        $this->assertStringNotContainsString('detourage', (string) $json);
    }

    public function test_the_administration_allows_webassembly_but_the_card_does_not(): void
    {
        $admin = $this->admin()->get('/gestion/collection');
        $this->assertStringContainsString("'wasm-unsafe-eval'", (string) $admin->headers->get('Content-Security-Policy'));
        // Aperçu d'une photo encore sur l'appareil : images seulement, gestion seulement.
        $this->assertSame(1, substr_count((string) $admin->headers->get('Content-Security-Policy'), 'blob:'));
        $this->assertStringContainsString("img-src 'self' data: blob:;", (string) $admin->headers->get('Content-Security-Policy'));
        $this->app['auth']->forgetGuards();
        $card = (string) $this->get('/')->headers->get('Content-Security-Policy');
        $this->assertStringNotContainsString('wasm', $card);
        $this->assertStringNotContainsString('blob:', $card);
    }
}
