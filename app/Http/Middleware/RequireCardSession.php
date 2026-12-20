<?php

namespace App\Http\Middleware;

use App\Services\CardAccess;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige une session de carte valide, rattachée à un lien d'accès non révoqué.
 * Vérifié à chaque requête (API et médias) : aucune autorisation n'est mise en cache.
 */
class RequireCardSession
{
    public function __construct(private readonly CardAccess $access) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cookie = config('entretemps.card_cookie');
        $session = $this->access->resolveSession($request->cookie($cookie));

        if ($session === null) {
            return response()
                ->json(['error' => 'card_access_required'], 401)
                ->withCookie(Cookie::forget($cookie));
        }

        $request->attributes->set('card_session', $session);

        $response = $next($request);

        // Durée glissante : le cookie suit la nouvelle échéance de la session.
        if ($session->wasExtended && method_exists($response, 'withCookie')) {
            $response->withCookie($this->access->cookieFor((string) $request->cookie($cookie), $session));
        }

        return $response;
    }
}
