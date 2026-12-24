<?php

namespace App\Ai;

use App\Models\AiJob;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Tâche planifiée Claude Code (anciennement « routine ») du compte de Lionel, déclenchée par
 * son point d'entrée /fire (research preview, en-tête experimental-cc-routine-2026-04-01).
 * Le texte envoyé se limite aux identifiants des demandes : la tâche lit la fiche et la photo
 * par l'API à jeton de l'application et ne peut que déposer des propositions.
 *
 * Coût : consomme le quota de l'abonnement, sans facture tant que les crédits d'usage
 * (« usage credits ») restent désactivés sur le compte claude.ai — condition vérifiée par
 * Lionel avant activation. Estimé à 0 CHF ; toute facture réelle se saisit en coût réel.
 */
final class ClaudeTaskProvider implements AiProvider
{
    public const BETA = 'experimental-cc-routine-2026-04-01';

    public function name(): string
    {
        return 'tache_claude';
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
            throw new RuntimeException($reason);
        }
        $response = Http::timeout(20)
            ->withToken((string) config('entretemps.ai.task_fire_token'))
            ->withHeaders(['anthropic-beta' => self::BETA, 'anthropic-version' => '2023-06-01'])
            ->post((string) config('entretemps.ai.task_fire_url'), [
                'text' => 'demandes: '.implode(',', array_map(fn (AiJob $j) => $j->uuid, $jobs)),
            ]);
        if (! $response->successful()) {
            throw new RuntimeException('Tâche Claude : envoi refusé (HTTP '.$response->status().').');
        }
    }
}
