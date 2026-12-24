<?php

namespace App\Http\Middleware;

use App\Support\WriteLock;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Écritures de l'administration (méthodes autres que GET/HEAD) sérialisées avec la
 * restauration : pendant une restauration, elles attendent quelques secondes puis sont
 * refusées (503) sans rien écrire. Les routes de restauration gèrent elles-mêmes le verrou.
 */
class SerializeAdminWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->isMethodSafe() || $request->is('gestion/api/restaurations', 'gestion/api/restaurations/*')) {
            return $next($request);
        }
        if (! WriteLock::acquire()) {
            return response()->json([
                'message' => 'Une restauration est en cours : rien n’a été enregistré. Réessayez dans quelques minutes.',
                'error' => 'restore_in_progress',
            ], 503, ['Retry-After' => '60']);
        }
        try {
            return $next($request);
        } finally {
            WriteLock::release();
        }
    }
}
