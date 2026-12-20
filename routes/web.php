<?php

use App\Http\Controllers\Card\CardCatalogController;
use App\Http\Controllers\Card\CardPageController;
use App\Http\Controllers\Card\CardSessionController;
use App\Http\Controllers\Gestion\AdminPageController;
use App\Http\Controllers\Gestion\CardLinkController;
use App\Http\Controllers\Gestion\PasskeyController;
use App\Http\Controllers\MediaController;
use Illuminate\Support\Facades\Route;

/*
| Carte des invités. Accès sans compte, par lien privé révocable.
| Aucune route ni aucun lien vers l'administration depuis la carte.
*/
Route::get('/', CardPageController::class)->name('card');

Route::prefix('api/card')->middleware('no-store')->group(function () {
    Route::post('session', [CardSessionController::class, 'store'])->middleware('throttle:'.config('entretemps.card_session_per_minute').',1');
    Route::delete('session', [CardSessionController::class, 'destroy']);

    Route::middleware('card')->group(function () {
        Route::get('bottles', [CardCatalogController::class, 'index']);
    });
});

Route::get('media/{media}', [MediaController::class, 'show'])->name('media.show');

/*
| Administration (Lionel). Connexion Fortify sous /gestion, TOTP obligatoire.
*/
require __DIR__.'/gestion-auth.php';

Route::prefix('gestion')->middleware(['auth', 'two-factor-confirmed'])->group(function () {
    Route::get('/{page?}', AdminPageController::class)
        ->where('page', 'acces|securite')
        ->middleware('no-store')
        ->name('gestion');

    Route::prefix('api')->middleware('no-store')->group(function () {
        Route::get('card-links', [CardLinkController::class, 'index']);
        // Actions sensibles et révélation du jeton (URL, QR) : confirmation récente (mot de passe + TOTP) exigée.
        Route::middleware('password.confirm')->group(function () {
            Route::post('card-links', [CardLinkController::class, 'store']);
            Route::post('card-links/{link}/revoke', [CardLinkController::class, 'revoke']);
            Route::post('card-links/{link}/renew', [CardLinkController::class, 'renew']);
            Route::get('card-links/{link}/url', [CardLinkController::class, 'url']);
            Route::get('card-links/{link}/qr.svg', [CardLinkController::class, 'qr']);
            Route::delete('passkeys/{passkey}', [PasskeyController::class, 'destroy']);
            Route::post('sessions/close-others', [PasskeyController::class, 'closeOtherSessions']);
        });

        // Clés d'accès. Inscription : confirmation récente par mot de passe + TOTP uniquement.
        Route::get('passkeys', [PasskeyController::class, 'index']);
        Route::middleware(['strong.confirm', 'throttle:passkey'])->group(function () {
            Route::post('passkeys/options', [PasskeyController::class, 'options']);
            Route::post('passkeys', [PasskeyController::class, 'store']);
        });
    });
});
