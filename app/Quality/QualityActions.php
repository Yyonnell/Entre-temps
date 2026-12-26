<?php

namespace App\Quality;

/**
 * Actions qualité du lot 6g (CDC v0.17, §4.2) : compléter, vérifier, améliorer. Chacune devient une
 * demande à l'IA, individuelle ou groupée, préparée avec une estimation du coût et validée par
 * Lionel ; l'envoi reste un geste séparé et le moteur réel reste verrouillé (décision 0037).
 */
final class QualityActions
{
    public const COMPLETE = 'completer';

    public const VERIFY = 'verifier';

    public const IMPROVE = 'ameliorer';

    public const KINDS = [self::COMPLETE, self::VERIFY, self::IMPROVE];

    public const LABELS = [
        self::COMPLETE => 'Compléter',
        self::VERIFY => 'Vérifier',
        self::IMPROVE => 'Améliorer',
    ];

    public const HINTS = [
        self::COMPLETE => 'Champs manquants : identité, description, profil.',
        self::VERIFY => 'Recouper une donnée incertaine ou non sourcée.',
        self::IMPROVE => 'Descriptif, histoire et profil, sans rien inventer.',
    ];

    /** Alerte du contrôle → action conseillée. Les visuels relèvent de l'harmonisation, pas de ces actions. */
    private const BY_ISSUE = [
        'identity_missing' => self::COMPLETE,
        'description_missing' => self::COMPLETE,
        'profile_missing' => self::COMPLETE,
        'uncertain' => self::VERIFY,
        'no_source' => self::VERIFY,
        'story_unvalidated' => self::IMPROVE,
    ];

    /**
     * Actions conseillées pour une liste d'alertes, dans l'ordre compléter, vérifier, améliorer.
     *
     * @param  list<string>  $codes
     * @return list<string>
     */
    public static function suggested(array $codes): array
    {
        $wanted = array_unique(array_values(array_intersect_key(self::BY_ISSUE, array_flip($codes))));

        return array_values(array_filter(self::KINDS, fn (string $k) => in_array($k, $wanted, true)));
    }
}
