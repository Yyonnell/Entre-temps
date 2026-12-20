<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** La route Fortify de désactivation du TOTP est neutralisée : le TOTP est obligatoire. */
class BlockTwoFactorRemoval
{
    public function handle(Request $request, Closure $next): Response
    {
        $prefix = trim((string) config('fortify.prefix'), '/');

        if ($request->isMethod('DELETE') && $request->is($prefix.'/user/two-factor-authentication')) {
            abort(403);
        }

        return $next($request);
    }
}
