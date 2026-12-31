<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
use App\Models\Acquisition;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\OwnerRating;
use App\Models\PurchaseIdea;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 4b (décision 0024) : liste d'envies et analyses conservées, locales et privées. */
class PurchaseIdeaTest extends TestCase
{
    use RefreshDatabase;

    private const BASE = '/gestion/api/conseils/envies';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        Http::preventStrayRequests();
    }

    private function idea(array $extra = []): array
    {
        return $extra + ['name' => 'Bouteille envisagée', 'category' => 'whisky', 'axes' => ['fruite' => 4, 'fume' => 0], 'families' => ['fruite'], 'price_chf' => 89];
    }

    public function test_requires_an_administrator_with_confirmed_two_factor(): void
    {
        $this->getJson(self::BASE)->assertUnauthorized();
        $this->actingAs($this->makeAdmin(twoFactor: false))->postJson(self::BASE, $this->idea())->assertStatus(403);
        $this->assertSame(0, PurchaseIdea::query()->count());
    }

    public function test_a_direct_addition_needs_only_a_name_and_says_duplicates(): void
    {
        $this->actingAs($this->makeAdmin());
        $r = $this->postJson(self::BASE, ['name' => 'Envie Fictive Directe', 'verifier' => true])->assertCreated()->json('idea');
        $this->assertSame([null, null, null], [$r['criteria']['price_chf'], $r['referenceUrl'], $r['bottle']]);
        $this->postJson(self::BASE, ['name' => 'envie  fictive directe', 'verifier' => true])->assertStatus(409)->assertJsonPath('error', 'duplicate');
        $before = Bottle::query()->count();
        $owned = Bottle::query()->where('status', 'available')->firstOrFail();
        $this->postJson(self::BASE, ['name' => $owned->name, 'verifier' => true])->assertStatus(409)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'déjà cette bouteille'));
        // Sur demande explicite, elle s'ajoute quand même ; aucune fiche n'est créée.
        $this->postJson(self::BASE, ['name' => $owned->name])->assertCreated();
        $this->assertSame([2, $before], [PurchaseIdea::query()->count(), Bottle::query()->count()]);
    }

    public function test_saving_keeps_a_dated_server_side_analysis_never_the_clients(): void
    {
        $admin = $this->makeAdmin();
        $r = $this->actingAs($admin)->postJson(self::BASE, $this->idea(['note' => 'Vue chez le caviste', 'analysis' => ['verdict' => 'Achetez !']]))
            ->assertCreated()->json('idea');

        $this->assertSame('Bouteille envisagée', $r['name']);
        $this->assertSame('Vue chez le caviste', $r['note']);
        $this->assertSame('envie', $r['status']);
        $this->assertNotSame('Achetez !', $r['analysis']['verdict']);
        $this->assertSame(['fruite' => 4, 'fume' => 0], $r['criteria']['axes']);
        $this->assertNotNull($r['analysedAt']);

        $this->actingAs($admin)->postJson(self::BASE, $this->idea(['axes' => ['inconnu' => 3]]))->assertUnprocessable();
        $this->actingAs($admin)->postJson(self::BASE, ['name' => ''])->assertUnprocessable();
        $this->assertSame(1, PurchaseIdea::query()->count());
    }

    public function test_status_note_reanalysis_and_deletion(): void
    {
        $admin = $this->makeAdmin();
        $id = $this->actingAs($admin)->postJson(self::BASE, $this->idea())->json('idea.id');
        $before = PurchaseIdea::query()->sole();
        $this->travel(2)->days();

        $this->actingAs($admin)->putJson(self::BASE.'/'.$id, ['status' => 'achetee', 'note' => 'Achetée à Genève'])->assertOk()
            ->assertJsonPath('idea.status', 'achetee')->assertJsonPath('idea.note', 'Achetée à Genève');
        $this->actingAs($admin)->putJson(self::BASE.'/'.$id, ['status' => 'perdue'])->assertUnprocessable();

        // Réanalyse : mêmes critères, profil du moment, nouvelle date.
        OwnerRating::query()->delete();
        $again = $this->actingAs($admin)->postJson(self::BASE.'/'.$id.'/analyse')->assertOk()->json('idea');
        $this->assertSame($before->criteria, $again['criteria']);
        $this->assertTrue(now()->parse($again['analysedAt'])->gt($before->analysed_at));

        $this->actingAs($admin)->deleteJson(self::BASE.'/'.$id)->assertOk();
        $this->assertSame(0, PurchaseIdea::query()->count());
        $this->actingAs($admin)->deleteJson(self::BASE.'/'.Str::uuid())->assertNotFound();
    }

    public function test_ideas_stay_private_and_are_backed_up(): void
    {
        $this->actingAs($this->makeAdmin())->postJson(self::BASE, $this->idea(['name' => 'Envie secrète']))->assertCreated();
        [, $token] = $this->newLink();
        $card = $this->openCardSession($token);
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card);
        $this->assertStringNotContainsString('Envie secrète', $this->getJson('/api/card/bottles')->assertOk()->getContent());
        $this->assertContains('purchase_ideas', ExportFormat::TABLES);
        $this->assertNotContains('purchase_ideas', ExportFormat::REQUIRED_TABLES_V1);
    }

    public function test_a_reference_link_is_kept_as_typed_and_only_http_links_are_accepted(): void
    {
        $admin = $this->makeAdmin();
        foreach (['javascript:alert(1)', 'ftp://exemple.ch/x', 'pas un lien', 'https://'.str_repeat('a', 500).'.ch'] as $bad) {
            $this->actingAs($admin)->postJson(self::BASE, $this->idea(['reference_url' => $bad]))->assertUnprocessable()->assertJsonValidationErrors('reference_url');
        }
        $id = $this->actingAs($admin)->postJson(self::BASE, $this->idea(['reference_url' => 'https://caviste.exemple.ch/bouteille?id=7']))
            ->assertCreated()->assertJsonPath('idea.referenceUrl', 'https://caviste.exemple.ch/bouteille?id=7')->json('idea.id');
        // Jamais consulté par le serveur (Http::preventStrayRequests).
        $this->actingAs($admin)->putJson(self::BASE.'/'.$id, ['reference_url' => 'javascript:x'])->assertUnprocessable();
        $this->actingAs($admin)->putJson(self::BASE.'/'.$id, ['reference_url' => null, 'note' => 'Sans lien'])->assertOk()
            ->assertJsonPath('idea.referenceUrl', null)->assertJsonPath('idea.note', 'Sans lien');
    }

    public function test_an_idea_becomes_one_unpublished_collection_fiche(): void
    {
        $admin = $this->makeAdmin();
        $id = $this->actingAs($admin)->postJson(self::BASE, $this->idea(['name' => 'Envie convertie', 'reference_url' => 'https://exemple.ch/envie']))->json('idea.id');
        $acquisitions = Acquisition::query()->count();
        $onCard = Bottle::query()->onCard()->count();

        $r = $this->actingAs($admin)->postJson(self::BASE.'/'.$id.'/fiche')->assertCreated()->json();
        $bottle = Bottle::query()->where('uuid', $r['bottle']['id'])->sole();
        $this->assertSame('Envie convertie', $bottle->name);
        $this->assertSame('whisky', $bottle->category->slug);
        $this->assertNull($bottle->published_at);
        $this->assertSame(Bottle::STATUS_AVAILABLE, $bottle->status);
        $this->assertSame(['fruite'], $bottle->aromaFamilies()->pluck('key')->all());
        $axes = $bottle->axisValues()->with('axis')->get()->mapWithKeys(fn ($v) => [$v->axis->key => [(int) $v->value, $v->certainty]])->all();
        $this->assertSame(['fruite' => [4, 'estimated'], 'fume' => [0, 'estimated']], $axes);
        // Lien privé par défaut : il reste dans l'envie, jamais en source.
        $this->assertSame(0, $bottle->sources()->count());
        $this->assertSame('https://exemple.ch/envie', $r['idea']['referenceUrl']);
        $this->assertSame($acquisitions, Acquisition::query()->count()); // le prix vu n'est pas un prix d'achat
        $this->assertSame($onCard, Bottle::query()->onCard()->count());
        $this->assertSame('achetee', $r['idea']['status']);
        $this->assertSame(['id' => $bottle->uuid, 'name' => 'Envie convertie', 'thumb' => null], $r['idea']['bottle']);
        $this->assertSame(1, AuditLog::query()->where('action', 'purchase_idea.converted')->count());

        // Une seule fiche par envie.
        $this->actingAs($admin)->postJson(self::BASE.'/'.$id.'/fiche')->assertStatus(409)->assertJsonPath('bottle.id', $bottle->uuid);
        $this->assertSame(1, Bottle::query()->where('name', 'Envie convertie')->count());

        // Fiche supprimée ensuite : l'envie reste, sans lien, et peut être reconvertie.
        $bottle->delete();
        $this->actingAs($admin)->getJson(self::BASE)->assertOk()->assertJsonPath('ideas.0.bottle', null);
        $this->actingAs($admin)->postJson(self::BASE.'/'.$id.'/fiche')->assertCreated();
    }

    public function test_an_idea_without_category_asks_for_one(): void
    {
        $admin = $this->makeAdmin();
        $id = $this->actingAs($admin)->postJson(self::BASE, $this->idea(['category' => null]))->json('idea.id');
        $this->actingAs($admin)->postJson(self::BASE.'/'.$id.'/fiche')->assertUnprocessable()->assertJsonValidationErrors('category');
        $this->actingAs($admin)->postJson(self::BASE.'/'.$id.'/fiche', ['category' => 'inexistante'])->assertUnprocessable();
        $slug = $this->actingAs($admin)->postJson(self::BASE.'/'.$id.'/fiche', ['category' => 'rhum'])->assertCreated()->json('bottle.id');
        $this->assertSame('rhum', Bottle::query()->where('uuid', $slug)->sole()->category->slug);
    }

    public function test_the_reference_link_reaches_the_card_only_when_explicitly_added_and_published(): void
    {
        $admin = $this->makeAdmin();
        $private = $this->actingAs($admin)->postJson(self::BASE, $this->idea(['name' => 'Envie lien privé', 'reference_url' => 'https://exemple.ch/prive?client=42']))->json('idea.id');
        $shared = $this->actingAs($admin)->postJson(self::BASE, $this->idea(['name' => 'Envie lien partagé', 'reference_url' => 'https://exemple.ch/fiche-producteur']))->json('idea.id');
        $a = Bottle::query()->where('uuid', $this->actingAs($admin)->postJson(self::BASE.'/'.$private.'/fiche')->json('bottle.id'))->sole();
        $b = Bottle::query()->where('uuid', $this->actingAs($admin)->postJson(self::BASE.'/'.$shared.'/fiche', ['publish_link' => true])->json('bottle.id'))->sole();
        $this->assertSame(['Référence'], $b->sources()->pluck('title')->all());

        // Les deux fiches publiées ensuite : seul le lien explicitement ajouté apparaît sur la carte.
        foreach ([$a, $b] as $bottle) {
            $bottle->forceFill(['published_at' => now()])->save();
        }
        [, $token] = $this->newLink();
        $card = $this->openCardSession($token);
        $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $card);
        $response = $this->getJson('/api/card/bottles')->assertOk();
        $body = json_encode($response->json(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $this->assertContains('Envie lien privé', array_column($response->json('bottles'), 'name'));
        $this->assertStringNotContainsString('client=42', $body);
        $this->assertStringContainsString('https://exemple.ch/fiche-producteur', $body);
        $this->assertStringNotContainsString('liste d’envies', $body);
    }
}
