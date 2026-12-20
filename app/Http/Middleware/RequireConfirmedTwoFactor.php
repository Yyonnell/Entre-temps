<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * La double authentification est obligatoire. Un administrateur sans TOTP
 * confirmé est déconnecté : la configuration se fait uniquement en console
 * (`php artisan admin:create` ou `admin:reset-2fa`), jamais par le web.
 */
class RequireConfirmedTwoFactor
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user === null || ! method_exists($user, 'hasConfirmedTwoFactor') || ! $user->hasConfirmedTwoFactor()) {
            Auth::guard('web')->logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            abort(403, 'Double authentification non configurée.');
        }

        return $next($request);
    }
}
