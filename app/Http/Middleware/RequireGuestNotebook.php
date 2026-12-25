<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Mon carnet désactivé (GUEST_NOTEBOOK=false) : ses routes n'existent pas pour les invités. */
class RequireGuestNotebook
{
    public function handle(Request $request, Closure $next): Response
    {
        abort_unless((bool) config('entretemps.guest.notebook'), 404);

        return $next($request);
    }
}
