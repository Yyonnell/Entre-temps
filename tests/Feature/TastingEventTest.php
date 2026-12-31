<?php

namespace Tests\Feature;

use App\Models\Bottle;
use App\Models\TastingEvent;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 6e-1 (CDC v0.17 §6) : dégustations organisées, côté gestion. */
class TastingEventTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private string $base = '/gestion/api/degustations';

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
    }

    private function uuid(string $name): string
    {
        return Bottle::query()->where('name', $name)->value('uuid');
    }

    /** @return array<string, mixed> */
    private function create(string $mode = 'aveugle'): array
    {
        return $this->actingAs($this->admin)->postJson($this->base, ['title' => ' Soirée tourbe ', 'held_on' => '2027-01-15', 'level' => 'amateur', 'mode' => $mode])
            ->assertCreated()->json('event');
    }

    private function add(string $event, string $name): array
    {
        return $this->actingAs($this->admin)->postJson("{$this->base}/{$event}/bouteilles", ['bottle' => $this->uuid($name)])->assertCreated()->json('event');
    }

    public function test_admin_only_and_a_uuid_is_never_an_authorization(): void
    {
        $event = TastingEvent::query()->create(['uuid' => (string) Str::uuid(), 'title' => 'Privée', 'mode' => 'classique']);
        $this->getJson($this->base)->assertUnauthorized();
        $this->getJson("{$this->base}/{$event->uuid}")->assertUnauthorized();
        $this->postJson("{$this->base}/{$event->uuid}/revelation-suivante")->assertUnauthorized();
        $this->get('/carte/api/degustations')->assertNotFound();
    }

    public function test_create_select_order_and_keep_names_for_history(): void
    {
        $e = $this->create('classique');
        $this->assertSame('Soirée tourbe', $e['title']);
        $this->assertSame('brouillon', $e['status']);
        $this->assertNotNull($e['created_at']);
        $this->add($e['id'], 'Glen d’Or 18 ans');
        $this->add($e['id'], 'Kumo Harmony');
        $e = $this->add($e['id'], 'Port Royal Réserve');
        $this->assertSame(['Glen d’Or 18 ans', 'Kumo Harmony', 'Port Royal Réserve'], array_column($e['items'], 'name'));
        $this->assertSame([1, 2, 3], array_column($e['items'], 'position'));
        // Classique : tout est visible, la révélation est refusée.
        $this->assertSame([true, true, true], array_column($e['items'], 'revealed'));
        $this->actingAs($this->admin)->postJson("{$this->base}/{$e['id']}/revelation-suivante")->assertUnprocessable();

        // Doublon et référence terminée refusés.
        $this->actingAs($this->admin)->postJson("{$this->base}/{$e['id']}/bouteilles", ['bottle' => $this->uuid('Kumo Harmony')])->assertUnprocessable();
        Bottle::query()->where('name', 'Sylve Botanique')->update(['status' => Bottle::STATUS_FINISHED]);
        $this->actingAs($this->admin)->postJson("{$this->base}/{$e['id']}/bouteilles", ['bottle' => $this->uuid('Sylve Botanique')])->assertUnprocessable();

        // Nouvel ordre : permutation exacte seulement.
        [$a, $b, $c] = array_column($e['items'], 'item');
        $e = $this->actingAs($this->admin)->putJson("{$this->base}/{$e['id']}/ordre", ['order' => [$c, $a, $b]])->assertOk()->json('event');
        $this->assertSame(['Port Royal Réserve', 'Glen d’Or 18 ans', 'Kumo Harmony'], array_column($e['items'], 'name'));
        $this->actingAs($this->admin)->putJson("{$this->base}/{$e['id']}/ordre", ['order' => [$c, $a]])->assertUnprocessable();
        $this->actingAs($this->admin)->putJson("{$this->base}/{$e['id']}/ordre", ['order' => [$c, $a, $a]])->assertUnprocessable();

        // Retrait : les positions restent continues.
        $e = $this->actingAs($this->admin)->deleteJson("{$this->base}/{$e['id']}/bouteilles/{$a}")->assertOk()->json('event');
        $this->assertSame([1, 2], array_column($e['items'], 'position'));

        // Une référence terminée ou supprimée plus tard ne casse pas l'historique.
        Bottle::query()->where('name', 'Kumo Harmony')->update(['status' => Bottle::STATUS_FINISHED]);
        $item = collect($this->actingAs($this->admin)->getJson("{$this->base}/{$e['id']}")->json('event.items'))->firstWhere('name', 'Kumo Harmony');
        $this->assertTrue($item['finished']);
        Bottle::query()->where('name', 'Kumo Harmony')->first()->delete();
        $item = collect($this->actingAs($this->admin)->getJson("{$this->base}/{$e['id']}")->json('event.items'))->firstWhere('name', 'Kumo Harmony');
        $this->assertNull($item['bottle']);
    }

    public function test_blind_and_progressive_reveal_one_by_one_and_end_reveals_all(): void
    {
        $e = $this->create('progressive');
        $this->add($e['id'], 'Glen d’Or 18 ans');
        $e = $this->add($e['id'], 'Kumo Harmony');
        $this->assertSame([false, false], array_column($e['items'], 'revealed'));

        $e = $this->actingAs($this->admin)->postJson("{$this->base}/{$e['id']}/revelation-suivante")->assertOk()->json('event');
        $this->assertSame([true, false], array_column($e['items'], 'revealed'));
        // Masquer à nouveau, puis dévoiler la seconde directement.
        $e = $this->actingAs($this->admin)->putJson("{$this->base}/{$e['id']}/bouteilles/{$e['items'][0]['item']}/revelation", ['revealed' => false])->assertOk()->json('event');
        $e = $this->actingAs($this->admin)->putJson("{$this->base}/{$e['id']}/bouteilles/{$e['items'][1]['item']}/revelation", ['revealed' => true])->assertOk()->json('event');
        $this->assertSame([false, true], array_column($e['items'], 'revealed'));

        // Un élément d'un autre événement n'est jamais accessible par son numéro.
        $other = $this->create();
        $this->actingAs($this->admin)->putJson("{$this->base}/{$other['id']}/bouteilles/{$e['items'][0]['item']}/revelation", ['revealed' => true])->assertNotFound();

        // Fin de la dégustation : tout est dévoilé et la sélection est figée.
        $e = $this->actingAs($this->admin)->putJson("{$this->base}/{$e['id']}", ['title' => 'Soirée tourbe', 'mode' => 'progressive', 'status' => 'terminee'])->assertOk()->json('event');
        $this->assertSame([true, true], array_column($e['items'], 'revealed'));
        $this->actingAs($this->admin)->postJson("{$this->base}/{$e['id']}/bouteilles", ['bottle' => $this->uuid('Port Royal Réserve')])->assertUnprocessable();
    }

    public function test_validation_limits_and_history_listing(): void
    {
        $this->actingAs($this->admin)->postJson($this->base, ['title' => 'X', 'mode' => 'autre'])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($this->base, ['title' => 'X', 'mode' => 'classique', 'status' => 'terminee'])->assertUnprocessable();
        $this->actingAs($this->admin)->postJson($this->base, ['title' => 'X', 'mode' => 'classique', 'level' => 'débutant'])->assertUnprocessable();

        $e = $this->create('classique');
        $ids = Bottle::query()->where('status', Bottle::STATUS_AVAILABLE)->whereNull('draft_source')->pluck('uuid');
        $this->assertLessThan(TastingEvent::MAX_BOTTLES, $ids->count());
        foreach ($ids as $id) {
            $this->actingAs($this->admin)->postJson("{$this->base}/{$e['id']}/bouteilles", ['bottle' => $id])->assertCreated();
        }
        $list = $this->actingAs($this->admin)->getJson($this->base)->assertOk();
        $this->assertSame($ids->count(), $list->json('events.0.bottles'));
        $this->assertSame(0, $list->json('events.0.participants'));
        $this->assertSame(TastingEvent::MAX_BOTTLES, $list->json('max_bottles'));
        $this->assertSame(['classique', 'aveugle', 'progressive'], $list->json('modes'));
        $this->assertNotContains('Sylve Botanique (terminée)', array_column($list->json('available'), 'name'));

        $this->actingAs($this->admin)->deleteJson("{$this->base}/{$e['id']}")->assertOk();
        $this->assertDatabaseCount('tasting_event_bottles', 0);
    }

    /** Décision 0068 : seule la configuration est reprise. */
    public function test_duplicate_copies_the_setup_only(): void
    {
        $e = $this->create();
        foreach (['Glen d’Or 18 ans', 'Sylve Botanique', 'Kumo Harmony'] as $name) {
            $e = $this->add($e['id'], $name);
        }
        $event = TastingEvent::query()->where('uuid', $e['id'])->firstOrFail();
        $event->update(['status' => 'terminee', 'theme' => 'Tourbe', 'access_closed_at' => now()]);
        $event->items()->update(['revealed_at' => now()]);
        $event->links()->create(['token_hash' => str_repeat('a', 64)]);
        $device = $event->devices()->create(['token_hash' => str_repeat('b', 64)]);
        $event->items()->first()->deviceRatings()->create(['device_id' => $device->id, 'rating' => 5, 'comment' => 'Miel']);
        $this->assertSame([1, 0, 0], array_column($this->actingAs($this->admin)->getJson("{$this->base}/{$e['id']}")->json('event.items'), 'answered'));
        Bottle::query()->where('name', 'Sylve Botanique')->update(['status' => Bottle::STATUS_FINISHED]);

        $r = $this->actingAs($this->admin)->postJson("{$this->base}/{$e['id']}/duplication")->assertCreated()->assertJsonPath('left_out', 1);
        $copy = $r->json('event');
        $this->assertNotSame($e['id'], $copy['id']);
        $this->assertSame(['Soirée tourbe (copie)', 'brouillon', 'Tourbe', 'amateur', 'aveugle', null], [$copy['title'], $copy['status'], $copy['theme'], $copy['level'], $copy['mode'], $copy['held_on']]);
        $this->assertSame(['Glen d’Or 18 ans', 'Kumo Harmony'], array_column($copy['items'], 'name'));
        $this->assertSame([1, 2], array_column($copy['items'], 'position'));
        $this->assertSame([false, false], array_column($copy['items'], 'revealed'));
        $this->assertSame([0, [], false, true], [$copy['participants'], $copy['people'], $copy['link_active'], $copy['access_open']]);
        $this->assertSame([0, 0], array_column(array_column($copy['items'], 'results'), 'count'));
        $this->assertSame([], $copy['items'][0]['results']['comments']);
    }

    public function test_duplicate_and_event_pages_need_the_administrator(): void
    {
        $event = TastingEvent::query()->create(['uuid' => (string) Str::uuid(), 'title' => 'Privée', 'mode' => 'classique']);
        $this->postJson("{$this->base}/{$event->uuid}/duplication")->assertUnauthorized();
        $this->get("/gestion/degustations/{$event->uuid}")->assertRedirect();
        $this->actingAs($this->admin)->get("/gestion/degustations/{$event->uuid}")->assertOk();
        $this->actingAs($this->admin)->get('/gestion/degustations/nouvelle')->assertOk();
    }
}
