<?php

use App\Http\Controllers\CronProbeController;
use App\Http\Middleware\NoStore;
use App\Http\Middleware\RequireCardSession;
use App\Http\Middleware\RequireConfirmedTwoFactor;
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
        },
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->append(SecurityHeaders::class);
        // Valeur aléatoire déjà hachée en base : le chiffrement du cookie de carte est inutile.
        $middleware->encryptCookies(except: ['et_carte']);
        $middleware->alias([
            'card' => RequireCardSession::class,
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
