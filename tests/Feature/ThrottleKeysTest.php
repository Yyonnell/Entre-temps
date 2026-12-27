<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Sans nom, toutes les limites « throttle:N,M » d'un même compte partagent un seul compteur (Laravel : clé = utilisateur).
 * Une route très sollicitée épuiserait alors la limite d'une autre (constaté : l'audit qualité, 10/min, refusé après
 * des lectures de profil). Chaque limite d'une route authentifiée porte donc son propre nom.
 */
class ThrottleKeysTest extends TestCase
{
    public function test_every_numeric_throttle_on_admin_routes_is_named(): void
    {
        $unnamed = [];
        foreach (Route::getRoutes() as $route) {
            if (! str_starts_with($route->uri(), 'gestion')) {
                continue;
            }
            foreach ($route->gatherMiddleware() as $m) {
                if (is_string($m) && preg_match('/^throttle:\d+,\d+$/', $m)) {
                    $unnamed[] = $route->methods()[0].' '.$route->uri().' '.$m;
                }
            }
        }
        $this->assertSame([], $unnamed);
    }
}
