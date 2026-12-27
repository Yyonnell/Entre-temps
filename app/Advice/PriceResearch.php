<?php

namespace App\Advice;

use App\Models\PurchaseIdea;
use Carbon\CarbonImmutable;

/**
 * Recherche de prix suisses (lot 9E, décision 0052), préparée seulement : le moteur est simulé et ne propose
 * aucun prix. La charge utile qu'un moteur réel recevrait est minimale (nom, catégorie, format) : ni note,
 * ni lien personnel, ni évaluation, ni historique. Toute réponse de moteur est traitée comme une donnée non
 * fiable : seuls les relevés complets, sourcés (lien https), datés, récents et en CHF sont gardés, comme
 * propositions à accepter une par une ; jamais enregistrés automatiquement.
 */
final class PriceResearch
{
    public const SOURCE = 'Moteur simulé (aucune recherche web, aucun prix proposé)';

    /** @return array<string, mixed> */
    public static function payload(PurchaseIdea $idea): array
    {
        return array_filter([
            'name' => $idea->name,
            'category' => $idea->criteria['category'] ?? null,
            'country' => 'CH',
            'currency' => 'CHF',
        ], fn ($v) => $v !== null);
    }

    /** @return list<array<string, mixed>> */
    public static function simulate(array $payload): array
    {
        return [];
    }

    /**
     * @param  mixed  $output  réponse brute d'un moteur
     * @return list<array<string, mixed>>
     */
    public static function validate(mixed $output, ?CarbonImmutable $today = null): array
    {
        $today ??= CarbonImmutable::today();
        $kept = [];
        foreach (is_array($output) ? array_slice($output, 0, 10) : [] as $o) {
            if (! is_array($o) || ($o['currency'] ?? 'CHF') !== 'CHF') {
                continue;
            }
            $amount = $o['amount_chf'] ?? null;
            $url = is_string($o['source_url'] ?? null) ? $o['source_url'] : '';
            $merchant = trim(strip_tags((string) ($o['merchant'] ?? '')));
            try {
                $date = CarbonImmutable::parse((string) ($o['observed_on'] ?? ''));
            } catch (\Throwable) {
                continue;
            }
            if (! is_numeric($amount) || $amount <= 0 || $amount > 100000 || $merchant === ''
                || ! preg_match('#^https://[^\s<>"]+$#', $url) || mb_strlen($url) > 500
                || $date->isAfter($today) || $date->diffInDays($today) > PriceEvidence::FRESH_DAYS) {
                continue;
            }
            $volume = $o['volume_cl'] ?? null;
            $kept[] = [
                'amount_chf' => round((float) $amount, 2),
                'volume_cl' => is_int($volume) && $volume >= 3 && $volume <= 500 ? $volume : null,
                'merchant' => mb_substr($merchant, 0, 120),
                'source_url' => $url,
                'observed_on' => $date->toDateString(),
                'origin' => 'engine',
            ];
        }

        return $kept;
    }
}
