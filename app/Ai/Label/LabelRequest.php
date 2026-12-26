<?php

namespace App\Ai\Label;

use App\Ai\AiPayload;
use App\Models\Bottle;

/**
 * Demande de lecture d'étiquette (décision 0030) : une photo, la fiche telle qu'un moteur peut la
 * lire (AiPayload, liste blanche) et un schéma de sortie strict. Aucune description, note de
 * dégustation ni prix n'est demandé : seulement ce qu'une étiquette peut montrer.
 */
final class LabelRequest
{
    public const MODEL = 'claude-opus-5-5';

    /** Repli serveur en cas de refus de politique (facturé au tarif du modèle de repli). */
    public const FALLBACK_MODEL = 'claude-opus-4-8';

    public const FALLBACK_BETA = 'server-side-fallback-2026-07-01';

    /** Plafond de sortie : borne le coût d'une demande (réflexion comprise). */
    public const MAX_TOKENS = 4000;

    /** Lecture d'étiquette : tâche d'extraction courte. */
    public const EFFORT = 'low';

    /** Côté long maximal de la photo envoyée (au-delà, l'API la réduit de toute façon). */
    public const PHOTO_SIDE = 1568;

    /** Champs qu'une étiquette peut renseigner (sous-ensemble de AiPayload::PROPOSABLE). */
    public const FIELDS = [
        'name', 'brand', 'expression', 'producer', 'distillery', 'bottler', 'country', 'region',
        'age_statement', 'age_years', 'vintage', 'bottled_year', 'edition', 'batch', 'cask', 'abv', 'volume_ml',
    ];

    public const SYSTEM = <<<'TXT'
Tu lis l'étiquette d'une bouteille de spiritueux photographiée par son propriétaire, pour préremplir
une fiche qu'il relira champ par champ. Règles :
- Ne propose que ce que l'étiquette montre, ou ce qui s'en déduit sans doute raisonnable ; dans ce
  dernier cas, seen_on_label = false. N'invente rien, ne complète pas de mémoire.
- Un champ illisible, masqué ou absent est omis.
- Valeurs en français quand elles se traduisent (pays, région), sinon telles qu'écrites.
- abv : degré d'alcool en % vol. (ex. « 46 ») ; volume_ml : contenance en ml (ex. « 700 ») ;
  age_years, vintage, bottled_year : nombres entiers.
- confidence entre 0 et 1 : ta certitude que la valeur est exacte.
- Si la photo ne montre pas d'étiquette lisible, readable = false et fields vide.
TXT;

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'readable' => ['type' => 'boolean'],
                'note' => ['type' => 'string', 'description' => 'Remarque courte (étiquette partiellement masquée, reflet…), ou chaîne vide.'],
                'fields' => [
                    'type' => 'array',
                    'items' => [
                        'type' => 'object',
                        'properties' => [
                            'field' => ['type' => 'string', 'enum' => self::FIELDS],
                            'value' => ['type' => 'string'],
                            'confidence' => ['type' => 'number'],
                            'seen_on_label' => ['type' => 'boolean'],
                        ],
                        'required' => ['field', 'value', 'confidence', 'seen_on_label'],
                        'additionalProperties' => false,
                    ],
                ],
            ],
            'required' => ['readable', 'note', 'fields'],
            'additionalProperties' => false,
        ];
    }

    /**
     * Paramètres nommés de $client->beta->messages->create() (SDK PHP officiel).
     *
     * @param  string  $jpeg  octets JPEG de la photo, déjà réduite (PHOTO_SIDE)
     * @return array<string, mixed>
     */
    public static function params(Bottle $bottle, string $jpeg): array
    {
        $card = AiPayload::bottle($bottle);
        unset($card['uuid']);
        $card = array_filter($card, fn ($v) => $v !== null && $v !== '');

        return [
            'model' => self::MODEL,
            'maxTokens' => self::MAX_TOKENS,
            'system' => self::SYSTEM,
            'messages' => [[
                'role' => 'user',
                'content' => [
                    ['type' => 'image', 'source' => ['type' => 'base64', 'mediaType' => 'image/jpeg', 'data' => base64_encode($jpeg)]],
                    ['type' => 'text', 'text' => "Fiche actuelle (provisoire, peut être fausse ; l'étiquette prime) :\n"
                        .json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)],
                ],
            ]],
            'outputConfig' => [
                'effort' => self::EFFORT,
                'format' => ['type' => 'json_schema', 'schema' => self::schema()],
            ],
            'fallbacks' => [['model' => self::FALLBACK_MODEL]],
            'betas' => [self::FALLBACK_BETA],
        ];
    }
}
