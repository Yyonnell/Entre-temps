<?php

namespace App\Http\Middleware;

use App\Ai\AiSettings;
use App\Models\AiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de la tâche IA (décision 0017) : jeton porteur à portée « propositions » seulement,
 * comparé par empreinte, révocable. Saisie assistée désactivée = aucune réponse utile (403).
 */
class RequireAiToken
{
    public function handle(Request $request, Closure $next): Response
    {
        $raw = (string) $request->bearerToken();
        $token = strlen($raw) >= 40 && strlen($raw) <= 100
            ? AiToken::query()->where('token_hash', hash('sha256', $raw))->whereNull('revoked_at')->first()
            : null;
        if (! $token) {
            return response()->json(['message' => 'Jeton absent, invalide ou révoqué.'], 401);
        }
        if (! AiSettings::all()['enabled']) {
            return response()->json(['message' => 'Saisie assistée désactivée.'], 403);
        }
        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }
        $request->attributes->set('ai_token', $token);

        return $next($request);
    }
}
