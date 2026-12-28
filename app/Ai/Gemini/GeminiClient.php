<?php

namespace App\Ai\Gemini;

use App\Ai\Api\ApiReply;

/**
 * Accès à l'API Gemini de Google (lot 9A, décision 0046). Interface séparée pour que les tests
 * n'appellent jamais le réseau : seule HttpGeminiClient parle à l'API, et seulement si le moteur
 * est déverrouillé (GeminiApiProvider).
 *
 * Erreurs : DispatchRefused = refus certain (rien n'a été traité ni facturé) ; toute autre
 * exception = issue incertaine (la réservation de coût reste engagée).
 */
interface GeminiClient
{
    /** @param  array<string, mixed>  $body  corps JSON de models/{model}:generateContent */
    public function generate(string $model, array $body, int $timeout = 90): ApiReply;
}
