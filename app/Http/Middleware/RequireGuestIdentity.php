<?php

namespace App\Http\Middleware;

use App\Services\GuestIdentity;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige une identité invitée (Mon carnet) valide, vérifiée à chaque requête.
 * Toujours placé après `card` : l'identité ne remplace pas l'accès à la carte.
 */
class RequireGuestIdentity
{
    public function __construct(private readonly GuestIdentity $identity) {}

    public function handle(Request $request, Closure $next): Response
    {
        $cookie = config('entretemps.guest.cookie');
        $session = $this->identity->resolveSession($request->cookie($cookie));

        if ($session === null) {
            return response()->json(['error' => 'guest_identity_required'], 401)->withCookie($this->identity->forgetCookie());
        }

        $request->attributes->set('guest_session', $session);
        $request->attributes->set('guest', $session->guest);

        $response = $next($request);

        if ($session->wasExtended && $session->exists && method_exists($response, 'withCookie')) {
            $response->withCookie($this->identity->cookieFor((string) $request->cookie($cookie), $session));
        }

        return $response;
    }
}
