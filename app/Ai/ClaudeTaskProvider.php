<?php

namespace App\Ai;

use App\Models\AiJob;
use Illuminate\Support\Facades\Http;

/**
 * Tâche planifiée Claude Code (anciennement « routine ») du compte de Lionel, déclenchée par
 * son point d'entrée /fire (research preview, en-tête experimental-cc-routine-2026-04-01).
 * Le texte envoyé se limite aux identifiants des demandes : la tâche lit la fiche et la photo
 * par l'API à jeton de l'application et ne peut que déposer des propositions.
 *
 * VERROUILLÉ (revue ChatGPT 1/2, lot 2a) : indisponible quels que soient les identifiants
 * présents, tant que `entretemps.ai.task_unlocked` est faux. Cette valeur est figée dans
 * config/entretemps.php (ni .env, ni base, ni restauration) : seul un changement de code revu,
 * après validation explicite de Lionel des conditions d'usage et de l'absence de surcoût
 * (crédits d'usage désactivés), peut la lever. Aucun appel réel en 2a.
 */
final class ClaudeTaskProvider implements AiProvider
{
    public const BETA = 'experimental-cc-routine-2026-04-01';

    public const NAME = 'tache_claude';

    public function name(): string
    {
        return self::NAME;
    }

    public function billable(): bool
    {
        return false;
    }

    public function estimate(AiJob $job): float
    {
        return 0.0;
    }

    public function unavailableReason(): ?string
    {
        if (config('entretemps.ai.task_unlocked') !== true) {
            return 'Moteur « tâche Claude » verrouillé jusqu’à la validation de Lionel (conditions d’usage, absence de surcoût).';
        }
        $url = (string) config('entretemps.ai.task_fire_url');
        if ($url === '' || (string) config('entretemps.ai.task_fire_token') === '') {
            return 'Tâche Claude non configurée sur l’hébergement (AI_TASK_FIRE_URL et AI_TASK_FIRE_TOKEN).';
        }
        if (! preg_match('#^https://api\.anthropic\.com/v1/claude_code/routines/[A-Za-z0-9_]+/fire$#', $url)) {
            return 'Adresse de la tâche Claude invalide.';
        }

        return null;
    }

    public function dispatch(array $jobs): void
    {
        if ($reason = $this->unavailableReason()) {
            throw new DispatchRefused($reason);
        }
        // Délai dépassé ou connexion coupée : erreur incertaine (l'appel a pu être pris en compte).
        $response = Http::timeout(20)
            ->withToken((string) config('entretemps.ai.task_fire_token'))
            ->withHeaders(['anthropic-beta' => self::BETA, 'anthropic-version' => '2023-06-01'])
            ->post((string) config('entretemps.ai.task_fire_url'), [
                'text' => 'demandes: '.implode(',', array_map(fn (AiJob $j) => $j->uuid, $jobs)),
            ]);
        // 5xx (et 408) : le service a pu accepter l'appel avant d'échouer. Erreur incertaine, jamais
        // un refus certain : la réservation de coût reste engagée, sans nouvel essai automatique.
        if ($response->serverError() || $response->status() === 408) {
            throw new \RuntimeException('Tâche Claude : réponse HTTP '.$response->status().', prise en compte inconnue.');
        }
        if (! $response->successful()) {
            throw new DispatchRefused('Tâche Claude : envoi refusé (HTTP '.$response->status().').');
        }
    }
}
