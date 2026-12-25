<?php

namespace Tests\Feature;

use App\Backup\ExportFormat;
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
}
