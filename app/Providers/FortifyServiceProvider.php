<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Laravel\Fortify\Fortify;
use Laravel\Fortify\LoginRateLimiter;

class FortifyServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Routes déclarées explicitement dans routes/gestion-auth.php :
        // aucune route web de gestion du TOTP ou des codes de secours.
        Fortify::ignoreRoutes();
    }

    public function boot(): void
    {
        Fortify::loginView(fn () => view('gestion.auth.login'));
        Fortify::twoFactorChallengeView(fn () => view('gestion.auth.two-factor-challenge'));

        // 5 essais par tranche de 15 minutes, par adresse et par IP.
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinutes(15, 5)->by(app(LoginRateLimiter::class)->throttleKeyFor($request));
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinutes(15, 5)->by((string) $request->session()->get('login.id').'|'.$request->ip());
        });

        // Clés d'accès : 30 demandes par minute et par IP (options et vérifications). Une signature
        // WebAuthn ne se devine pas : la limite vise les abus, pas la force brute.
        RateLimiter::for('passkey', function (Request $request) {
            return Limit::perMinute(30)->by('passkey|'.$request->ip());
        });

        RateLimiter::for('confirm-password', function (Request $request) {
            return Limit::perMinutes(15, 5)->by('confirm|'.$request->user()?->getAuthIdentifier().'|'.$request->ip());
        });
    }
}
