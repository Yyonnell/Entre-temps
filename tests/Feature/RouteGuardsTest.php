<?php

namespace Tests\Feature;

use App\Http\Middleware\RequireAiToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Point 12 : inventaire exact des gardes de chaque couple méthode/route (« un UUID n'est jamais une
 * autorisation »). Revue 1/2 de la PR 78 : chaque famille a son jeu de gardes attendu, comparé à l'identique ;
 * une route publique doit figurer dans la liste justifiée ; aucune exception par préfixe.
 */
class RouteGuardsTest extends TestCase
{
    private const GUARDS = ['auth', 'auth:web', 'guest:web', 'two-factor-confirmed', 'password.confirm', 'card', 'card.or.event', 'event.session', 'guest.notebook', 'guest.identity', RequireAiToken::class];

    /** Couples méthode/route sans aucun garde, chacun protégé autrement. */
    private const PUBLIC = [
        'GET /' => 'page de la carte : données servies seulement par l’API sous session de carte',
        'GET up' => 'santé, sans donnée',
        'GET media/{media}' => 'contrôle dans MediaController (session de carte ou administrateur)',
        'GET internal/cron' => 'jeton WebCron vérifié dans le contrôleur',
        'POST api/card/session' => 'ouverture de session par jeton de lien',
        'DELETE api/card/session' => 'fermeture de sa propre session',
    ];

    /** Couples hors règle générale de leur famille, avec leurs gardes exacts. */
    private const SPECIAL = [
        'POST api/card/moi/connexion' => ['guest.notebook'],
        'DELETE api/card/moi/session' => ['guest.notebook'],
        'GET api/card/moi' => ['card.or.event', 'guest.notebook'],
        'POST api/card/moi/connexion-mot-de-passe' => ['card.or.event', 'guest.notebook'],
        'POST api/card/moi/lien' => ['card.or.event', 'guest.notebook'],
        // Dégustation ouverte par son QR (décision 0062) : jeton vérifié par le contrôleur, plafonné.
        'POST api/card/degustation/rejoindre' => ['guest.notebook'],
        // Événements rejoints par cet appareil, vide sinon.
        'GET api/card/degustation' => ['guest.notebook'],
        'GET gestion/login' => ['guest:web'],
        'POST gestion/login' => ['guest:web'],
        'POST gestion/passkeys/login' => ['guest:web'],
        'GET gestion/passkeys/login/options' => ['guest:web'],
        // Invités sans compte (décision 0056) : session de carte seule, secret de l'appareil vérifié par le contrôleur.
        'POST api/card/moi/inscription' => ['card.or.event', 'guest.notebook'],
        'POST api/card/moi/avis-anonymes' => ['card', 'guest.notebook'],
        'PUT api/card/moi/avis-anonymes/{key}' => ['card', 'guest.notebook'],
        'DELETE api/card/moi/avis-anonymes/{key}' => ['card', 'guest.notebook'],
        'GET gestion/two-factor-challenge' => ['guest:web'],
        'POST gestion/two-factor-challenge' => ['guest:web'],
        'POST gestion/logout' => ['auth:web'],
        'GET gestion/confirmer' => ['auth:web', 'two-factor-confirmed'],
        'POST gestion/confirmer' => ['auth:web', 'two-factor-confirmed'],
        'POST gestion/passkeys/confirm' => ['auth:web', 'two-factor-confirmed'],
        'GET gestion/passkeys/confirm/options' => ['auth:web', 'two-factor-confirmed'],
    ];

    /** @return list<string>|null jeux de gardes admis pour la famille ; null si aucune famille ne couvre la route */
    private static function family(string $uri): ?array
    {
        return match (true) {
            str_starts_with($uri, 'gestion') => ['auth|two-factor-confirmed', 'auth|password.confirm|two-factor-confirmed'],
            // Carnet personnel, export, dégustations organisées, mot de passe, effacement : identité invitée en plus.
            // Participation d'un invité identifié : accès à la carte ou à un événement ; jamais le contenu du carnet.
            str_starts_with($uri, 'api/card/moi/degustations-organisees') => ['card.or.event|guest.identity|guest.notebook'],
            str_starts_with($uri, 'api/card/degustation') => ['event.session|guest.notebook'],
            str_starts_with($uri, 'api/card/moi') => ['card|guest.identity|guest.notebook'],
            str_starts_with($uri, 'api/card') => ['card'],
            str_starts_with($uri, 'api/ia') => [RequireAiToken::class],
            default => null,
        };
    }

    public function test_every_method_and_route_has_exactly_the_expected_guards(): void
    {
        $wrong = [];
        $seenPublic = [];
        foreach (Route::getRoutes() as $route) {
            $guards = array_values(array_intersect(self::GUARDS, array_filter($route->gatherMiddleware(), 'is_string')));
            sort($guards);
            foreach (array_diff($route->methods(), ['HEAD']) as $method) {
                $key = $method.' '.$route->uri();
                if (isset(self::PUBLIC[$key])) {
                    $seenPublic[] = $key;
                    $ok = $guards === [];
                } elseif (isset(self::SPECIAL[$key])) {
                    $expected = self::SPECIAL[$key];
                    sort($expected);
                    $ok = $guards === $expected;
                } else {
                    $ok = in_array(implode('|', $guards), self::family($route->uri()) ?? [], true);
                }
                if (! $ok) {
                    $wrong[] = $key.' ['.implode(', ', $guards).']';
                }
            }
        }
        $this->assertSame([], $wrong);
        // La liste des exceptions publiques ne garde aucune entrée périmée.
        $this->assertEqualsCanonicalizing(array_keys(self::PUBLIC), $seenPublic);
    }

    public function test_notebook_export_and_organised_tastings_require_the_guest_identity(): void
    {
        foreach (['GET api/card/moi/carnet', 'GET api/card/moi/carnet/export', 'GET api/card/moi/degustations-organisees', 'PUT api/card/moi/mot-de-passe', 'POST api/card/moi/adresse', 'DELETE api/card/moi'] as $key) {
            [$method, $uri] = explode(' ', $key);
            $route = Route::getRoutes()->match(Request::create('/'.$uri, $method));
            $this->assertContains('guest.identity', $route->gatherMiddleware(), $key);
        }
    }
}
