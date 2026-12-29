<?php

namespace App\Http\Middleware;

use App\Ai\TrialScope;
use Closure;
use Illuminate\Auth\Middleware\RequirePassword;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Ouverture de l'IA (décision 0077) : confirmation récente exigée pour l'ouverture limitée à quelques heures ; en mode
 * durable, la session de gestion avec double authentification suffit, comme demandé par Lionel.
 */
class ConfirmTimedOpening
{
    public function __construct(private RequirePassword $confirm) {}

    public function handle(Request $request, Closure $next): Response
    {
        return TrialScope::lasting() ? $next($request) : $this->confirm->handle($request, $next);
    }
}
