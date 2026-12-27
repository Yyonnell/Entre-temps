<?php

namespace App\Advice;

use App\Models\PurchaseIdea;

/**
 * Mon sommelier › Conseils d'achat › « Demander une suggestion » (mandat ergonomie du 27.12).
 *
 * Socle LOCAL, sans IA ni recherche externe : à partir des critères libres, de la catégorie et du budget,
 * propose des pistes tirées du profil de l'hôte (ce qu'il apprécie, ce qu'il apprécie moins), ses
 * références appréciées comme repères et les envies déjà notées qui correspondent. Aucune bouteille
 * extérieure n'est inventée ; une suggestion de références précises relèvera du moteur IA (lot 9E),
 * non activé.
 */
final class PurchaseSuggestion
{
    /** @param  array{request?: ?string, category?: ?string, budget_chf?: float|int|string|null}  $data */
    public static function suggest(array $data): array
    {
        $advice = TasteProfile::forAdvice($data['category'] ?? null);
        $p = $advice['profile'];
        $budget = isset($data['budget_chf']) ? (float) $data['budget_chf'] : null;

        $seek = [];
        $avoid = [];
        foreach ($p['axes'] as $a) {
            if ($a['trend'] === 'plutôt marqué') {
                $seek[] = "{$a['label']} présent (".self::mean($a['liked_mean']).' dans vos appréciées)';
            } elseif ($a['trend'] === 'plutôt discret') {
                $avoid[] = "{$a['label']} marqué (".self::mean($a['disliked_mean']).' dans vos moins appréciées)';
            }
        }
        foreach ($p['families'] as $f) {
            if ($f['tendency'] === 'appréciée') {
                $seek[] = "famille {$f['label']} (".implode(', ', array_slice($f['liked'], 0, 3)).')';
            } elseif ($f['tendency'] === 'moins appréciée') {
                $avoid[] = "famille {$f['label']} (".implode(', ', array_slice($f['disliked'], 0, 3)).')';
            }
        }
        foreach ($p['signals'] ?? [] as $s) {
            if ($s['trend']) {
                ${$s['side'] === 'liked' ? 'seek' : 'avoid'}[] = "{$s['label']} ({$s['count']} bouteille(s))";
            }
        }

        $wishes = PurchaseIdea::query()->where('status', 'envie')->latest('updated_at')->limit(50)->get()
            ->filter(function (PurchaseIdea $i) use ($data, $budget) {
                $c = $i->criteria ?? [];
                if (($data['category'] ?? null) && ($c['category'] ?? null) && $c['category'] !== $data['category']) {
                    return false;
                }

                return $budget === null || ! isset($c['price_chf']) || (float) $c['price_chf'] <= $budget;
            })
            ->take(5)
            ->map(fn (PurchaseIdea $i) => ['id' => $i->uuid, 'name' => $i->name, 'price_chf' => isset($i->criteria['price_chf']) ? (float) $i->criteria['price_chf'] : null])
            ->values()->all();

        return [
            'request' => trim((string) ($data['request'] ?? '')),
            'budget_chf' => $budget,
            'scope' => $advice['scope'],
            'basis_note' => $advice['note'],
            'confidence' => $p['confidence'],
            'seek' => array_values(array_slice($seek, 0, 6)),
            'avoid' => array_values(array_slice($avoid, 0, 6)),
            'references' => array_map(fn ($e) => ['id' => $e['id'], 'name' => $e['name'], 'score' => $e['score']], array_slice($p['liked'], 0, 3)),
            'wishes' => $wishes,
            'limits' => 'Pistes calculées à partir de vos évaluations seulement : aucune bouteille extérieure, aucune offre ni aucun prix n’est inventé. '
                .'Le texte libre et le budget servent de repères ; des références précises demanderont le moteur IA, non activé.',
        ];
    }

    private static function mean(?float $v): string
    {
        return $v === null ? 'moyenne inconnue' : "{$v}/5";
    }
}
