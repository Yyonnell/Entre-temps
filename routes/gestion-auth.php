<?php

use App\Http\Controllers\Gestion\RecentAuthController;
use Illuminate\Support\Facades\Route;
use Laravel\Fortify\Http\Controllers\AuthenticatedSessionController;
use Laravel\Fortify\Http\Controllers\TwoFactorAuthenticatedSessionController;

/*
| Routes d'authentification de l'administration, déclarées explicitement.
|
| Les routes Fortify par défaut sont désactivées (Fortify::ignoreRoutes) :
| seules la connexion, le défi TOTP, la déconnexion et la confirmation du
| mot de passe (avec code TOTP) existent. Aucune route web ne permet d'activer, d'afficher,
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

    Route::post('logout', [AuthenticatedSessionController::class, 'destroy'])
        ->middleware('auth:web')
        ->name('logout');

    Route::get('confirmer', [RecentAuthController::class, 'show'])
        ->middleware(['auth:web', 'two-factor-confirmed'])
        ->name('password.confirm');
    Route::post('confirmer', [RecentAuthController::class, 'store'])
        ->middleware(['auth:web', 'two-factor-confirmed', 'throttle:confirm-password'])
        ->name('password.confirm.store');
});
