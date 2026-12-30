<?php

namespace Tests\Feature;

use App\Advice\GuestTasteProfile;
use App\Http\Resources\PublicBottleResource;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\BottleAxisValue;
use App\Models\Guest;
use App\Models\GuestSession;
use App\Models\GuestTasting;
use App\Models\TastingEvent;
use App\Models\TastingEventParticipant;
use App\Models\User;
use App\Services\CardAccess;
use App\Services\GuestIdentity;
use App\Support\RecentAuth;
use App\Tasting\Participation;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Décision 0067 : verres d'une dégustation organisée dans Mon carnet, « À évaluer », et intensités perçues. */
class TastingHistoryTest extends TestCase
{
    use RefreshDatabase;

    private const DESK = '/gestion/api/degustations';

    private const EVENTS = '/api/card/moi/degustations-organisees';

    private const NOTEBOOK = '/api/card/moi/carnet';

    private string $card;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        config(['entretemps.guest.notebook' => true]);
        $this->seed(DemoSeeder::class);
        $this->admin = $this->makeAdmin();
        $this->card = $this->openCardSession($this->newLink()[1]);
    }

    private function identify(string $email): string
    {
        $guest = Guest::query()->firstOrCreate(['email' => $email], ['uuid' => (string) Str::uuid7()]);

        return app(GuestIdentity::class)->openSession($guest)[0];
    }

    private function as(string $guestCookie): static
    {
        $this->app['auth']->forgetGuards();
        $this->flushSession();
        $this->unencryptedCookies = [];
        $guest = GuestSession::query()->where('session_hash', CardAccess::hash($guestCookie))->firstOrFail()->guest;

        return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->card)
            ->withUnencryptedCookie(config('entretemps.guest.cookie'), $guestCookie)->withHeader('X-Carnet-Ref', $guest->interfaceRef());
    }

    private function desk(): static
    {
        $this->unencryptedCookies = [];

        return $this->actingAs($this->admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()]);
    }

    /** @return array{0: string, 1: string} identifiant et jeton d'une dégustation de deux verres, en cours */
    private function event(string $title = 'Soirée', string $mode = 'aveugle', ?string $on = null): array
    {
        $id = $this->desk()->postJson(self::DESK, ['title' => $title, 'mode' => $mode, 'held_on' => $on])->assertCreated()->json('event.id');
        foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $name) {
            $this->desk()->postJson(self::DESK."/{$id}/bouteilles", ['bottle' => $this->bottle($name)->uuid])->assertCreated();
        }
        $this->move($id, 'en_cours', $title, $mode, $on);

        return [$id, Str::after($this->desk()->postJson(self::DESK."/{$id}/lien")->assertCreated()->json('url'), '#degustation=')];
    }

    private function move(string $id, string $status, string $title = 'Soirée', string $mode = 'aveugle', ?string $on = null): void
    {
        $this->desk()->putJson(self::DESK."/{$id}", ['title' => $title, 'mode' => $mode, 'status' => $status, 'held_on' => $on])->assertOk();
    }

    private function bottle(string $name = 'Glen d’Or 18 ans'): Bottle
    {
        return Bottle::query()->where('name', $name)->firstOrFail();
    }

    private function today(int $days = 0): string
    {
        return Carbon::now('Europe/Zurich')->addDays($days)->format('Y-m-d');
    }

    private function join(string $cookie, string $token): void
    {
        $this->as($cookie)->postJson(self::EVENTS.'/rejoindre', ['token' => $token])->assertCreated();
    }

    /** @return list<array<string, mixed>> */
    private function notebook(string $cookie): array
    {
        return collect($this->as($cookie)->getJson(self::NOTEBOOK)->assertOk()->json('tastings'))->sortBy('bottle.name')->values()->all();
    }

    private function taste(string $cookie, array $data = [])
    {
        return $this->as($cookie)->postJson(self::NOTEBOOK.'/degustations', $data + ['bottle' => $this->bottle()->uuid, 'tasted_on' => $this->today(), 'client_key' => (string) Str::uuid()]);
    }

    public function test_the_end_of_an_event_notes_each_glass_once_even_without_an_opinion(): void
    {
        $day = $this->today(-1);
        [$id, $token] = $this->event('Soirée tourbe', 'aveugle', $day);
        [$ana, $ben, $zoe] = [$this->identify('ana@exemple.ch'), $this->identify('ben@exemple.ch'), $this->identify('zoe@exemple.ch')];
        $this->join($ana, $token);
        $this->join($ben, $token);
        // Invitée jamais venue, et participant coupé avant la fin : rien.
        $this->desk()->postJson(self::DESK."/{$id}/participants", ['guests' => [Guest::query()->where('email', 'zoe@exemple.ch')->value('uuid')]])->assertCreated();
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/1", ['rating' => 4, 'comment' => 'Fumé', 'perceptions' => ['fume' => 5, 'boise' => 0, 'fruite' => null]])->assertOk()
            ->assertJsonPath('event.glasses.0.perceptions', ['boise' => 0, 'fume' => 5]);
        $cut = TastingEventParticipant::query()->whereRelation('guest', 'email', 'ben@exemple.ch')->value('id');
        $this->desk()->putJson(self::DESK."/{$id}/participants/{$cut}", ['open' => false])->assertOk();
        $this->assertSame([], $this->notebook($ana));

        $this->move($id, 'terminee', 'Soirée tourbe', 'aveugle', $day);
        $list = $this->notebook($ana);
        $this->assertSame([['Glen d’Or 18 ans', 4], ['Kumo Harmony', null]], array_map(fn ($t) => [$t['bottle']['name'], $t['rating']], $list));
        $this->assertSame(['boise' => 0, 'fume' => 5], $list[0]['perceptions']);
        foreach ($list as $t) {
            $this->assertSame([$day, 'Soirée tourbe', true], [$t['tastedOn'], $t['event'], $t['isPrivate']]);
        }
        $this->assertSame([$this->today(), null], array_column($list, 'reviewedOn'));
        $this->assertSame([], $this->notebook($zoe));
        $this->assertSame([], $this->notebook($ben));
        // Rien n'est montré aux hôtes avec le nom de l'invité.
        $this->desk()->getJson('/gestion/api/avis')->assertOk()->assertJsonCount(0, 'tastings');

        // Compléter l'entrée d'origine plus tard : ni doublon, ni changement de date ; la montrer est un choix.
        $this->travel(3)->days();
        $kumo = $list[1]['id'];
        $this->as($ana)->putJson(self::NOTEBOOK."/degustations/{$kumo}", ['tasted_on' => $day, 'rating' => 3, 'private' => false])->assertOk()
            ->assertJsonPath('tasting.tastedOn', $day)->assertJsonPath('tasting.reviewedOn', $this->today())->assertJsonPath('tasting.isPrivate', false);
        $this->desk()->getJson('/gestion/api/avis')->assertJsonCount(1, 'tastings')->assertJsonPath('tastings.0.rating', 3)->assertDontSee('Soirée tourbe');
        // Enregistrer de nouveau la soirée, la modifier, supprimer un souvenir : aucune entrée ne revient.
        $this->as($ana)->postJson(self::EVENTS."/{$id}/carnet")->assertOk();
        $this->assertCount(2, $this->notebook($ana));
        $this->as($ana)->deleteJson(self::NOTEBOOK."/degustations/{$kumo}")->assertOk();
        $this->move($id, 'terminee', 'Soirée tourbe', 'aveugle', $day);
        $this->as($ana)->postJson(self::EVENTS."/{$id}/carnet")->assertOk();
        $this->assertCount(1, $this->notebook($ana));

        // Accès rétabli après la fin : ses verres, sans avis, une seule fois.
        $this->desk()->putJson(self::DESK."/{$id}/participants/{$cut}", ['open' => true])->assertOk();
        $this->desk()->putJson(self::DESK."/{$id}/participants/{$cut}", ['open' => true])->assertOk();
        $this->assertSame([null, null], array_column($this->notebook($ben), 'rating'));
        $this->assertCount(1, $this->notebook($ana));
    }

    public function test_a_glass_not_tasted_or_removed_during_the_evening_stays_out(): void
    {
        [$id, $token] = $this->event('Soirée', 'classique');
        $ana = $this->identify('ana@exemple.ch');
        $this->join($ana, $token);
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/1", ['rating' => 2, 'tasted' => false])->assertOk()
            ->assertJsonPath('event.glasses.0.skipped', true)->assertJsonPath('event.glasses.0.rating', null);
        $this->as($ana)->postJson(self::EVENTS."/{$id}/verres/2/carnet")->assertOk();
        $this->as($ana)->deleteJson(self::NOTEBOOK.'/degustations/'.$this->notebook($ana)[0]['id'])->assertOk();
        $this->move($id, 'terminee', 'Soirée', 'classique');
        $this->assertSame([], $this->notebook($ana));
        $this->desk()->getJson(self::DESK."/{$id}")->assertJsonPath('event.items.0.results.count', 0);
    }

    public function test_the_same_evening_updates_one_entry_and_keeps_what_the_guest_wrote(): void
    {
        [$id, $token] = $this->event('Soirée', 'classique');
        $ana = $this->identify('ana@exemple.ch');
        $this->join($ana, $token);
        // « J'ai dégusté » sur la fiche pendant la soirée : l'entrée prévue devient dégustée, sans doublon ni partage.
        $this->taste($ana)->assertOk()->assertJsonPath('tasting.planned', false)->assertJsonPath('tasting.isPrivate', true);
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/1", ['rating' => 5, 'comment' => 'Pour la soirée'])->assertOk();
        $this->as($ana)->postJson(self::EVENTS."/{$id}/verres/2/carnet")->assertOk();
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/2", ['rating' => 3, 'comment' => 'Premier jet'])->assertOk();
        $kumo = $this->notebook($ana)[1];
        $this->assertSame([3, 'Premier jet'], [$kumo['rating'], $kumo['comment']]);
        $this->as($ana)->putJson(self::NOTEBOOK."/degustations/{$kumo['id']}", ['tasted_on' => $this->today(), 'rating' => 3, 'comment' => 'Relu chez moi'])->assertOk();
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/2", ['rating' => 4, 'comment' => 'Second jet'])->assertOk();
        $this->move($id, 'terminee', 'Soirée', 'classique');

        $list = $this->notebook($ana);
        $this->assertSame([[5, 'Pour la soirée', true], [4, 'Relu chez moi', true]], array_map(fn ($t) => [$t['rating'], $t['comment'], $t['isPrivate']], $list));
        $this->assertSame(['Soirée', 'Soirée'], array_column($list, 'event'));
    }

    /** @return list<array{0: string, 1: bool, 2: ?int}> */
    private function lines(string $cookie): array
    {
        return array_map(fn ($t) => [$t['bottle']['name'], $t['planned'], $t['rating']], $this->notebook($cookie));
    }

    /** Décision 0076 : le carnet se remplit au début, pas à la fin, et « prévu » n'est jamais « dégusté ». */
    public function test_the_start_and_a_late_arrival_plan_each_glass_once(): void
    {
        $day = $this->today();
        $id = $this->desk()->postJson(self::DESK, ['title' => 'Soirée', 'mode' => 'classique', 'held_on' => $day])->json('event.id');
        foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $name) {
            $this->desk()->postJson(self::DESK."/{$id}/bouteilles", ['bottle' => $this->bottle($name)->uuid])->assertCreated();
        }
        $token = Str::after($this->desk()->postJson(self::DESK."/{$id}/lien")->json('url'), '#degustation=');
        [$ana, $ben, $zoe] = array_map(fn ($n) => $this->identify($n.'@exemple.ch'), ['ana', 'ben', 'zoe']);
        $this->join($ana, $token);
        $this->desk()->postJson(self::DESK."/{$id}/participants", ['guests' => [Guest::query()->where('email', 'zoe@exemple.ch')->value('uuid')]])->assertCreated();
        $this->assertSame([], $this->notebook($ana), 'rien avant le début');
        // « Ajouter à mon carnet » (décision 0082) : retiré seulement à qui profite vraiment de l'ajout d'office.
        $auto = fn (string $who, bool $on) => $this->as($who)->getJson(self::EVENTS."/{$id}")->assertOk()->assertJsonPath('event.auto_notebook', $on);
        $auto($ana, false);

        $this->move($id, 'en_cours', 'Soirée', 'classique', $day);
        $planned = [['Glen d’Or 18 ans', true, null], ['Kumo Harmony', true, null]];
        $this->assertSame($planned, $this->lines($ana));
        $this->assertSame([], $this->notebook($zoe), 'invitation jamais ouverte');
        // Arrivée tardive par le QR, puis invitation ouverte : aussitôt, une seule fois.
        $this->join($ben, $token);
        $this->as($zoe)->getJson(self::EVENTS."/{$id}")->assertOk();
        $this->as($zoe)->getJson(self::EVENTS."/{$id}")->assertOk();
        $this->move($id, 'en_cours', 'Soirée', 'classique', $day);
        $this->assertSame([$planned, $planned], [$this->lines($ben), $this->lines($zoe)]);
        array_map(fn ($who) => $auto($who, true), [$ana, $ben, $zoe]);
        $this->desk()->getJson('/gestion/api/avis')->assertJsonCount(0, 'tastings');

        // Avis : même entrée, désormais dégustée. Pas goûté ou supprimé : le verre sort et ne revient pas.
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/1", ['rating' => 4])->assertOk();
        $this->as($ben)->putJson(self::EVENTS."/{$id}/verres/2", ['tasted' => false])->assertOk();
        $this->as($zoe)->deleteJson(self::NOTEBOOK.'/degustations/'.$this->notebook($zoe)[0]['id'])->assertOk();
        $this->move($id, 'en_cours', 'Soirée', 'classique', $day);
        $this->assertSame([['Glen d’Or 18 ans', false, 4], $planned[1]], $this->lines($ana));
        $this->assertSame([$planned[0]], $this->lines($ben));
        $this->assertSame([$planned[1]], $this->lines($zoe));

        // Bouteille ajoutée en cours, puis retirée : elle suit, sans toucher aux avis.
        $third = $this->desk()->postJson(self::DESK."/{$id}/bouteilles", ['bottle' => $this->bottle('Port Royal Réserve')->uuid])->assertCreated()->json('event.items.2.item');
        $this->assertCount(3, $this->notebook($ana));
        $this->desk()->deleteJson(self::DESK."/{$id}/bouteilles/{$third}")->assertOk();
        $this->assertCount(2, $this->notebook($ana));
        // Accès coupé : plus rien n'entre.
        $cut = collect($this->desk()->getJson(self::DESK."/{$id}")->json('event.people'))->firstWhere('guest', Guest::query()->where('email', 'ben@exemple.ch')->value('uuid'))['id'];
        $this->desk()->putJson(self::DESK."/{$id}/participants/{$cut}", ['open' => false])->assertOk();
        $this->desk()->postJson(self::DESK."/{$id}/bouteilles", ['bottle' => $this->bottle('Port Royal Réserve')->uuid])->assertCreated();
        $this->assertCount(1, $this->notebook($ben));
        // Fin : venu, il garde l'ajout d'office ; invité qui n'ouvre qu'après la fin, il garde l'ajout à la main.
        $this->identify('max@exemple.ch');
        $this->desk()->postJson(self::DESK."/{$id}/participants", ['guests' => [Guest::query()->where('email', 'max@exemple.ch')->value('uuid')]])->assertCreated();
        $this->move($id, 'terminee', 'Soirée', 'classique', $day);
        $auto($ana, true);
        $max = $this->identify('max@exemple.ch');
        $auto($max, false);
        $this->assertSame([], $this->notebook($max));
        $this->as($max)->postJson(self::EVENTS."/{$id}/verres/1/carnet")->assertOk()->assertJsonPath('event.glasses.0.in_notebook', true);
        $this->assertCount(1, $this->notebook($max));
    }

    public function test_an_interrupted_event_never_counts_a_glass_nobody_reached(): void
    {
        [$id, $token] = $this->event('Soirée', 'classique');
        $this->desk()->postJson(self::DESK."/{$id}/bouteilles", ['bottle' => $this->bottle('Port Royal Réserve')->uuid])->assertCreated();
        $ana = $this->identify('ana@exemple.ch');
        $this->join($ana, $token);
        $items = array_column($this->desk()->getJson(self::DESK."/{$id}")->json('event.items'), 'item');
        $this->desk()->putJson(self::DESK."/{$id}/etape", ['item' => $items[1]])->assertOk();
        $this->move($id, 'terminee', 'Soirée', 'classique');
        $this->assertSame([['Glen d’Or 18 ans', false, null], ['Kumo Harmony', false, null], ['Port Royal Réserve', true, null]], $this->lines($ana));
        // Goûté malgré tout : l'invité le dit lui-même.
        $this->as($ana)->putJson(self::NOTEBOOK.'/degustations/'.$this->notebook($ana)[2]['id'], ['tasted_on' => $this->today(), 'rating' => null])->assertOk()->assertJsonPath('tasting.planned', false);
    }

    /** Revue 1/2 de la PR 95 : le service est noté verre par verre, jamais déduit de l'ordre. */
    public function test_a_jump_a_return_and_a_new_order_keep_the_glasses_really_served(): void
    {
        [$id, $token] = $this->event('Soirée', 'classique');
        foreach (['Port Royal Réserve', 'Canne des Îles'] as $name) {
            $this->desk()->postJson(self::DESK."/{$id}/bouteilles", ['bottle' => $this->bottle($name)->uuid])->assertCreated();
        }
        $ana = $this->identify('ana@exemple.ch');
        $this->join($ana, $token);
        $phone = TastingEvent::query()->where('uuid', $id)->sole()->devices()->create();
        $items = array_column($this->desk()->getJson(self::DESK."/{$id}")->json('event.items'), 'item');
        $step = fn (int $i) => $this->desk()->putJson(self::DESK."/{$id}/etape", ['item' => $items[$i]])->assertOk();
        // Saut du premier au troisième, puis retour au premier : le deuxième et le quatrième n'ont pas été servis.
        $step(2);
        $step(0);
        // Le quatrième passe en tête : sa nouvelle place ne prouve rien.
        $this->desk()->putJson(self::DESK."/{$id}/ordre", ['order' => [$items[3], $items[1], $items[2], $items[0]]])->assertOk();
        $this->move($id, 'terminee', 'Soirée', 'classique');
        $lines = collect($this->lines($ana))->mapWithKeys(fn ($l) => [$l[0] => $l[1]])->sortKeys()->all();
        $this->assertSame(['Canne des Îles' => true, 'Glen d’Or 18 ans' => false, 'Kumo Harmony' => true, 'Port Royal Réserve' => false], $lines);
        // Sans compte : « Enregistrer dans Mon carnet » ne copie que les verres servis.
        $zoe = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => 'zoe@exemple.ch']);
        app(Participation::class)->deviceToNotebook($phone->refresh(), $zoe);
        $this->assertSame(['Glen d’Or 18 ans', 'Port Royal Réserve'], $zoe->tastings()->orderBy('bottle_name')->pluck('bottle_name')->all());
    }

    public function test_an_event_closed_without_any_served_glass_counts_none_but_an_old_one_keeps_them_all(): void
    {
        [$id, $token] = $this->event('Soirée', 'classique');
        $ana = $this->identify('ana@exemple.ch');
        $this->join($ana, $token);
        $this->move($id, 'terminee', 'Soirée', 'classique');
        $this->assertSame([true, true], array_column($this->lines($ana), 1));

        // Terminée avant que le service soit suivi, accès rétabli ensuite : tous les verres comptent, comme avant.
        [$old, $oldToken] = $this->event('Ancienne', 'classique', $this->today(-3));
        $ben = $this->identify('ben@exemple.ch');
        $this->join($ben, $oldToken);
        TastingEvent::query()->where('uuid', $old)->update(['status' => 'terminee', 'service_tracked' => false]);
        $person = $this->desk()->getJson(self::DESK."/{$old}")->json('event.people.0.id');
        foreach ([false, true] as $open) {
            $this->desk()->putJson(self::DESK."/{$old}/participants/{$person}", ['open' => $open])->assertOk();
        }
        $this->assertSame([false, false], array_column($this->lines($ben), 1));
    }

    public function test_a_blind_glass_enters_the_notebook_only_once_revealed(): void
    {
        [$id, $token] = $this->event();
        $ana = $this->identify('ana@exemple.ch');
        $this->join($ana, $token);
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/1", ['rating' => 5])->assertOk();
        $this->assertSame([], $this->notebook($ana));
        $this->as($ana)->getJson(self::NOTEBOOK)->assertDontSee('Kumo')->assertDontSee('Soirée');
        $items = array_column($this->desk()->getJson(self::DESK."/{$id}")->json('event.items'), 'item');
        $reveal = fn (int $i, bool $on) => $this->desk()->putJson(self::DESK."/{$id}/bouteilles/{$items[$i]}/revelation", ['revealed' => $on])->assertOk();
        $reveal(0, true);
        $this->assertSame([['Glen d’Or 18 ans', false, 5]], $this->lines($ana), 'l’avis donné à l’aveugle suit');
        // Révélation par erreur, masquée de nouveau : le verre encore prévu quitte le carnet, l'avis reste.
        $reveal(1, true);
        $this->assertCount(2, $this->notebook($ana));
        $reveal(1, false);
        $this->assertCount(1, $this->notebook($ana));
        $reveal(1, true);
        $this->assertCount(2, $this->notebook($ana));
    }

    /** Revue 1/2 de la PR 87 : rattacher un verre au carnet ne montre jamais la soirée, ni un avis, avec un nom. */
    public function test_linking_an_event_never_shows_it_to_the_hosts(): void
    {
        [$id, $token] = $this->event('Soirée secrète', 'classique');
        $ana = $this->identify('ana@exemple.ch');
        // Entrée déjà montrée aux hôtes, avec son avis.
        $this->taste($ana, ['rating' => 4, 'comment' => 'Déjà montré'])->assertCreated();
        $this->join($ana, $token);
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/1", ['rating' => 1, 'perceptions' => ['fume' => 5]])->assertOk();
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/2", ['rating' => 2, 'comment' => 'Entre nous'])->assertOk();

        $seen = function (): array {
            $r = $this->desk()->getJson('/gestion/api/avis')->assertOk()->assertDontSee('Soirée secrète');

            return array_map(fn ($t) => [$t['bottle']['name'], $t['rating'], $t['comment'], $t['perceptions']], $r->json('tastings'));
        };
        $shared = [['Glen d’Or 18 ans', 4, 'Déjà montré', []]];
        // Rattachement explicite de chaque verre, nouvel avis pendant la soirée, puis fin : rien de plus chez les hôtes.
        foreach ([1, 2] as $glass) {
            $this->as($ana)->postJson(self::EVENTS."/{$id}/verres/{$glass}/carnet")->assertOk();
        }
        $this->assertSame($shared, $seen());
        $this->as($ana)->putJson(self::EVENTS."/{$id}/verres/1", ['rating' => 1, 'perceptions' => ['fume' => 4]])->assertOk();
        $this->move($id, 'terminee', 'Soirée secrète', 'classique');
        $this->assertSame($shared, $seen());
        $this->assertSame(['Soirée secrète', 'Soirée secrète'], array_column($this->notebook($ana), 'event'));

        // Le geste dédié du carnet montre l'avis, pas la soirée.
        $kumo = $this->notebook($ana)[1]['id'];
        $this->as($ana)->putJson(self::NOTEBOOK."/degustations/{$kumo}", ['tasted_on' => $this->today(), 'rating' => 2, 'comment' => 'Entre nous', 'private' => false])->assertOk();
        $this->assertCount(2, $seen());
    }

    public function test_a_separate_tasting_of_the_day_is_never_taken_over_by_an_event(): void
    {
        [$id, $token] = $this->event('Soirée', 'classique');
        $ana = $this->identify('ana@exemple.ch');
        $this->join($ana, $token);
        $own = $this->taste($ana, ['separate' => true])->assertCreated()->json('tasting.id');
        $this->move($id, 'terminee', 'Soirée', 'classique');
        $list = collect($this->notebook($ana))->where('bottle.name', 'Glen d’Or 18 ans');
        $this->assertCount(2, $list);
        $this->assertNull($list->firstWhere('id', $own)['event']);
        $this->assertSame(['Soirée'], $list->where('id', '!=', $own)->pluck('event')->values()->all());
    }

    public function test_two_events_or_two_days_are_never_merged(): void
    {
        $ana = $this->identify('ana@exemple.ch');
        foreach (['Midi', 'Soir'] as $title) {
            [$id, $token] = $this->event($title, 'classique');
            $this->join($ana, $token);
            $this->move($id, 'terminee', $title, 'classique');
        }
        $this->assertSame(['Midi', 'Soir', 'Midi', 'Soir'], collect($this->notebook($ana))->sortBy(fn ($t) => [$t['bottle']['name'], $t['event']])->pluck('event')->all());
        // Deux entrées du jour à évaluer : aucune n'est choisie à la place de l'invité.
        $this->taste($ana, ['rating' => 5])->assertCreated();
        $this->assertCount(5, $this->notebook($ana));
        // Un autre jour est une nouvelle dégustation.
        $this->taste($ana, ['rating' => 1, 'tasted_on' => $this->today(-4)])->assertCreated();
        $this->assertCount(6, $this->notebook($ana));
    }

    public function test_a_tasting_waiting_for_an_opinion_is_completed_the_same_day_without_duplicate(): void
    {
        $ana = $this->identify('ana@exemple.ch');
        $ben = $this->identify('ben@exemple.ch');
        $first = $this->taste($ana)->assertCreated()->assertJsonPath('tasting.reviewedOn', null)->json('tasting.id');
        $this->taste($ben)->assertCreated();

        $key = (string) Str::uuid();
        foreach ([1, 2] as $_) {
            $this->taste($ana, ['rating' => 4, 'client_key' => $key])->assertOk()->assertJsonPath('tasting.id', $first)->assertJsonPath('tasting.rating', 4);
        }
        $this->assertSame([null], array_column($this->notebook($ben), 'rating'));
        // Déjà évaluée, ou autre dégustation voulue comme telle : nouvelle entrée.
        $this->taste($ana, ['comment' => 'Le soir'])->assertCreated();
        $this->taste($ana)->assertCreated();
        $this->taste($ana, ['separate' => true, 'rating' => 2])->assertCreated();
        $this->assertCount(4, $this->notebook($ana));
    }

    public function test_perceptions_are_optional_validated_and_never_zero_by_default(): void
    {
        $ana = $this->identify('ana@exemple.ch');
        $this->taste($ana, ['perceptions' => ['inconnu' => 2]])->assertUnprocessable()->assertJsonValidationErrors('perceptions');
        $this->taste($ana, ['perceptions' => ['fume' => 6]])->assertUnprocessable()->assertJsonValidationErrors('perceptions.fume');
        $id = $this->taste($ana, ['perceptions' => ['fume' => 0, 'boise' => null]])->assertCreated()->assertJsonPath('tasting.perceptions', ['fume' => 0])->json('tasting.id');
        // Absentes de la requête : inchangées ; envoyées vides : effacées.
        $put = fn (array $d) => $this->as($ana)->putJson(self::NOTEBOOK."/degustations/{$id}", $d + ['tasted_on' => $this->today(), 'rating' => 4])->assertOk();
        $put([])->assertJsonPath('tasting.perceptions', ['fume' => 0]);
        $this->assertStringContainsString('"perceptions":{}', $put(['perceptions' => []])->getContent());
        $this->assertNull(GuestTasting::query()->sole()->perceptions);

        // Jamais sur la carte : ni celles des invités, ni celles des hôtes.
        $put(['perceptions' => ['fume' => 5]]);
        $b = $this->bottle();
        $this->desk()->postJson("/gestion/api/collection/bottles/{$b->uuid}/ratings", ['rated_on' => $this->today(), 'score_100' => 91, 'perceptions' => ['fume' => 5, 'boise' => 0]])
            ->assertSuccessful()->assertJsonPath('bottle.private.ratings.0.perceptions', ['boise' => 0, 'fume' => 5]);
        $rating = DB::table('owner_ratings')->max('id');
        $this->desk()->putJson("/gestion/api/collection/bottles/{$b->uuid}/ratings/{$rating}", ['rated_on' => $this->today(), 'score_100' => 92])->assertOk()
            ->assertJsonPath('bottle.private.ratings.0.perceptions', ['boise' => 0, 'fume' => 5]);
        $this->desk()->postJson("/gestion/api/collection/bottles/{$b->uuid}/ratings", ['rated_on' => $this->today(), 'score_100' => 91, 'perceptions' => ['x' => 1]])->assertUnprocessable();
        $this->assertStringNotContainsString('perception', $this->as($ana)->getJson('/api/card/bottles')->assertOk()->getContent());
        $this->assertStringNotContainsString('perception', json_encode(PublicBottleResource::make($b->refresh())));
    }

    public function test_the_profile_tells_sensitivity_from_taste(): void
    {
        $ana = $this->identify('ana@exemple.ch');
        $axis = Axis::query()->where('key', 'fume')->value('id');
        foreach (['Glen d’Or 18 ans', 'Kumo Harmony'] as $name) {
            BottleAxisValue::query()->updateOrInsert(['bottle_id' => $this->bottle($name)->id, 'axis_id' => $axis], ['value' => 1, 'certainty' => 'sourced']);
            $this->taste($ana, ['bottle' => $this->bottle($name)->uuid, 'perceptions' => ['fume' => 5]])->assertCreated();
        }
        $profile = fn () => GuestTasteProfile::build(Guest::query()->where('email', 'ana@exemple.ch')->sole());
        // Perçu très fumé, sans avis : une sensibilité, aucune préférence.
        $this->assertSame([], $profile()['axes']);
        $this->assertSame([['key' => 'fume', 'label' => 'Fumé', 'side' => 'up', 'count' => 2]], $profile()['perception']);
        // Aimé : le niveau retenu est celui que l'invité a perçu.
        $this->taste($ana, ['rating' => 5, 'perceptions' => ['fume' => 5]])->assertCreated();
        $this->assertSame(5, collect($profile()['axes'])->firstWhere('key', 'fume')['suggested']);
    }
}
