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
    public function boot(): void
    {
        Fortify::loginView(fn () => view('gestion.auth.login'));
        Fortify::twoFactorChallengeView(fn () => view('gestion.auth.two-factor-challenge'));
        Fortify::confirmPasswordView(fn () => view('gestion.auth.confirm-password'));

        // 5 essais par tranche de 15 minutes, par adresse et par IP.
        RateLimiter::for('login', function (Request $request) {
            return Limit::perMinutes(15, 5)->by(app(LoginRateLimiter::class)->throttleKeyFor($request));
        });

        RateLimiter::for('two-factor', function (Request $request) {
            return Limit::perMinutes(15, 5)->by((string) $request->session()->get('login.id').'|'.$request->ip());
        });
    }
}
