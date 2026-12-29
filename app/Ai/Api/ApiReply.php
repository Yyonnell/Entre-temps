<?php

namespace App\Ai\Api;

/** Réponse de l'API Messages réduite à ce que l'application lit (jamais stockée telle quelle). */
final class ApiReply
{
    public function __construct(
        public readonly ?string $stopReason,
        public readonly ?string $text,
        public readonly string $model,
        public readonly int $inputTokens,
        public readonly int $outputTokens,
        /** Relevé de jetons vérifié, complet et cohérent : seule condition pour abaisser une réservation (décision 0080). Jamais supposé. */
        public readonly bool $usageComplete = false,
    ) {}
}
