<?php

namespace Tests\Feature;

use App\Ai\AiBudget;
use App\Ai\AiLedger;
use App\Ai\AiPayload;
use App\Ai\AiProvider;
use App\Ai\AiSettings;
use App\Ai\AiUsage;
use App\Models\AiJob;
use App\Models\Bottle;
use App\Support\RecentAuth;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Lot 6f (CDC v0.17 §7) : plafonds facultatifs par usage et écran « Ce qui est envoyé au moteur ». */
class AiUsageCapsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DemoSeeder::class);
    }

    private function billable(): AiProvider
    {
        return new class implements AiProvider
        {
            public function name(): string
            {
                return 'factice';
            }

            public function billable(): bool
            {
                return true;
            }

            public function estimate(AiJob $job): float
            {
                return 1.0;
            }

            public function unavailableReason(): ?string
            {
                return null;
            }

            public function dispatch(array $jobs): void {}
        };
    }

    private function job(): AiJob
    {
        return AiJob::query()->create(['uuid' => (string) Str::uuid7(), 'bottle_id' => Bottle::query()->value('id'), 'kind' => 'identification', 'provider' => 'factice']);
    }

    public function test_a_usage_cap_restricts_further_but_never_lifts_the_global_cap(): void
    {
        AiSettings::put(['monthly_cap_chf' => 10, 'job_cap_chf' => 8]);
        AiLedger::reserve($this->job(), 3.0);
        $this->assertSame('enrichissement', DB::table('ai_ledger')->value('usage'));

        // Sans plafond propre : seul le plafond global compte (3 + 2 ≤ 10).
        $this->assertNull(AiBudget::refusal($this->billable(), 2.0));
        // Plafond « enrichissement » de 4 CHF : 3 + 2 le dépasse, refus avant tout envoi.
        AiSettings::put(['cap_enrichissement_chf' => 4]);
        $this->assertStringContainsString('Plafond « Enrichissement des fiches » atteint', (string) AiBudget::refusal($this->billable(), 2.0));
        // Les autres usages ont leur propre compte.
        AiSettings::put(['cap_sommelier_chf' => 1.5]);
        $this->assertNull(AiBudget::refusal($this->billable(), 1.0, AiUsage::SOMMELIER));
        // Un plafond par usage plus haut que le global ne lève jamais le plafond global.
        AiSettings::put(['cap_enrichissement_chf' => 500]);
        $this->assertStringContainsString('Plafond mensuel atteint', (string) AiBudget::refusal($this->billable(), 7.5));
        // Lot 9A : priorité aux hôtes, les invités ont par défaut leur propre plafond (1 CHF).
        $this->assertSame(1.0, AiSettings::all()['cap_invites_chf']);
    }

    public function test_settings_and_summary_expose_usage_caps_and_the_data_sent(): void
    {
        $admin = $this->makeAdmin();
        $base = AiSettings::all();
        $this->assertNull($base['cap_sommelier_chf']);
        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()])->putJson('/gestion/api/ia/reglages', ['cap_sommelier_chf' => 2.5, 'cap_invites_chf' => null] + $base)->assertOk()
            ->assertJsonPath('settings.cap_sommelier_chf', 2.5)
            ->assertJsonPath('settings.cap_invites_chf', null);
        $this->actingAs($admin)->withSession([RecentAuth::CONFIRMED => now()->getTimestamp()])->putJson('/gestion/api/ia/reglages', ['cap_invites_chf' => -1] + $base)->assertUnprocessable();

        $r = $this->actingAs($admin)->getJson('/gestion/api/ia')->assertOk();
        $this->assertSame(['enrichissement', 'sommelier', 'invites'], array_column($r->json('usage.usages'), 'key'));
        $this->assertSame(2.5, collect($r->json('usage.usages'))->firstWhere('key', 'sommelier')['cap_chf']);
        // L'écran décrit exactement la liste blanche AiPayload, plus l'identifiant et la catégorie.
        $this->assertCount(count(AiPayload::FIELDS) + 2, $r->json('payload.sent'));
        // Appels directs (décision 0065) : chacun est décrit à l'écran.
        $this->assertCount(11, $r->json('payload.direct'));
        $never = implode(' ', $r->json('payload.never'));
        foreach (['Prix d’achat', 'fournisseurs', 'Vos notes et commentaires', 'Identité des invités', 'intentions de rachat'] as $private) {
            $this->assertStringContainsString($private, $never);
        }
    }
}
