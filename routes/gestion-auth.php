<?php

use App\Http\Controllers\Gestion\PasskeyConfirmController;
use App\Http\Controllers\Gestion\PasskeyLoginController;
use App\Http\Controllers\Gestion\RecentAuthController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;

/*
| Routes d'authentification de l'administration, déclarées explicitement.
|
| Les routes Fortify et laravel/passkeys par défaut sont désactivées
| (Fortify::ignoreRoutes, qui désactive aussi celles du paquet passkeys) :
| seules la connexion (clé d'accès, ou mot de passe puis TOTP), la
| déconnexion et la confirmation récente (clé d'accès, ou mot de passe + TOTP)
| existent. Aucune route web ne permet d'activer, d'afficher,
| de régénérer ou de désactiver le TOTP ou les codes de secours : leur
| configuration se fait exclusivement en console (décision 0003).
*/
Route::prefix('gestion')->middleware(['web', 'no-store'])->group(function () {
    Route::get('login', [AuthenticatedSessionController::class, 'create'])
        ->middleware('guest:web')
        ->name('login');
    Route::post('login', [AuthenticatedSessionController::class, 'store'])
        ->middleware(['guest:web', 'throttle:login'])
        ->name('login.store');

    Route::get('two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'create'])
        ->middleware('guest:web')
        ->name('two-factor.login');
    Route::post('two-factor-challenge', [TwoFactorAuthenticatedSessionController::class, 'store'])
        ->middleware(['guest:web', 'throttle:two-factor'])
        ->name('two-factor.login.store');

    // Connexion par clé d'accès seule (sous-lot 1a+).
    Route::get('passkeys/login/options', [PasskeyLoginController::class, 'options'])
        ->middleware(['guest:web', 'throttle:passkey'])
        ->name('passkey.login.options');
    Route::post('passkeys/login', [PasskeyLoginController::class, 'store'])
        ->middleware(['guest:web', 'throttle:passkey'])
        ->name('passkey.login');

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:web')
        ->name('logout');

    Route::get('confirmer', [RecentAuthController::class, 'show'])
        ->middleware(['auth:web', 'two-factor-confirmed'])
        ->name('password.confirm');
    Route::post('confirmer', [RecentAuthController::class, 'store'])
        ->middleware(['auth:web', 'two-factor-confirmed', 'throttle:confirm-password'])
        ->name('password.confirm.store');

    Route::get('passkeys/confirm/options', [PasskeyConfirmController::class, 'options'])
        ->middleware(['auth:web', 'two-factor-confirmed', 'throttle:passkey'])
        ->name('passkey.confirm.options');
    Route::post('passkeys/confirm', [PasskeyConfirmController::class, 'store'])
        ->middleware(['auth:web', 'two-factor-confirmed', 'throttle:confirm-password'])
        ->name('passkey.confirm');
});
