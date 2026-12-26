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
    ) {}
}
