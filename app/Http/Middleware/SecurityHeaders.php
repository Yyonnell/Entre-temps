<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        $connect = "'self'";
        $script = "'self'";
        $style = "'self'";
        $image = "'self' data:";
        // Administration seulement : le détourage local exécute un modèle en WebAssembly sur l'appareil.
        if ($request->is('gestion', 'gestion/*')) {
            $script .= " 'wasm-unsafe-eval'";
            // Aperçu, avant tout envoi, d'une photo choisie sur l'appareil (décision 0078) : images seulement.
            $image .= ' blob:';
        }

        // Serveur de développement Vite (local uniquement).
        if (app()->environment('local') && Vite::isRunningHot()) {
            $hot = trim((string) file_get_contents(public_path('hot')));
            $ws = preg_replace('#^http#', 'ws', $hot);
            $connect .= " {$hot} {$ws}";
            $script .= " {$hot}";
            $style .= " {$hot} 'unsafe-inline'";
        }

        $csp = implode('; ', [
            "default-src 'self'",
            "script-src {$script}",
            "style-src {$style}",
            "img-src {$image}",
            "font-src 'self'",
            "connect-src {$connect}",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'none'",
        ]);

        $headers = [
            'Content-Security-Policy' => $csp,
            'Referrer-Policy' => 'no-referrer',
            'X-Content-Type-Options' => 'nosniff',
            'X-Frame-Options' => 'DENY',
            'Permissions-Policy' => 'geolocation=(), microphone=(), payment=(), usb=()',
            'Cross-Origin-Opener-Policy' => 'same-origin',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];

        if ($request->isSecure() && ! app()->environment('local', 'testing')) {
            $headers['Strict-Transport-Security'] = 'max-age=31536000; includeSubDomains';
        }

        foreach ($headers as $name => $value) {
            if (! $response->headers->has($name)) {
                $response->headers->set($name, $value);
            }
        }

        return $response;
    }
}
