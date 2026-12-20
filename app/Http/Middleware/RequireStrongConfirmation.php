<?php

namespace App\Http\Middleware;

use App\Support\RecentAuth;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Exige une confirmation récente par mot de passe + code TOTP (et non par une
 * clé d'accès). Utilisé pour l'inscription d'une nouvelle clé d'accès.
 */
class RequireStrongConfirmation
{
    public function handle(Request $request, Closure $next): Response
    {
        if (RecentAuth::isStrong($request)) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Confirmation par mot de passe et code requise.',
                'error' => 'strong_confirmation_required',
            ], 423);
        }

        return redirect()->guest(route('password.confirm', ['fort' => 1]));
    }
}
