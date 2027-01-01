<?php

namespace App\Ai;

/**
 * Usages de l'IA (CDC v0.17 §7, mandat du 26.12, point 8), chacun avec un plafond mensuel
 * facultatif en plus du plafond global. Les demandes en file relèvent de l'enrichissement des fiches ; Mon sommelier
 * et les conseils aux invités passent par des appels directs (décision 0065).
 */
final class AiUsage
{
    public const ENRICHMENT = 'enrichissement';

    public const SOMMELIER = 'sommelier';

    public const GUESTS = 'invites';

    /** Types d'appels directs (décision 0065), sans file : seul le registre des coûts en garde une trace. */
    public const GUEST_ADVICE = 'conseil_invite';

    /** Même conseil, demandé sur la carte par un hôte qui a ouvert l'IA : ses quotas à lui, pas ceux des invités (0081). */
    public const HOST_ADVICE = 'conseil_hote';

    public const OFFER = 'avis_offre';

    public const ROUTE = 'parcours';

    public const PROFILE = 'lecture_profil';

    /** Analyse du profil d'un invité, à sa demande (décision 0096). */
    public const GUEST_PROFILE = 'profil_invite';

    /** Noms des appels directs, pour les derniers appels de Paramètres › IA. */
    public const KINDS = [
        self::GUEST_ADVICE => 'Demander au sommelier (invité)',
        self::HOST_ADVICE => 'Demander au sommelier',
        self::OFFER => 'Avis sur une envie',
        self::ROUTE => 'Composition d’une dégustation',
        self::PROFILE => 'Analyse du profil',
        self::GUEST_PROFILE => 'Analyse du profil (invité)',
        self::IDENTIFY => 'Identification d’une offre',
        self::CAPTURE => 'Lecture d’une capture',
        self::SUGGEST => 'Suggestion d’achat',
        self::LABELS_READ => 'Lecture des étiquettes',
        self::WEB_READ => 'Lecture de pages sur une bouteille',
        self::OFFER_WEB => 'Recherche sur une offre',
    ];

    /** Offre et suggestions (décision 0071). */
    public const IDENTIFY = 'identification_offre';

    public const CAPTURE = 'capture_offre';

    public const SUGGEST = 'suggestion_achat';

    /** Ajout d'une bouteille par photo (décision 0078) : enrichissement des fiches, en un appel direct. */
    public const LABELS_READ = 'lecture_etiquettes';

    /** Pages trouvées sur Internet (décision 0079). */
    public const WEB_READ = 'lecture_pages';

    /** Pages lues pour juger une offre (décision 0085). */
    public const OFFER_WEB = 'lecture_pages_offre';

    public const LABELS = [
        self::ENRICHMENT => 'Enrichissement des fiches',
        self::SOMMELIER => 'Mon sommelier',
        self::GUESTS => 'Conseils et profils invités',
    ];

    /** Réglage du plafond propre à un usage (null : seul le plafond global s'applique). */
    public static function settingKey(string $usage): string
    {
        return 'cap_'.$usage.'_chf';
    }

    /** Conseil demandé sur la carte : au titre de l'hôte s'il a ouvert l'IA pour lui, sinon des invités. */
    public static function cardAdvice(): string
    {
        return TrialScope::allows() ? self::HOST_ADVICE : self::GUEST_ADVICE;
    }

    /** Analyse du profil demandée depuis Mon carnet : au même titre que le conseil. */
    public static function cardProfile(): string
    {
        return TrialScope::allows() ? self::PROFILE : self::GUEST_PROFILE;
    }

    /** Usage d'un type de demande. Un type inconnu compte comme de l'enrichissement : jamais hors plafond. */
    public static function forKind(string $kind): string
    {
        return match ($kind) {
            self::GUEST_ADVICE, self::GUEST_PROFILE => self::GUESTS,
            self::HOST_ADVICE, self::OFFER, self::ROUTE, self::PROFILE, self::IDENTIFY, self::CAPTURE, self::SUGGEST, self::OFFER_WEB => self::SOMMELIER,
            default => self::ENRICHMENT,
        };
    }
}
