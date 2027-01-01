<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Historique mensuel des coûts de l'IA (décision 0100) : lecture seule du registre, bornée, réservée aux hôtes. */
class AiHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function entry(string $period, string $entry, float $amount, string $usage = 'enrichissement', ?float $measured = null, ?int $of = null): int
    {
        return DB::table('ai_ledger')->insertGetId([
            'job_uuid' => (string) Str::uuid(), 'provider' => 'api_gemini', 'usage' => $usage, 'entry' => $entry, 'reservation_id' => $of,
            'amount_chf' => $amount, 'measured_chf' => $measured, 'period' => $period, 'note' => null, 'created_at' => now(),
        ]);
    }

    public function test_older_months_are_read_from_the_ledger_without_any_call(): void
    {
        $this->travelTo('2027-01-15 10:00:00');
        Http::preventStrayRequests();
        $one = $this->entry('2026-06-01', 'reservation', 0.15);
        $this->entry('2026-06-01', 'mesure', 0, 'enrichissement', 0.0042, $one);
        // Régularisation écrite plus tard : elle compte dans le mois de la réservation.
        $this->entry('2026-06-01', 'ajustement', -0.14, 'enrichissement', null, $one);
        $this->entry('2026-06-01', 'reservation', 0.15, 'invites');
        $gone = $this->entry('2026-07-01', 'reservation', 0.15, 'sommelier');
        $this->entry('2026-07-01', 'release', -0.15, 'sommelier', null, $gone);
        $before = DB::table('ai_ledger')->get()->toJson();

        $this->actingAs($this->makeAdmin());
        $r = $this->getJson('/gestion/api/ia/historique?jusque=2026-07')->assertOk()->assertJsonCount(6, 'history')->assertJsonPath('first_month', '2026-06');
        $months = collect($r->json('history'))->keyBy('month');
        $this->assertSame(['2026-02', '2026-03', '2026-04', '2026-05', '2026-06', '2026-07'], $months->keys()->all());
        $this->assertFalse($months['2026-05']['recorded']);
        $june = $months['2026-06'];
        $this->assertSame([0.16, 0.0042, 2, 1], [$june['reserved_chf'], $june['measured_chf'], $june['calls'], $june['measured_calls']]);
        $guests = collect($june['usages'])->firstWhere('key', 'invites');
        $this->assertSame([1, 0], [$guests['calls'], $guests['measured_calls']], 'Un appel sans mesure reste signalé comme tel.');
        $this->assertTrue($months['2026-07']['recorded']);
        $this->assertSame(0, $months['2026-07']['calls']);
        $this->assertSame($before, DB::table('ai_ledger')->get()->toJson());

        $this->getJson('/gestion/api/ia/historique?jusque=2027-02')->assertUnprocessable();
        $this->getJson('/gestion/api/ia/historique?jusque=2019-01')->assertUnprocessable();
        $this->getJson('/gestion/api/ia/historique')->assertUnprocessable();
    }
}
