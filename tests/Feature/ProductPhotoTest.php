<?php

namespace Tests\Feature;

use App\Merchant\ProductPhoto;
use App\Merchant\PublicFetch;
use App\Models\Bottle;
use App\Models\Media;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Décision 0105 : photo du producteur quand le détourage échoue. Pages et images fictives, aucun appel réel. */
class ProductPhotoTest extends TestCase
{
    use RefreshDatabase;

    private const NAME = 'Rhum Fictif Ambré 12 ans';

    private const KNOWN = ['abv' => 43.5, 'volume_ml' => 700, 'age_years' => 12];

    private User $admin;

    private Bottle $bottle;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Http::preventStrayRequests();
        Cache::flush();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        $this->app->bind(PublicFetch::class, fn () => new class extends PublicFetch
        {
            protected function resolve(string $host): array
            {
                return ['93.184.216.34'];
            }

            protected function peer(Response $response): ?string
            {
                return '93.184.216.34';
            }
        });
        $id = $this->actingAs($this->admin)->postJson('/gestion/api/collection/bottles', ['category' => 'rhum', 'name' => self::NAME, 'abv' => 43.5, 'volume_ml' => 700, 'age_years' => 12, 'published' => false, 'sources' => []])->assertCreated()->json('bottle.id');
        $this->bottle = Bottle::query()->where('uuid', $id)->firstOrFail();
    }

    private function page(array $photo = [], string $text = 'Rhum Fictif Ambré 12 ans, 43,5 %, 70 cl.'): array
    {
        return ['url' => 'https://maison-fictive.ch/ambre', 'site' => 'maison-fictive.ch', 'text' => $text,
            'photo' => $photo + ['url' => 'https://maison-fictive.ch/ambre.png', 'name' => self::NAME, 'license' => 'https://creativecommons.org/licenses/by/4.0/']];
    }

    private function image(bool $transparent): string
    {
        $img = imagecreatetruecolor(600, 900);
        imagealphablending($img, false);
        imagesavealpha($img, true);
        imagefill($img, 0, 0, $transparent ? imagecolorallocatealpha($img, 0, 0, 0, 127) : imagecolorallocate($img, 255, 255, 255));
        imagefilledrectangle($img, 200, 60, 400, 860, imagecolorallocate($img, 120, 60, 20));
        ob_start();
        imagepng($img);

        return (string) ob_get_clean();
    }

    private function site(bool $transparent): void
    {
        Http::fake(['*/robots.txt' => Http::response('', 404), 'maison-fictive.ch/*' => Http::response($this->image($transparent), 200, ['Content-Type' => 'image/png'])]);
    }

    private function photo(): UploadedFile
    {
        return new UploadedFile(base_path('tests/fixtures/gps-fictif.jpg'), 'face.jpg', 'image/jpeg', null, true);
    }

    private function url(string $action): string
    {
        return "/gestion/api/collection/bottles/{$this->bottle->uuid}/photo{$action}";
    }

    public function test_only_this_exact_edition_is_offered_and_doubt_needs_the_host(): void
    {
        $offer = fn (array $page, array $known = self::KNOWN) => ProductPhoto::offers(self::NAME, $known, [$page])[0] ?? null;
        $sure = $offer($this->page());
        $this->assertSame([true, [], 'Licence CC BY'], [$sure['sure'], $sure['unsure'], $sure['rights']]);
        $this->assertStringNotContainsString('ambre.png', (string) json_encode($sure), 'l’adresse de l’image reste sur le serveur');
        // Éditions ressemblantes : autre degré, autre finition, autre âge.
        $this->assertNull($offer($this->page([], 'Rhum Fictif Ambré 12 ans, 58 %, 70 cl.')));
        $this->assertNull($offer($this->page(['name' => self::NAME.' Brut de fût'])));
        $this->assertNull($offer($this->page(['name' => 'Rhum Fictif Ambré 15 ans'])));
        // Repère non écrit, ou inconnu de la fiche : à comparer par l'hôte.
        $this->assertSame([false, ['contenance']], [($o = $offer($this->page([], 'Rhum à 43,5 %, 50 cl.')))['sure'], array_values(array_diff($o['unsure'], ['âge']))]);
        $this->assertSame([false, ['degré']], [($o = $offer($this->page(), ['volume_ml' => 700]))['sure'], $o['unsure']]);
        // Sans licence, ou avec une licence qui interdit de détourer : jamais d'elle-même.
        config(['entretemps.photos.authorised_sites' => []]);
        foreach ([null, 'https://creativecommons.org/licenses/by-nd/4.0/', 'https://maison-fictive.ch/conditions'] as $license) {
            $this->assertSame([false, null], [($o = $offer($this->page(['license' => $license])))['sure'], $o['rights']]);
        }
        config(['entretemps.photos.authorised_sites' => ['maison-fictive.ch']]);
        $this->assertTrue($offer($this->page(['license' => null]))['sure']);
        // Tous les sites admis, marchands compris : l'édition exacte et une licence qui l'interdit comptent toujours.
        config(['entretemps.photos.authorised_sites' => ['*']]);
        $this->assertTrue($offer($this->page(['license' => null]))['sure']);
        $this->assertSame([false, 'Site autorisé par les hôtes'], [($o = $offer($this->page(['license' => null], 'Rhum à 43,5 %, 50 cl.')))['sure'], $o['rights']]);
        $this->assertFalse($offer($this->page(['license' => 'https://creativecommons.org/licenses/by-nd/4.0/']))['sure']);
        Http::assertNothingSent();
    }

    public function test_a_transparent_photo_replaces_mine_which_stays_and_comes_back(): void
    {
        $this->post($this->url(''), ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $this->post($this->url('/contre-etiquette'), ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $mine = Media::query()->where('bottle_id', $this->bottle->id)->where('is_primary', true)->pluck('id')->all();
        $this->site(true);
        $token = ProductPhoto::offers(self::NAME, self::KNOWN, [$this->page()])[0]['token'];
        $photos = collect($this->postJson($this->url('/source'), ['token' => $token])->assertOk()->json('bottle.photos'));
        $source = $photos->firstWhere('kind', 'reference');
        $this->assertSame(['maison-fictive.ch', false], [$source['source']['site'], $source['guestVisible']]);
        $this->assertSame([$source['id']], $photos->where('primary', true)->pluck('from')->unique()->values()->all());
        $this->assertSame([1, 1], [$photos->where('kind', 'original')->count(), $photos->where('kind', 'back_label')->count()]);
        // Remplacer encore ne cumule rien ; revenir rend exactement ma photo.
        $this->postJson($this->url('/source'), ['token' => $token])->assertOk();
        $this->assertSame([1, 3], [Media::query()->references()->count(), Media::query()->where('bottle_id', $this->bottle->id)->where('is_primary', true)->count()]);
        $this->postJson($this->url('/retour'))->assertOk();
        $this->assertSame($mine, Media::query()->where('bottle_id', $this->bottle->id)->where('is_primary', true)->pluck('id')->all());
        foreach (Media::query()->where('bottle_id', $this->bottle->id)->pluck('path') as $path) {
            Storage::disk('local')->assertExists($path);
        }
        // Ni la photo brute d'une source ni la contre-étiquette ne sortent de la gestion.
        $private = Media::query()->whereIn('kind', ['label', 'back_label', 'original'])->where('bottle_id', $this->bottle->id)->pluck('uuid');
        $this->app['auth']->forgetGuards();
        foreach ($private as $uuid) {
            $this->get(route('media.show', $uuid))->assertNotFound();
        }
        $this->postJson($this->url('/source'), ['token' => $token])->assertUnauthorized();
    }

    public function test_doubt_expiry_or_another_bottle_changes_nothing(): void
    {
        config(['entretemps.photos.authorised_sites' => []]);
        $this->site(false);
        $doubtful = ProductPhoto::offers(self::NAME, self::KNOWN, [$this->page(['license' => null])])[0]['token'];
        $this->postJson($this->url('/source'), ['token' => $doubtful])->assertUnprocessable();
        $this->postJson($this->url('/source'), ['token' => str_repeat('a', 40), 'confirmed' => true])->assertUnprocessable();
        $this->bottle->forceFill(['abv' => 58])->save();
        $this->postJson($this->url('/source'), ['token' => $doubtful, 'confirmed' => true])->assertUnprocessable();
        $this->assertSame(0, Media::query()->where('bottle_id', $this->bottle->id)->count());
        Http::assertNothingSent();
        $this->bottle->forceFill(['abv' => 43.5])->save();
        // Fond opaque : gardée en privé, l'écran la détoure puis la valide ; rien n'est publié avant.
        $photos = collect($this->postJson($this->url('/source'), ['token' => $doubtful, 'confirmed' => true])->assertOk()->json('bottle.photos'));
        $this->assertSame(['reference'], $photos->pluck('kind')->all());
        $mask = imagecreatetruecolor(300, 450);
        imagefilledrectangle($mask, 100, 30, 200, 430, imagecolorallocate($mask, 255, 255, 255));
        imagepng($mask, $file = (string) tempnam(sys_get_temp_dir(), 'masque'));
        $media = Media::query()->references()->sole();
        $r = $this->post("/gestion/api/collection/bottles/{$this->bottle->uuid}/detourage", ['masque' => new UploadedFile($file, 'm.png', 'image/png', null, true), 'original' => $media->uuid, 'photo_sha256' => $media->sha256, 'model' => 'u2netp'], ['Accept' => 'application/json'])->assertOk();
        $this->postJson("/gestion/api/collection/bottles/{$this->bottle->uuid}/detourage/validation", ['source' => $r->json('source')])->assertOk();
        $this->assertSame([$media->uuid], Media::query()->where('is_primary', true)->where('bottle_id', $this->bottle->id)->get()->map(fn ($m) => $m->processing['original'])->unique()->values()->all());
        $this->postJson($this->url('/retour'))->assertUnprocessable();
    }

    public function test_a_changed_mark_since_the_offer_cancels_the_automatic_choice(): void
    {
        $this->site(true);
        $token = ProductPhoto::offers(self::NAME, self::KNOWN, [$this->page()])[0]['token'];
        $use = fn (bool $confirmed = false) => $this->postJson($this->url('/source'), ['token' => $token, 'confirmed' => $confirmed]);
        // Comparée à 70 cl et 12 ans, devenue 50 cl, sans contenance ou 15 ans : plus la même bouteille, même confirmée.
        foreach ([['volume_ml' => 500], ['volume_ml' => null], ['age_years' => 15]] as $change) {
            $this->bottle->forceFill($change)->save();
            $use()->assertUnprocessable();
            $use(true)->assertUnprocessable();
            $this->bottle->forceFill(['volume_ml' => 700, 'age_years' => 12])->save();
        }
        // Édition ajoutée depuis, que la page n'écrit pas : l'hôte compare et décide.
        $this->bottle->forceFill(['edition' => 'Cuvée du phare'])->save();
        $this->assertStringContainsString('édition', $use()->assertUnprocessable()->json('message'));
        $this->assertSame(0, Media::query()->where('bottle_id', $this->bottle->id)->count());
        $use(true)->assertOk();
        $this->assertTrue(Media::query()->references()->sole()->processing['confirmed_by_host']);
    }

    public function test_a_failed_replacement_keeps_the_approved_photo(): void
    {
        $this->post($this->url(''), ['photo' => $this->photo()], ['Accept' => 'application/json'])->assertOk();
        $mine = Media::query()->where('bottle_id', $this->bottle->id)->where('is_primary', true)->pluck('id')->all();
        $body = $this->image(true);
        Http::fake(['*/robots.txt' => Http::response('', 404), 'maison-fictive.ch/*' => function () use (&$body) {
            return Http::response($body, 200, ['Content-Type' => 'image/png']);
        }]);
        $token = ProductPhoto::offers(self::NAME, self::KNOWN, [$this->page()])[0]['token'];
        $use = fn () => $this->postJson($this->url('/source'), ['token' => $token]);
        $first = $use()->assertOk()->json('photo');
        $shown = fn () => Media::query()->where('bottle_id', $this->bottle->id)->where('is_primary', true)->get();
        $same = function () use ($first, $shown) {
            $this->assertSame([3, [$first]], [$shown()->count(), $shown()->map(fn ($m) => $m->processing['original'])->unique()->values()->all()]);
            foreach (Media::query()->where('bottle_id', $this->bottle->id)->pluck('path') as $path) {
                Storage::disk('local')->assertExists($path);
            }
        };
        // Visuel transparent refusé au contrôle : rien ne change, et aucune copie ne traîne.
        $empty = imagecreatetruecolor(600, 900);
        imagealphablending($empty, false);
        imagesavealpha($empty, true);
        imagefill($empty, 0, 0, imagecolorallocatealpha($empty, 0, 0, 0, 127));
        ob_start();
        imagepng($empty);
        $body = (string) ob_get_clean();
        $use()->assertUnprocessable();
        $same();
        $this->assertSame([$first], Media::query()->references()->pluck('uuid')->all());
        // Fond opaque dont le détourage n'arrive jamais : l'ancienne reste affichée, avec sa source.
        $body = $this->image(false);
        $second = $use()->assertOk()->json('photo');
        $same();
        $this->assertSame([$first, $second], Media::query()->references()->orderBy('id')->pluck('uuid')->all());
        // Détourage réussi : bascule, puis l'ancienne s'en va. Ma photo revient toujours.
        $mask = imagecreatetruecolor(300, 450);
        imagefilledrectangle($mask, 100, 30, 200, 430, imagecolorallocate($mask, 255, 255, 255));
        imagepng($mask, $file = (string) tempnam(sys_get_temp_dir(), 'masque'));
        $media = Media::query()->where('uuid', $second)->sole();
        $cut = "/gestion/api/collection/bottles/{$this->bottle->uuid}/detourage";
        $r = $this->post($cut, ['masque' => new UploadedFile($file, 'm.png', 'image/png', null, true), 'original' => $second, 'photo_sha256' => $media->sha256, 'model' => 'u2netp'], ['Accept' => 'application/json'])->assertOk();
        $same();
        $this->postJson($cut.'/validation', ['source' => $r->json('source')])->assertOk();
        $this->assertSame([[$second], [$second]], [Media::query()->references()->pluck('uuid')->all(), $shown()->map(fn ($m) => $m->processing['original'])->unique()->values()->all()]);
        $this->postJson($this->url('/retour'))->assertOk();
        $this->assertSame($mine, $shown()->pluck('id')->all());
    }
}
