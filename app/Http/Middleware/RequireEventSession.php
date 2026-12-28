<?php

namespace App\Http\Middleware;

use App\Services\CardAccess;
use App\Tasting\Participation;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige un appareil admis à au moins une dégustation organisée (décision 0062), vérifié à chaque requête. L'attribut
 * ne porte que l'empreinte du cookie : le contrôleur retrouve ensuite la participation à l'événement demandé.
 */
class RequireEventSession
{
    public function __construct(private readonly Participation $participation) {}

    public function handle(Request $request, Closure $next): Response
    {
        $hash = $this->device($request);
        if ($hash === null) {
            return response()->json(['error' => 'event_access_required'], 401);
        }
        $request->attributes->set('event_session', $hash);

        return $next($request);
    }

    /** Appareil connu ; une coupure par l'hôte est expliquée par le contrôleur, événement par événement. */
    private function device(Request $request): ?string
    {
        $hash = $this->hash($request);

        return $hash !== null && $this->participation->ofDevice($hash)->isNotEmpty() ? $hash : null;
    }

    /** Appareil dont au moins un accès est encore ouvert : une coupure ferme aussi l'inscription et la connexion. */
    public function resolve(Request $request): ?string
    {
        $hash = $this->hash($request);
        $open = $hash !== null && $this->participation->ofDevice($hash)->contains(fn ($p) => $p->revoked_at === null && $p->event->access_closed_at === null);

        return $open ? $hash : null;
    }

    private function hash(Request $request): ?string
    {
        $cookie = $request->cookie(config('entretemps.event_cookie'));

        return is_string($cookie) && $cookie !== '' ? CardAccess::hash($cookie) : null;
    }
}
