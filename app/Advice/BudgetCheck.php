<?php

namespace App\Advice;

use App\Merchant\PriceSearch;
use App\Models\Category;

/**
 * Budget d'une suggestion (décision 0085) : un plafond en CHF, vérifié bouteille par bouteille sur un prix trouvé chez un
 * marchand ; sans plafond, simple relevé. Sans prix vérifié, une bouteille n'est jamais présentée comme respectant le budget.
 */
final class BudgetCheck
{
    /** Bouteilles vérifiées au plus : une recherche chacune, sans appel à l'IA. */
    public const MAX = 5;

    /** Un échantillon ou une demi-bouteille ne répond pas à un budget donné pour une bouteille. */
    private const MIN_CL = 50;

    /** Temps total, pour que la réponse arrive. */
    private const SECONDS = 25;

    public function __construct(private PriceSearch $prices) {}

    /**
     * @param  list<string>  $names
     * @return array{within: list<array<string, mixed>>, over: list<array<string, mixed>>, unverified: list<array{name: string, why: string}>, message: ?string}
     */
    public function check(array $names, ?float $budget, ?Category $type = null): array
    {
        $end = microtime(true) + self::SECONDS;
        $within = $over = $unverified = [];
        foreach (array_slice(array_values(array_unique($names)), 0, self::MAX) as $name) {
            $left = (int) floor($end - microtime(true));
            if ($left < 2) {
                $unverified[] = ['name' => $name, 'why' => 'pas eu le temps de vérifier son prix'];

                continue;
            }
            $found = $this->prices->find($name, $type?->name, null, null, 3, min(6, $left));
            if (! $found['searched']) {
                $unverified[] = ['name' => $name, 'why' => rtrim((string) $found['message'], '.')];

                continue;
            }
            $offers = array_map(self::payable(...), array_values(array_filter($found['offers'], fn (array $o) => $o['comparable'] && $o['volume_cl'] !== null && $o['volume_cl'] >= self::MIN_CL)));
            if ($offers === []) {
                $unverified[] = ['name' => $name, 'why' => match (true) {
                    $found['offers'] === [] => 'aucun prix en francs suisses trouvé',
                    array_filter(array_column($found['offers'], 'doubt')) !== [] => 'plusieurs éditions possibles sous ce nom',
                    default => 'épuisée, ou format inconnu ou trop petit',
                }];

                continue;
            }
            usort($offers, fn (array $a, array $b) => $a['payable_chf'] <=> $b['payable_chf']);
            $row = ['name' => $name, 'offer' => $offers[0]];
            $budget === null || $offers[0]['payable_chf'] <= $budget ? $within[] = $row : $over[] = $row;
        }

        return ['within' => $within, 'over' => $over, 'unverified' => $unverified, 'message' => self::explain($within, $over, $unverified, $budget)];
    }

    /** Montant réellement demandé pour ce format, livraison comprise quand la page la donne ; le prix pour 70 cl reste à part. */
    private static function payable(array $offer): array
    {
        return $offer + ['payable_chf' => round($offer['amount_chf'] + ($offer['delivery_chf'] ?? 0.0), 2), 'per_70cl' => PriceEvidence::per70($offer['amount_chf'], $offer['volume_cl'])];
    }

    private static function explain(array $within, array $over, array $unverified, ?float $budget): ?string
    {
        if ($budget === null) {
            return $within === [] ? 'Aucun prix en francs suisses trouvé pour ces bouteilles.' : null;
        }
        $parts = array_filter([
            $over === [] ? null : count($over).' au-dessus du budget',
            $unverified === [] ? null : count($unverified).' sans prix vérifiable',
        ]);
        $limit = PriceEvidence::chf($budget).' CHF';
        if ($within === []) {
            return "Aucune bouteille dont le prix vérifié respecte {$limit}".($parts === [] ? '.' : ' ('.implode(', ', $parts).').');
        }

        return $parts === [] ? null : 'Écartées : '.implode(', ', $parts).'.';
    }
}
