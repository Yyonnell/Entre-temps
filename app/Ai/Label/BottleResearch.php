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
            $pages = $this->read($this->search->links($name, $type), $name, is_numeric($known['abv'] ?? null) ? (float) $known['abv'] : null);
        } catch (OfferUnreadable $e) {
            return ['message' => $e->getMessage()] + $empty;
        }
        if ($pages === []) {
            // Rien de lisible : aucun appel facturé.
            return ['message' => 'Aucun site lisible ne parle de cette bouteille. La fiche garde ce qui vient des photos.'] + $empty;
        }
        // Degré inconnu et pages en désaccord : plusieurs éditions, sans moyen de savoir laquelle. Aucun appel facturé.
        if (count(array_unique(array_merge(...array_map(fn ($p) => EditionSection::degrees($p['text']), $pages)), SORT_REGULAR)) > 1) {
            return ['message' => 'Les sites trouvés décrivent plusieurs éditions. Saisissez le degré de la vôtre, puis relancez la recherche.'] + $empty;
        }
        $reply = $this->engine->ask(AiUsage::WEB_READ, self::SYSTEM."\n".LiveText::RULES, [
            'bouteille' => ['nom' => $name, 'type' => $type] + $known,
            'pages' => array_map(fn ($p, $i) => ['source' => $i + 1, 'site' => $p['site'], 'texte' => $p['text']], $pages, array_keys($pages)),
        ], self::schema(), maxOutput: 3000);
        if ($reply->data === null) {
            return ['message' => $reply->why] + $empty;
        }
        $fields = self::fields($name, is_array($reply->data['fields'] ?? null) ? $reply->data['fields'] : [], $pages, array_keys($known));
        $story = self::story($name, is_array($reply->data['histoire'] ?? null) ? $reply->data['histoire'] : [], $pages);
        $used = array_unique(array_filter([...array_column($fields, 'url'), $story['url'] ?? null]));

        return ['fields' => $fields, 'story' => $story,
            'sources' => array_values(array_map(fn ($p) => ['url' => $p['url'], 'site' => $p['site']], array_filter($pages, fn ($p) => in_array($p['url'], $used, true)))),
            'message' => $fields === [] && $story === null ? 'Les sites lus n’ajoutent rien de sûr sur cette bouteille.' : null];
    }

    /**
     * @param  list<string>  $links
     * @return list<array{url: string, site: string, text: string}>
     */
    private function read(array $links, string $name, ?float $abv): array
    {
        $end = microtime(true) + self::SECONDS;
        $before = $this->pages->reads();
        $pages = [];
        foreach ($links as $url) {
            // Le plafond compte toute page demandée, y compris celles qui sont ensuite écartées.
            if ($this->pages->reads() - $before >= self::PAGES || microtime(true) > $end) {
                break;
            }
            try {
                $page = $this->pages->read($url);
            } catch (OfferUnreadable) {
                continue; // site qui refuse la lecture, ou page illisible : respecté, on passe au suivant
            }
            $section = EditionSection::of($name, $page['blocks'], $abv);
            if ($section !== null) {
                $pages[] = ['url' => $page['url'], 'site' => $page['site'], 'text' => $section];
            }
        }

        return $pages;
    }

    /**
     * @param  list<mixed>  $list
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @param  list<string>  $known
     * @return list<array<string, mixed>>
     */
    private static function fields(string $name, array $list, array $pages, array $known): array
    {
        $out = $conflicts = [];
        foreach ($list as $f) {
            $page = is_array($f) && is_int($f['source'] ?? null) ? ($pages[$f['source'] - 1] ?? null) : null;
            $field = is_array($f) ? ($f['field'] ?? null) : null;
            if ($page === null || ! is_string($field) || ! is_string($f['value'] ?? null) || $field === 'name' || in_array($field, $known, true)) {
                continue;
            }
            // L'extrait cité est retrouvé dans la partie de la page qui parle de cette édition, et porte lui-même la valeur.
            $text = in_array($field, BottleReading::TEXTS, true);
            $quote = BottleReading::excerpt($f['passage'] ?? null, $page['text'], $text ? 8 : 2);
            if ($quote === null || ! EditionSection::speaksOf($name, $quote, $page['text']) || ($text && isset($out[$field]))) {
                continue;
            }
            $item = LabelResponse::parse((string) json_encode(['readable' => true, 'fields' => [
                ['field' => $field, 'value' => $text ? $quote : (LiveText::clean($f['value'], 1000) ?? ''), 'confidence' => $f['confidence'] ?? null, 'seen_on_label' => true],
            ]]), null, BottleReading::FIELDS)['items'][0] ?? null;
            if ($item === null || (! $text && ! BottleReading::written($field, (string) $item['value'], $quote))) {
                continue;
            }
            // Deux pages qui se contredisent : le champ reste à l'hôte.
            if (isset($out[$field]) && DuplicateFinder::normalize($out[$field]['value']) !== DuplicateFinder::normalize($item['value'])) {
                $conflicts[$field] = true;
            }
            $out[$field] ??= ['field' => $field, 'value' => BottleReading::fit($field, $item['value']), 'origin' => BottleReading::PAGE, 'confidence' => $item['confidence'], 'url' => $page['url']];
        }

        return array_values(array_diff_key($out, $conflicts));
    }

    /**
     * @param  array<mixed>  $s
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @return ?array{title: null, text: string, origin: string, url: string}
     */
    private static function story(string $name, array $s, array $pages): ?array
    {
        $page = is_int($s['source'] ?? null) ? ($pages[$s['source'] - 1] ?? null) : null;
        $text = $page === null ? null : BottleReading::excerpt($s['passage'] ?? null, $page['text'], 15);

        return $text === null || ! EditionSection::speaksOf($name, $text, $page['text']) ? null : ['title' => null, 'text' => $text, 'origin' => BottleReading::PAGE, 'url' => $page['url']];
    }

    private const SYSTEM = <<<'TXT'
Tu complètes la fiche d'UNE bouteille de spiritueux déjà identifiée (« bouteille »), à partir de « pages », lues sur plusieurs
sites. Le propriétaire relira tout.
- N'utilise une page que si elle parle exactement de cette bouteille et de cette édition : même nom, même degré, même âge quand
  ils sont connus. Sinon ignore-la. Une page de liste ou d'une édition voisine n'est pas une source.
- Donne seulement ce qui est écrit dans une page, avec source = son numéro et passage = l'extrait exact. N'ajoute rien de mémoire.
- Ne redonne pas ce que « bouteille » contient déjà. Si plusieurs pages donnent un champ, donne une entrée par page.
- passage : la phrase ou le groupe de mots de la page qui contient la valeur, recopié mot pour mot, pour chaque champ.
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
            'fields' => ['type' => 'array', 'maxItems' => 2 * count(BottleReading::FIELDS), 'items' => LiveText::object([
                'field' => ['type' => 'string', 'enum' => array_values(array_diff(BottleReading::FIELDS, ['name']))], 'value' => $text, 'confidence' => ['type' => 'number'],
                'source' => ['type' => 'integer'], 'passage' => $text,
            ])],
            'histoire' => LiveText::object(['passage' => $text, 'source' => ['type' => 'integer']]),
        ]);
    }
}
