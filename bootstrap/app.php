<?php

use App\Http\Controllers\CronProbeController;
use App\Http\Controllers\Ia\TaskApiController;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RequireAiToken;
use App\Http\Middleware\RequireCardOrEvent;
use App\Http\Middleware\RequireCardSession;
use App\Http\Middleware\RequireConfirmedTwoFactor;
use App\Http\Middleware\RequireEventSession;
use App\Http\Middleware\RequireGuestIdentity;
use App\Http\Middleware\RequireGuestNotebook;
use App\Http\Middleware\RequireStrongConfirmation;
use App\Http\Middleware\SecurityHeaders;
use App\Http\Middleware\SerializeAdminWrites;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Support\Facades\Route;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
        then: function () {
            // Prototype WebCron : hors du groupe « web » (ni session, ni cookie).
            Route::get('internal/cron', CronProbeController::class)
                ->middleware([SecurityHeaders::class, NoStore::class, 'throttle:10,1']);
            // API de la tâche IA (lot 2a) : jeton porteur, ni session ni cookie, propositions seulement.
            // serialize.writes AVANT le jeton : les contrôles d'une écriture se font sous le verrou des écritures.
            Route::prefix('api/ia')->middleware([SecurityHeaders::class, NoStore::class, 'throttle:120,1,ia-tache', SerializeAdminWrites::class, RequireAiToken::class])
                ->group(function () {
                    Route::get('demandes', [TaskApiController::class, 'index']);
                    Route::get('demandes/{job}', [TaskApiController::class, 'show'])->whereUuid('job');
                    Route::get('demandes/{job}/photo', [TaskApiController::class, 'photo'])->whereUuid('job');
                    Route::post('demandes/{job}/propositions', [TaskApiController::class, 'proposals'])->whereUuid('job');
                    // Détourage fidèle : masque seulement, visuel composé par le serveur depuis la photo originale.
                    Route::post('demandes/{job}/masque', [TaskApiController::class, 'mask'])->whereUuid('job');
                    Route::post('demandes/{job}/fin', [TaskApiController::class, 'finish'])->whereUuid('job');
                });
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        // Valeur aléatoire déjà hachée en base : le chiffrement du cookie de carte est inutile.
        $middleware->encryptCookies(except: ['et_carte', 'et_carnet']);
        $middleware->alias([
            'card' => RequireCardSession::class,
            'card.or.event' => RequireCardOrEvent::class,
            'event.session' => RequireEventSession::class,
            'guest.identity' => RequireGuestIdentity::class,
            'guest.notebook' => RequireGuestNotebook::class,
            'two-factor-confirmed' => RequireConfirmedTwoFactor::class,
            'no-store' => NoStore::class,
            'strong.confirm' => RequireStrongConfirmation::class,
            'serialize.writes' => SerializeAdminWrites::class,
        ]);
        // TOTP vérifié avant la résolution des UUID : aucun indice d'existence sans double facteur.
        $middleware->prependToPriorityList(SubstituteBindings::class, RequireConfirmedTwoFactor::class);
        $middleware->redirectGuestsTo(fn (Request $request) => $request->expectsJson() ? null : route('login'));
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // Jamais de jeton ni de mot de passe renvoyé dans la session ou les journaux.
        $exceptions->dontFlash(['token', 'password', 'password_confirmation', 'code', 'recovery_code']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*', 'gestion/api/*', 'internal/*') || $request->expectsJson(),
        );
    })->create();
