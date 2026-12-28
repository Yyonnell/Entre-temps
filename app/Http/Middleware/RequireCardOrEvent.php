<?php

namespace App\Http\Middleware;

use App\Services\CardAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Accès à la carte, ou à défaut admission à une dégustation organisée (décision 0062) : inscription, connexion et
 * participation seulement. Le catalogue et le contenu du carnet exigent toujours la session de carte.
 */
class RequireCardOrEvent
{
    public function __construct(private readonly CardAccess $cards, private readonly RequireCardSession $card, private readonly RequireEventSession $event) {}

    public function handle(Request $request, Closure $next): Response
    {
        $hasCard = $this->cards->resolveSession($request->cookie(config('entretemps.card_cookie'))) !== null;
        if (! $hasCard && $this->event->resolve($request) !== null) {
            return $this->event->handle($request, $next);
        }

        return $this->card->handle($request, $next);
    }
}
