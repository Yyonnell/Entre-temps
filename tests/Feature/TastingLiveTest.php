<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\Media;
use App\Models\TastingEvent;
use App\Models\User;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Décision 0069 : étape choisie par l'hôte, bouteille en cours, révélation, résultats et bilan. */
class TastingLiveTest extends TestCase
{
    use RefreshDatabase;

    private const EVENT = '/api/card/degustation';

    private const DESK = '/gestion/api/degustations';

    private const NAMES = ['Glen d’Or 18 ans', 'Kumo Harmony'];

    private User $admin;

    private string $id;

    /** @var list<int> */
    private array $items;

    protected function setUp(): void
    {
        parent::setUp();
        config(['entretemps.guest.notebook' => true]);
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    private function desk(): static
    {
        $this->unencryptedCookies = [];

        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    private function device(?string $cookie = null): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->unencryptedCookies = [];
        $this->withCredentials();
        $cookie && $this->withUnencryptedCookie(config('entretemps.event_cookie'), $cookie);

        return $this;
    }

    private function start(string $mode = 'aveugle'): string
    {
        $this->id = $this->desk()->postJson(self::DESK, ['title' => 'Soirée', 'mode' => $mode])->assertCreated()->json('event.id');
        foreach (self::NAMES as $name) {
            $r = $this->desk()->postJson(self::DESK."/{$this->id}/bouteilles", ['bottle' => Bottle::query()->where('name', $name)->value('uuid')])->assertCreated();
        }
        $this->items = array_column($r->json('event.items'), 'item');
        $this->move('en_cours', $mode);

        return Str::after($this->desk()->postJson(self::DESK."/{$this->id}/lien")->assertCreated()->json('url'), '#degustation=');
    }

    private function move(string $status, string $mode = 'aveugle'): TestResponse
    {
        return $this->desk()->putJson(self::DESK."/{$this->id}", ['title' => 'Soirée', 'mode' => $mode, 'status' => $status])->assertOk();
    }

    private function scan(string $token): string
    {
        $r = $this->device()->postJson(self::EVENT.'/rejoindre', ['token' => $token])->assertCreated();

        return (string) $r->getCookie(config('entretemps.event_cookie'), false)?->getValue();
    }

    private function see(string $cookie): TestResponse
    {
        return $this->device($cookie)->getJson(self::EVENT."/{$this->id}")->assertOk();
    }

    /** @param  array<string, mixed>  $opinion */
    private function rate(string $cookie, int $glass, array $opinion): TestResponse
    {
        return $this->device($cookie)->putJson(self::EVENT."/{$this->id}/verres/{$glass}", $opinion);
    }

    public function test_the_host_moves_the_group_without_revealing_or_closing_anything(): void
    {
        $me = $this->scan($this->start());
        // Début : le premier verre est présenté, seulement par son numéro.
        $first = $this->see($me)->assertJsonPath('event.current', 1);
        $this->assertHidden($first);

        $r = $this->desk()->putJson(self::DESK."/{$this->id}/etape", ['item' => $this->items[1]])->assertOk()
            ->assertJsonPath('event.current', $this->items[1])->assertJsonPath('event.sheet.name', 'Kumo Harmony')->assertJsonPath('event.items.1.revealed', false);
        $this->assertArrayNotHasKey('hosts', $r->json('event.sheet'));
        $this->assertHidden($this->see($me)->assertJsonPath('event.current', 2));
        // Un verre précédent se termine quand on veut.
        $this->rate($me, 1, ['rating' => 4])->assertOk()->assertJsonPath('event.current', 2);

        // L'étape suit sa bouteille si l'ordre change ; un avis visant l'ancien ordre est refusé.
        $key = $this->see($me)->json('event.glasses.0.key');
        $this->desk()->putJson(self::DESK."/{$this->id}/ordre", ['order' => array_reverse($this->items)])->assertOk();
        $this->see($me)->assertJsonPath('event.current', 1);
        $this->rate($me, 1, ['rating' => 2, 'glass' => $key])->assertUnprocessable();
        $this->rate($me, 2, ['rating' => 5, 'glass' => $key])->assertOk();

        // Fin : plus d'étape en cours.
        $this->move('terminee');
        $this->see($me)->assertJsonPath('event.current', null);
        $this->desk()->putJson(self::DESK."/{$this->id}/etape", ['item' => $this->items[0]])->assertUnprocessable();
    }

    private function assertHidden(TestResponse $r): void
    {
        foreach (Bottle::query()->with('media')->whereIn('name', self::NAMES)->get() as $bottle) {
            foreach ([$bottle->name, $bottle->uuid, $bottle->nose, $bottle->story_text, $bottle->story_title, ...$bottle->media->pluck('uuid')] as $secret) {
                $secret && $this->assertStringNotContainsString(json_encode($secret, JSON_UNESCAPED_UNICODE), json_encode($r->json(), JSON_UNESCAPED_UNICODE));
            }
        }
        foreach ($r->json('event.glasses') as $glass) {
            foreach (['name', 'bottle', 'sheet', 'can_add'] as $field) {
                $this->assertArrayNotHasKey($field, $glass);
            }
        }
    }

    public function test_only_the_host_steers_and_only_within_the_event(): void
    {
        $me = $this->scan($this->start());
        $this->device($me)->putJson(self::DESK."/{$this->id}/etape", ['item' => $this->items[1]])->assertUnauthorized();
        $this->device($me)->putJson(self::DESK."/{$this->id}/resultats", ['shown' => true])->assertUnauthorized();
        $other = TastingEvent::query()->create(['uuid' => (string) Str::uuid(), 'title' => 'Autre', 'mode' => 'classique', 'status' => 'en_cours']);
        $this->desk()->putJson(self::DESK."/{$other->uuid}/etape", ['item' => $this->items[1]])->assertNotFound();
    }

    public function test_a_revealed_bottle_shows_its_public_sheet_and_photo_to_participants_only(): void
    {
        Storage::fake('local');
        // L'histoire validée suit la même règle que le nom ; non validée, elle n'est jamais transmise (retour du 02.01).
        Bottle::query()->where('name', self::NAMES[0])->update(['story_title' => 'Le secret du chai', 'story_text' => 'Née une nuit de tempête.', 'story_validated_at' => now()]);
        Bottle::query()->where('name', self::NAMES[1])->update(['story_title' => 'Brouillon', 'story_text' => 'À relire.', 'story_validated_at' => null]);
        $me = $this->scan($token = $this->start());
        $this->assertHidden($this->see($me));
        $stranger = $this->scan($this->startOther());
        $bottle = Bottle::query()->where('name', self::NAMES[0])->firstOrFail();
        $photo = Media::query()->where('bottle_id', $bottle->id)->where('kind', 'harmonized')->where('guest_visible', true)->first()
            ?? $bottle->media()->create(['uuid' => (string) Str::uuid(), 'kind' => 'harmonized', 'variant' => 'detail', 'path' => 'x.webp', 'mime' => 'image/webp', 'guest_visible' => true, 'is_primary' => true]);
        Storage::disk('local')->put($photo->path, 'image');
        $url = "/media/{$photo->uuid}";

        $this->device($me)->get($url)->assertNotFound();
        $this->desk()->putJson(self::DESK."/{$this->id}/bouteilles/{$this->items[0]}/revelation", ['revealed' => true])->assertOk();
        $sheet = $this->see($me)->json('event.glasses.0.sheet');
        $this->assertSame($bottle->name, $sheet['name']);
        // Liste blanche exacte : ni avis des hôtes, ni notes externes, ni sources, ni identifiant.
        $this->assertEqualsCanonicalizing(['name', 'category', 'subcategory', 'country', 'region', 'abv', 'photo', 'nose', 'palate', 'finish', 'producer', 'distillery', 'bottler', 'age', 'vintage', 'cask', 'edition', 'description', 'story', 'storyTitle', 'signature'], array_keys($sheet));
        $this->assertSame(['Le secret du chai', 'Née une nuit de tempête.'], [$sheet['storyTitle'], $sheet['story']]);
        $this->assertHiddenGlass(1, $this->see($me));
        $this->device($me)->get($url)->assertOk();
        $this->device($stranger)->get($url)->assertNotFound();
        $this->device()->get($url)->assertNotFound();

        // Masquée de nouveau, ou accès coupé : la photo se referme aussitôt.
        $this->desk()->putJson(self::DESK."/{$this->id}/bouteilles/{$this->items[0]}/revelation", ['revealed' => false])->assertOk();
        $this->device($me)->get($url)->assertNotFound();
        $this->desk()->putJson(self::DESK."/{$this->id}/bouteilles/{$this->items[0]}/revelation", ['revealed' => true])->assertOk();
        $this->desk()->putJson(self::DESK."/{$this->id}/acces", ['open' => false])->assertOk();
        $this->device($me)->get($url)->assertNotFound();
        $this->assertNotEmpty($token);
    }

    private function startOther(): string
    {
        $id = $this->desk()->postJson(self::DESK, ['title' => 'Ailleurs', 'mode' => 'classique'])->assertCreated()->json('event.id');

        return Str::after($this->desk()->postJson(self::DESK."/{$id}/lien")->assertCreated()->json('url'), '#degustation=');
    }

    private function assertHiddenGlass(int $index, TestResponse $r): void
    {
        $this->assertArrayNotHasKey('sheet', $r->json("event.glasses.{$index}"));
        $this->assertStringNotContainsString('Kumo', json_encode($r->json(), JSON_UNESCAPED_UNICODE));
    }

    public function test_group_results_follow_the_host_and_never_come_before_ones_own_opinion(): void
    {
        $token = $this->start();
        [$a, $b, $c, $late] = [$this->scan($token), $this->scan($token), $this->scan($token), $this->scan($token)];
        $this->rate($a, 1, ['rating' => 5, 'comment' => 'Secret', 'perceptions' => ['fume' => 4]])->assertOk();
        $this->rate($b, 1, ['rating' => 3, 'perceptions' => ['fume' => 1]])->assertOk();
        $this->assertArrayNotHasKey('results', $this->see($a)->json('event.glasses.0'));

        // Montrés pendant la soirée : jamais avant son propre avis, ni une moyenne de moins de trois avis.
        $this->desk()->putJson(self::DESK."/{$this->id}/resultats", ['shown' => true])->assertOk()->assertJsonPath('event.results_shown', true)
            ->assertJsonPath('event.items.0.results.missing', 2)->assertJsonPath('event.items.0.results.aromas', []);
        $this->see($a)->assertJsonPath('event.glasses.0.results.count', 2)->assertJsonPath('event.glasses.0.results.average', null);
        $this->assertArrayNotHasKey('results', $this->see($late)->json('event.glasses.0'));
        $this->rate($c, 1, ['rating' => 4, 'perceptions' => ['fume' => 4]])->assertOk();
        $this->rate($late, 2, ['tasted' => false])->assertOk();
        // « Pas goûté » n'ouvre pas les résultats : l'invité pourrait encore revenir sur son choix en les ayant lus.
        $this->assertArrayNotHasKey('results', $this->rate($late, 1, ['tasted' => false])->assertOk()->json('event.glasses.0'));
        $this->assertArrayNotHasKey('results', $this->see($late)->json('event.glasses.0'));
        $this->assertArrayNotHasKey('results', $this->rate($late, 1, ['tasted' => true])->assertOk()->json('event.glasses.0'));
        $this->rate($late, 1, ['perceptions' => ['fume' => 3]])->assertOk()->assertJsonPath('event.glasses.0.results.unrated', 1);
        $this->rate($late, 1, ['perceptions' => null])->assertOk();
        $live = $this->see($a);
        $live->assertJsonPath('event.glasses.0.results.average', 4)->assertJsonPath('event.glasses.0.results.aromas.fume', 3)->assertJsonPath('event.glasses.0.results.missing', 1);
        $this->assertStringNotContainsString('Secret', $this->see($b)->getContent());

        foreach ([$a, $b, $c] as $who) {
            $this->rate($who, 2, ['perceptions' => ['fume' => 2]])->assertOk();
        }
        // Bilan : pas goûté et sans avis restent distincts ; l'hôte peut encore tout retirer.
        $this->move('terminee');
        $this->see($late)->assertJsonPath('event.glasses.0.results.average', 4)->assertJsonPath('event.glasses.1.results.skipped', 1)
            ->assertJsonPath('event.glasses.1.results.missing', 0)->assertJsonPath('event.glasses.1.results.average', null);
        $this->desk()->putJson(self::DESK."/{$this->id}/resultats", ['shown' => false])->assertOk()->assertJsonPath('event.items.0.results.average', 4);
        $this->assertArrayNotHasKey('results', $this->see($a)->json('event.glasses.0'));
        // Avis aromatiques seuls : arômes du groupe sans aucune note.
        $this->desk()->getJson(self::DESK."/{$this->id}")->assertOk()->assertJsonPath('event.items.1.results.count', 0)->assertJsonPath('event.items.1.results.unrated', 3)->assertJsonPath('event.items.1.results.aromas.fume', 2);
        // Une copie repart du réglage d'origine, sans étape ni résultats.
        $copy = $this->desk()->postJson(self::DESK."/{$this->id}/duplication")->assertCreated()->json('event');
        $this->assertNull($copy['current']);
        $this->assertNull(TastingEvent::query()->where('uuid', $copy['id'])->value('results_shown'));
    }
}
