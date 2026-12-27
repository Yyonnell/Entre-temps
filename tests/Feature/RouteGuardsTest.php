<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Point 12 : inventaire des gardes de toutes les routes (« un UUID n'est jamais une autorisation »). Toute
 * nouvelle route publique doit être ajoutée ici consciemment, avec sa justification.
 */
class RouteGuardsTest extends TestCase
{
    /** Routes sans session d'administrateur ni de carte, chacune protégée autrement. */
    private const PUBLIC = [
        'GET /' => 'page de la carte : données servies seulement par l’API sous session de carte',
        'GET up' => 'santé, sans donnée',
        'GET media/{media}' => 'contrôle dans MediaController (session de carte ou administrateur)',
        'GET internal/cron' => 'jeton WebCron vérifié dans le contrôleur',
        'POST api/card/session' => 'ouverture de session par jeton de lien',
        'DELETE api/card/session' => 'fermeture de sa propre session',
        'POST api/card/moi/connexion' => 'connexion Mon carnet par lien à usage unique',
        'DELETE api/card/moi/session' => 'déconnexion Mon carnet',
        'GET gestion/login' => 'connexion',
        'POST gestion/login' => 'connexion',
        'POST gestion/passkeys/login' => 'connexion par clé d’accès',
        'GET gestion/passkeys/login/options' => 'connexion par clé d’accès',
        'GET gestion/two-factor-challenge' => 'second facteur',
        'POST gestion/two-factor-challenge' => 'second facteur',
        'POST gestion/logout' => 'déconnexion (session authentifiée exigée)',
    ];

    public function test_every_route_is_guarded_or_explicitly_public(): void
    {
        $unguarded = [];
        foreach (Route::getRoutes() as $route) {
            $key = $route->methods()[0].' '.$route->uri();
            $mw = implode(' ', array_map(fn ($m) => is_string($m) ? $m : '', $route->gatherMiddleware()));
            $guarded = match (true) {
                str_starts_with($route->uri(), 'gestion') => str_contains($mw, 'auth') && str_contains($mw, 'two-factor-confirmed'),
                str_starts_with($route->uri(), 'api/card') => preg_match('/(^| )card( |$)/', $mw) === 1,
                str_starts_with($route->uri(), 'api/ia') => str_contains($mw, 'RequireAiToken'),
                default => false,
            };
            if (! $guarded && ! isset(self::PUBLIC[$key]) && ! str_starts_with($route->uri(), '_')) {
                $unguarded[] = $key.' ['.$mw.']';
            }
        }
        $this->assertSame([], $unguarded);
    }
}
