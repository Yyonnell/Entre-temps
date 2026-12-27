<?php

namespace Tests\Feature;

use App\Models\Setting;
use Database\Seeders\E2eSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** T9 (côté serveur) et T12 : projection publique et réglages globaux. */
class PrivacyProjectionTest extends TestCase
{
    use RefreshDatabase;

    private string $cookie;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(E2eSeeder::class);
        [, $token] = $this->newLink();
        $this->cookie = $this->openCardSession($token);
    }

    private function catalog(): string
    {
        return $this->withCredentials()->withUnencryptedCookie(config('entretemps.card_cookie'), $this->cookie)
            ->getJson('/api/card/bottles')->assertOk()->getContent();
    }

    public function test_private_canary_values_never_reach_the_card(): void
    {
        $json = $this->catalog();

        $needles = [
            E2eSeeder::CANARY_COMMENT, E2eSeeder::CANARY_SUPPLIER, '987654', 'price', 'supplier', 'acquisition', 'is_demo', 'token', 'path',
            // Modèle de fiche 1b : favori, intention de racheter, notes privées, extraits
            // de sources, clés de provenance privées, schémas d'URL dangereux, clés inconnues.
            'favorite', 'repurchase', '"notes"', 'excerpt', 'purchase.', 'javascript:', 'secret_key', 'rights_', 'derived_from', 'processing_method',
        ];
        foreach ($needles as $needle) {
            $this->assertStringNotContainsString($needle, $json, "Fuite de « {$needle} » dans l'API de la carte");
        }
    }

    public function test_owner_opinions_are_hidden_by_default(): void
    {
        $this->assertFalse(Setting::bool('show_owner_scores'));
        $this->assertFalse(Setting::bool('show_owner_comments'));
        $this->assertStringNotContainsString('"owner"', $this->catalog());
        $this->assertStringNotContainsString('"hosts"', $this->catalog());
    }

    public function test_the_two_settings_are_independent_and_apply_immediately(): void
    {
        Setting::put('show_owner_scores', true);
        $json = $this->catalog();
        $this->assertStringContainsString('"score":77', $json);
        $this->assertStringNotContainsString(E2eSeeder::CANARY_COMMENT, $json);

        Setting::put('show_owner_scores', false);
        Setting::put('show_owner_comments', true);
        $json = $this->catalog();
        $this->assertStringContainsString(E2eSeeder::CANARY_COMMENT, $json);
        $this->assertStringNotContainsString('"score":77', $json);

        Setting::put('show_owner_comments', false);
        $this->assertStringNotContainsString(E2eSeeder::CANARY_COMMENT, $this->catalog());
        // Même publiés, prix et fournisseur ne sortent jamais.
        $this->assertStringNotContainsString('987654', $json);
    }

    public function test_card_shell_contains_no_data_and_no_admin_entry_point(): void
    {
        foreach (['/', '/?admin=1', '/?admin=true'] as $uri) {
            $html = $this->get($uri)->assertOk()->getContent();
            $this->assertStringNotContainsString('/gestion', $html);
            $this->assertStringNotContainsString('admin/main', $html);
            $this->assertStringNotContainsString(E2eSeeder::CANARY_COMMENT, $html);
            $this->assertStringNotContainsString('Glen', $html);
        }
    }
}
