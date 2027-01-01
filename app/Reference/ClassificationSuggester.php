<?php

namespace App\Reference;

use App\Models\Bottle;
use App\Models\Category;
use App\Models\Tag;
use App\Models\TagSynonym;

/**
 * Propositions de classement pour une fiche (lot 9B). Tant que l'IA réelle est fermée, elles viennent d'un
 * moteur SIMULÉ déterministe : notions du référentiel ou du petit vocabulaire ci-dessous reconnues dans le
 * nom, l'expression ou la description. Chaque proposition passe par ReferenceMatcher ; rien n'est appliqué
 * sans geste explicite de l'hôte.
 */
final class ClassificationSuggester
{
    public const SOURCE = 'Moteur simulé (aucune IA, propositions déterministes)';

    /** Notions de démonstration, pour éprouver réutilisation, association et création. */
    private const VOCABULARY = ['tourbé', 'fumé', 'gourmand', 'sucré', 'vanillé', 'épicé', 'agrumes'];

    /** Classifications de démonstration (sous-catégories), jamais proposées comme mots-clés. */
    private const CLASSIFICATIONS = ['single malt', 'agricole'];

    /** Spiritueux reconnus sans ambiguïté, absents du référentiel de départ : proposés comme type nouveau, jamais créés seuls. */
    private const SPIRITS = ['Pisco', 'Aquavit', 'Absinthe', 'Grappa', 'Baijiu', 'Soju', 'Cachaça', 'Brandy'];

    /** @return array{source: string, types: list<array<string, mixed>>, subcategories: list<array<string, mixed>>, tags: list<array<string, mixed>>} */
    public static function suggest(Bottle $bottle): array
    {
        $type = $bottle->category;
        $text = ' '.ReferenceMatcher::normalize(implode(' ', array_filter([$bottle->name, $bottle->expression, $bottle->description, $bottle->character]))).' ';
        $has = fn (string $label) => ($n = ReferenceMatcher::normalize($label)) !== '' && str_contains($text, " {$n} ");

        // Type de spiritueux : proposé seulement s'il diffère de celui de la fiche et qu'un seul est reconnu.
        $types = [];
        $roots = Category::query()->whereNull('parent_id')->orderBy('sort_order')->pluck('name');
        // Tous les types reconnus comptent, celui de la fiche compris : deux types dans le texte = rien d'unique.
        $recognized = $roots->filter(fn ($name) => $has($name))->values();
        $other = $recognized->filter(fn ($name) => ReferenceMatcher::normalize($name) !== ReferenceMatcher::normalize((string) $type?->name))->values();
        if ($recognized->count() === 1 && $other->count() === 1) {
            $types[] = ReferenceMatcher::type($other[0]) + ['reason' => "« {$other[0]} » figure dans la fiche"];
        } elseif ($recognized->count() > 1 && $other->isNotEmpty()) {
            $types[] = ['status' => 'uncertain', 'label' => $other->implode(', '), 'match' => null,
                'candidates' => $recognized->map(fn ($n) => ['name' => $n])->all(), 'reason' => 'Plusieurs types de spiritueux cités : aucun n’est proposé'];
        }
        if ($bottle->draft_source !== null && $recognized->isEmpty()) {
            $new = array_values(array_filter(self::SPIRITS, $has));
            $m = count($new) === 1 ? ReferenceMatcher::type($new[0]) : null;
            if ($m !== null && in_array($m['status'], ['exact', 'new'], true)) {
                $types[] = $m + ['reason' => "« {$new[0]} » figure dans la fiche",
                    'justification' => "« {$new[0]} » figure dans la fiche et ne correspond à aucun type d’alcool du référentiel."];
            }
        }
        $rootNorms = $roots->map(fn ($n) => ReferenceMatcher::normalize($n))->all();

        $subs = [];
        if ($type) {
            foreach (Category::query()->whereNotNull('parent_id')->orderBy('sort_order')->pluck('name')->merge(self::CLASSIFICATIONS) as $name) {
                if (in_array(ReferenceMatcher::normalize($name), $rootNorms, true)) {
                    continue;
                }
                if ($has($name) && ReferenceMatcher::normalize($name) !== ReferenceMatcher::normalize($type->name)) {
                    $m = ReferenceMatcher::subcategory($name, $type);
                    $subs[ReferenceMatcher::normalize($name)] = $m + ['reason' => "« {$name} » figure dans la fiche",
                        'justification' => "« {$name} » figure dans la fiche et manque aux sous-catégories de « {$type->name} »."];
                }
            }
        }
        $already = $bottle->tags()->pluck('tags.id')->all();
        $tags = [];
        $labels = Tag::query()->pluck('label')->merge(TagSynonym::query()->pluck('term'))->merge(self::VOCABULARY);
        foreach ($labels as $label) {
            $key = ReferenceMatcher::normalize($label);
            if (isset($tags[$key]) || ! $has($label)) {
                continue;
            }
            $m = ReferenceMatcher::tag($label);
            if ($m['match'] && in_array($m['match']['id'], $already, true)) {
                continue;
            }
            $tags[$key] = $m + ['reason' => "« {$label} » figure dans la fiche", 'justification' => "« {$label} » figure dans la fiche et n’a pas d’équivalent parmi les mots-clés."];
        }

        return ['source' => self::SOURCE, 'types' => $types, 'subcategories' => array_values($subs), 'tags' => array_values(array_slice($tags, 0, 8))];
    }
}
