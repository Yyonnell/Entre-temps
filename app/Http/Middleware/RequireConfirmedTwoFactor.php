<?php

namespace App\Http\Middleware;

use App\Hosts\CurrentHost;
use App\Models\User;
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
        // Lot 8b (revue ChatGPT de la PR 65) : avant tout accès ou effet de gestion, le compte doit être celui
        // d'un hôte actif. Pas de déconnexion : le compte peut encore se déconnecter normalement.
        if (! $user instanceof User || ! CurrentHost::allows($user)) {
            abort(403, 'Ce compte n’est rattaché à aucun hôte actif.');
        }

        return $next($request);
    }
}
