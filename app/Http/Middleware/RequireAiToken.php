<?php

namespace App\Http\Middleware;

use App\Ai\AiSettings;
use App\Ai\ClaudeTaskProvider;
use App\Models\AiToken;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * API de la tâche IA (décision 0017) : jeton porteur à portée « propositions » seulement,
 * comparé par empreinte, révocable. Saisie assistée désactivée, autre moteur choisi ou moteur
 * verrouillé = 403. Placé APRÈS serialize.writes : pour une écriture, ces contrôles se font sous
 * le verrou des écritures, donc après toute révocation, désactivation ou restauration en cours.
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
        $settings = AiSettings::all();
        if (! $settings['enabled']) {
            return response()->json(['message' => 'Saisie assistée désactivée.'], 403);
        }
        // Seul le moteur externe choisi et déverrouillé lit ou écrit ici (jamais le simulé).
        if ($settings['provider'] !== ClaudeTaskProvider::NAME || app(ClaudeTaskProvider::class)->unavailableReason() !== null) {
            return response()->json(['message' => 'Moteur externe non autorisé.'], 403);
        }
        if (! $token->last_used_at || $token->last_used_at->lt(now()->subMinute())) {
            $token->forceFill(['last_used_at' => now()])->save();
        }
        $request->attributes->set('ai_token', $token);

        return $next($request);
    }
}
