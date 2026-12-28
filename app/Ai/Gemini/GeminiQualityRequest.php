<?php

namespace App\Ai\Gemini;

use App\Ai\AiPayload;
use App\Ai\Live\LiveText;
use App\Models\Bottle;
use App\Quality\QualityActions;

/**
 * Actions qualité par Gemini (décision 0065) : seuls les champs VIDES sont demandés, de mémoire du modèle et sans
 * source. Les propositions restent donc des estimations peu sûres, relues champ par champ. « Vérifier » exige des
 * sources, donc une recherche sur le web : elle n'est pas activée.
 */
final class GeminiQualityRequest
{
    public const SOURCE = 'Connaissance générale de l’IA, sans source (à vérifier)';

    private const TEXTS = ['character', 'description', 'nose', 'palate', 'finish'];

    private const IDENTITY = ['brand', 'producer', 'distillery', 'country', 'region', 'age_statement', 'abv'];

    /** @return list<string> champs vides que l'action peut proposer */
    public static function fields(string $kind, Bottle $bottle): array
    {
        $wanted = match ($kind) {
            QualityActions::COMPLETE => [...self::IDENTITY, ...self::TEXTS],
            QualityActions::IMPROVE => self::TEXTS,
            default => [],
        };

        return array_values(array_filter($wanted, fn (string $f) => in_array($bottle->getAttribute($f), [null, ''], true)));
    }

    /**
     * @param  list<string>  $fields
     * @return array<string, mixed>
     */
    public static function body(Bottle $bottle, array $fields): array
    {
        $card = array_filter(array_diff_key(AiPayload::bottle($bottle), ['uuid' => 1, 'barcode' => 1]), fn ($v) => $v !== null && $v !== '');

        return [
            'systemInstruction' => ['parts' => [['text' => "Tu complètes la fiche d'un spiritueux. Propose une valeur seulement pour les champs demandés et seulement si tu es raisonnablement certain qu'elle concerne exactement cette bouteille ; sinon omets le champ. Une bouteille inconnue ou fictive donne une liste vide. confidence entre 0 et 1.\n".LiveText::RULES]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => json_encode(['fiche' => $card, 'champs_demandes' => $fields], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]]]],
            'generationConfig' => [
                'maxOutputTokens' => GeminiLabelRequest::MAX_OUTPUT_TOKENS,
                'thinkingConfig' => ['thinkingLevel' => 'minimal'],
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => LiveText::object(['fields' => ['type' => 'array', 'items' => LiveText::object([
                    'field' => ['type' => 'string', 'enum' => $fields], 'value' => ['type' => 'string'], 'confidence' => ['type' => 'number'],
                ])]]),
            ],
        ];
    }
}
