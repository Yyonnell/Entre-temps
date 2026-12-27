<?php

namespace App\Ai\Gemini;

use App\Ai\AiPayload;
use App\Ai\Label\LabelRequest;
use App\Models\Bottle;

/**
 * Lecture d'étiquette pour Gemini (lot 9A) : mêmes consignes, même liste blanche de la fiche et
 * même schéma de sortie que pour Claude (LabelRequest), pour comparer les moteurs à l'identique.
 * La réponse est relue par LabelResponse, qui ne croit rien sur parole.
 */
final class GeminiLabelRequest
{
    /** Premier candidat : modèle léger, lecture d'image. Tarifs et disponibilité à revérifier à l'activation. */
    public const MODEL = 'gemini-3.1-flash-lite';

    /** Plafond de sortie (réponse visible) : borne le coût d'une demande. */
    public const MAX_OUTPUT_TOKENS = 2000;

    /** Borne prudente des jetons de réflexion, comptés en plus et facturés comme de la sortie. */
    public const THINKING_TOKENS_BOUND = 4000;

    /** @return array<string, mixed> */
    public static function body(Bottle $bottle, string $jpeg): array
    {
        $card = AiPayload::bottle($bottle);
        unset($card['uuid']);
        $card = array_filter($card, fn ($v) => $v !== null && $v !== '');

        return [
            'systemInstruction' => ['parts' => [['text' => LabelRequest::SYSTEM]]],
            'contents' => [[
                'role' => 'user',
                'parts' => [
                    ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode($jpeg)]],
                    ['text' => "Fiche actuelle (provisoire, peut être fausse ; l'étiquette prime) :\n"
                        .json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)],
                ],
            ]],
            'generationConfig' => [
                'maxOutputTokens' => self::MAX_OUTPUT_TOKENS,
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => LabelRequest::schema(),
            ],
        ];
    }
}
