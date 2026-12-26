<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Lot 5c : le modèle de détourage n'est servi qu'à l'administrateur, jamais à une adresse publique. */
class CutoutModelRouteTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/gestion/modeles/detourage/silueta.onnx';

    private ?string $created = null;

    protected function setUp(): void
    {
        parent::setUp();
        $path = resource_path('modeles/detourage/silueta.onnx');
        if (! is_file($path)) {
            @mkdir(dirname($path), 0755, true);
            file_put_contents($path, 'modele-fictif');
            $this->created = $path;
        }
    }

    protected function tearDown(): void
    {
        if ($this->created) {
            @unlink($this->created);
        }
        parent::tearDown();
    }

    public function test_only_a_confirmed_administrator_gets_the_model(): void
    {
        $this->get(self::URL)->assertRedirect();
        $this->getJson(self::URL)->assertUnauthorized();
        $admin = $this->makeAdmin(twoFactor: false);
        $this->actingAs($admin)->get(self::URL)->assertStatus(403);

        $admin->forceFill(['two_factor_secret' => encrypt('JBSWY3DPEHPK3PXP'), 'two_factor_confirmed_at' => now()])->save();
        $r = $this->actingAs($admin->fresh())->get(self::URL)->assertOk();
        $this->assertSame('application/octet-stream', $r->headers->get('Content-Type'));
        $this->assertStringContainsString('private', (string) $r->headers->get('Cache-Control'));
        $this->assertSame('nosniff', $r->headers->get('X-Content-Type-Options'));
    }

    public function test_unknown_models_and_the_old_public_address_are_not_served(): void
    {
        $admin = $this->actingAs($this->makeAdmin());
        $admin->get('/gestion/modeles/detourage/u2net.onnx')->assertNotFound();
        $admin->get('/gestion/modeles/detourage/..%2F..%2F.env')->assertNotFound();
        $this->assertFileDoesNotExist(public_path('modeles/detourage/silueta.onnx'));
    }
}
