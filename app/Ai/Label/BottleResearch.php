<?php

namespace App\Ai\Label;

use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Ai\Live\LiveText;
use App\Merchant\OfferUnreadable;
use App\Merchant\PageText;
use App\Merchant\WebSearch;
use App\Support\DuplicateFinder;

/**
 * Suite de la lecture des photos (décision 0079) : la bouteille identifiée est cherchée sur plusieurs sites, trois pages au
 * plus sont lues par l'application, puis UN appel en tire les faits écrits. Chaque valeur est retrouvée dans la page citée,
 * sinon écartée. Rien n'est écrit dans la collection.
 */
final class BottleResearch
{
    public const PAGES = 3;

    /** Temps donné à la lecture des pages : au-delà, celles déjà lues suffisent. */
    public const SECONDS = 15;

    public function __construct(private LiveEngine $engine, private WebSearch $search, private PageText $pages) {}

    /**
     * @param  array<string, scalar>  $known  valeurs déjà lues sur les étiquettes ou saisies, pour reconnaître l'édition
     * @return array{fields: list<array<string, mixed>>, story: ?array<string, mixed>, sources: list<array{url: string, site: string}>, message: ?string}
     */
    public function complete(string $name, ?string $type, array $known): array
    {
        $empty = ['fields' => [], 'story' => null, 'sources' => [], 'message' => null];
        $state = $this->engine->state(AiUsage::ENRICHMENT);
        if (! $state->available()) {
            return ['message' => $state->message] + $empty;
        }
        try {
            $pages = $this->read($this->search->links($name, $type), $name, $known);
        } catch (OfferUnreadable $e) {
            return ['message' => $e->getMessage()] + $empty;
        }
        if ($pages === []) {
            // Rien de lisible : aucun appel facturé.
            return ['message' => 'Aucun site lisible ne parle de cette bouteille. La fiche garde ce qui vient des photos.'] + $empty;
        }
        $reply = $this->engine->ask(AiUsage::WEB_READ, self::SYSTEM."\n".LiveText::RULES, [
            'bouteille' => ['nom' => $name, 'type' => $type] + $known,
            'pages' => array_map(fn ($p, $i) => ['source' => $i + 1, 'site' => $p['site'], 'texte' => $p['text']], $pages, array_keys($pages)),
        ], self::schema(), maxOutput: 3000);
        if ($reply->data === null) {
            return ['message' => $reply->why] + $empty;
        }
        $fields = self::fields(is_array($reply->data['fields'] ?? null) ? $reply->data['fields'] : [], $pages, array_keys($known));
        $story = self::story(is_array($reply->data['histoire'] ?? null) ? $reply->data['histoire'] : [], $pages);
        $used = array_unique(array_filter([...array_column($fields, 'url'), $story['url'] ?? null]));

        return ['fields' => $fields, 'story' => $story,
            'sources' => array_values(array_map(fn ($p) => ['url' => $p['url'], 'site' => $p['site']], array_filter($pages, fn ($p) => in_array($p['url'], $used, true)))),
            'message' => $fields === [] && $story === null ? 'Les sites lus n’ajoutent rien de sûr sur cette bouteille.' : null];
    }

    /**
     * @param  list<string>  $links
     * @param  array<string, scalar>  $known
     * @return list<array{url: string, site: string, text: string}>
     */
    private function read(array $links, string $name, array $known): array
    {
        $end = microtime(true) + self::SECONDS;
        $pages = [];
        foreach ($links as $url) {
            if (count($pages) >= self::PAGES || microtime(true) > $end) {
                break;
            }
            try {
                $page = $this->pages->read($url);
            } catch (OfferUnreadable) {
                continue; // site qui refuse la lecture, ou page illisible : respecté, on passe au suivant
            }
            if (self::about($name, $page['text'], is_numeric($known['abv'] ?? null) ? (float) $known['abv'] : null)) {
                $pages[] = $page;
            }
        }

        return $pages;
    }

    /** Mots que les sites écrivent autrement ou omettent : leur absence ne dit rien de l'édition. */
    private const FILLERS = ['ans', 'year', 'years', 'old', 'the', 'and', 'les', 'des', 'rhum', 'rum', 'ron', 'whisky', 'whiskey', 'gin', 'cognac', 'armagnac', 'calvados', 'vodka', 'tequila', 'mezcal'];

    /**
     * La page doit porter tous les mots distinctifs du nom (« Brut », « Tokaj », « 12 »…) et, si elle donne des degrés, celui de
     * la bouteille : la page d'une édition voisine n'est pas une source.
     */
    public static function about(string $name, string $text, ?float $abv = null): bool
    {
        if ($abv !== null && preg_match_all('/(?<![\d.,])(\d{2}(?:[.,]\d{1,2})?)\s*%/u', $text, $m)
            && ! in_array($abv, array_map(fn ($v) => (float) str_replace(',', '.', $v), $m[1]), true)) {
            return false;
        }
        $all = array_unique(array_filter(explode(' ', DuplicateFinder::normalize($name)), fn ($w) => strlen($w) >= 3 || ctype_digit($w)));
        $words = array_diff($all, self::FILLERS) ?: $all;
        $hay = ' '.DuplicateFinder::normalize($text).' ';
        $found = count(array_filter($words, fn ($w) => str_contains($hay, ' '.$w.' ')));

        return $words !== [] && $found === count($words);
    }

    /**
     * @param  list<mixed>  $list
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @param  list<string>  $known
     * @return list<array<string, mixed>>
     */
    private static function fields(array $list, array $pages, array $known): array
    {
        $kept = $from = [];
        foreach ($list as $f) {
            $page = is_array($f) && is_int($f['source'] ?? null) ? ($pages[$f['source'] - 1] ?? null) : null;
            $field = is_array($f) ? ($f['field'] ?? null) : null;
            if ($page === null || ! is_string($field) || ! is_string($f['value'] ?? null) || isset($from[$field]) || $field === 'name' || in_array($field, $known, true)) {
                continue;
            }
            // Un texte (nez, bouche, présentation) est repris mot pour mot de la page, jamais résumé (décision 0078).
            if (in_array($field, BottleReading::TEXTS, true)) {
                $f['value'] = BottleReading::excerpt($f['passage'] ?? null, $page['text']);
                if ($f['value'] === null) {
                    continue;
                }
            }
            $from[$field] = $page;
            $kept[] = ['field' => $field, 'value' => LiveText::clean($f['value'], 1000) ?? '', 'confidence' => $f['confidence'] ?? null, 'seen_on_label' => true];
        }
        $out = [];
        foreach (LabelResponse::parse((string) json_encode(['readable' => true, 'fields' => $kept]), null, BottleReading::FIELDS)['items'] as $i) {
            $page = $from[$i['field']];
            if (! in_array($i['field'], BottleReading::TEXTS, true) && ! BottleReading::written($i['field'], (string) $i['value'], $page['text'])) {
                continue;
            }
            $out[] = ['field' => $i['field'], 'value' => BottleReading::fit($i['field'], $i['value']), 'origin' => BottleReading::PAGE, 'confidence' => $i['confidence'], 'url' => $page['url']];
        }

        return $out;
    }

    /**
     * @param  array<mixed>  $s
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @return ?array{title: null, text: string, origin: string, url: string}
     */
    private static function story(array $s, array $pages): ?array
    {
        $page = is_int($s['source'] ?? null) ? ($pages[$s['source'] - 1] ?? null) : null;
        $text = $page === null ? null : BottleReading::excerpt($s['passage'] ?? null, $page['text'], 15);

        return $text === null ? null : ['title' => null, 'text' => $text, 'origin' => BottleReading::PAGE, 'url' => $page['url']];
    }

    private const SYSTEM = <<<'TXT'
Tu complètes la fiche d'UNE bouteille de spiritueux déjà identifiée (« bouteille »), à partir de « pages », lues sur plusieurs
sites. Le propriétaire relira tout.
- N'utilise une page que si elle parle exactement de cette bouteille et de cette édition : même nom, même degré, même âge quand
  ils sont connus. Sinon ignore-la. Une page de liste ou d'une édition voisine n'est pas une source.
- Donne seulement ce qui est écrit dans une page, avec source = son numéro et passage = l'extrait exact. N'ajoute rien de mémoire.
- Ne redonne pas ce que « bouteille » contient déjà. Si deux pages se contredisent sur un champ, omets-le.
- description, character, nose, palate, finish : passage seul compte, court et recopié mot pour mot ; aucun résumé.
- histoire.passage : une à trois phrases entières d'une page, recopiées mot pour mot, qui disent un fait intéressant et propre à
  cette bouteille, son édition, sa distillerie ou son vieillissement. Sans fait écrit : passage vide, source 0.
- Valeurs en français quand elles se traduisent. abv en % vol., volume_ml en ml ; âges et années en nombres entiers.
TXT;

    /** @return array<string, mixed> */
    public static function schema(): array
    {
        $text = ['type' => 'string'];

        return LiveText::object([
            'fields' => ['type' => 'array', 'maxItems' => count(BottleReading::FIELDS), 'items' => LiveText::object([
                'field' => ['type' => 'string', 'enum' => array_values(array_diff(BottleReading::FIELDS, ['name']))], 'value' => $text, 'confidence' => ['type' => 'number'],
                'source' => ['type' => 'integer'], 'passage' => $text,
            ])],
            'histoire' => LiveText::object(['passage' => $text, 'source' => ['type' => 'integer']]),
        ]);
    }
}
