<?php

namespace App\Ai\Label;

use App\Advice\OfferIdentity;
use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Ai\Live\LiveText;
use App\Merchant\OfferUnreadable;
use App\Merchant\PageText;
use App\Merchant\ProductPhoto;
use App\Merchant\WebSearch;
use App\Models\AromaFamily;
use App\Models\Axis;
use App\Models\Category;
use App\Models\Tag;
use App\Support\CategoryFields;
use App\Support\DuplicateFinder;

/**
 * Suite de la lecture des photos (décisions 0079 et 0084) : la bouteille identifiée est cherchée sur plusieurs sites, quelques
 * pages sont lues par l'application, puis UN appel en tire la fiche entière. Chaque valeur, chaque synthèse et chaque classement
 * porte un passage retrouvé dans la page citée, sinon il est écarté. Rien n'est écrit dans la collection.
 */
final class BottleResearch
{
    /** Pages demandées au plus, une par site, y compris celles qui sont ensuite écartées. */
    public const READS = 6;

    /** Pages utiles au plus : au-delà, elles se répètent. */
    public const PAGES = 4;

    /** Temps donné à la lecture des pages : au-delà, celles déjà lues suffisent. */
    public const SECONDS = 15;

    /** Entrées relues au plus dans chaque liste d'une réponse. */
    public const MAX_ENTRIES = 80;

    public const STORY = 'story_text';

    /** Classement tiré des textes lus : une déduction de l'IA, jamais un fait cité. */
    public const CLASSIFICATION = ['subcategory', 'families', 'tags'];

    public const DETAILS = 'type_details';

    /** Intensités tirées des notes de dégustation : une estimation, dans une fiche (décision 0088) comme pour une offre. */
    public const AXES = 'axes';

    /** Demandés en plus pour juger une offre (décision 0085) : qualités et vigilance ne vont jamais dans une fiche. */
    public const OFFER = [self::AXES, 'qualities', 'cautions'];

    /** Longueur des synthèses : la carte montre des phrases courtes. */
    private const LENGTHS = ['character' => 120, 'description' => 500, 'nose' => 350, 'palate' => 350, 'finish' => 350];

    /** Issue de la recherche, qui dit si une relance peut servir : `STOPPED`, le moteur, le budget, un quota ou deux éditions l'empêchent. */
    public const FOUND = 'trouve';

    public const NOTHING = 'rien';

    public const NO_PAGE = 'aucune-page';

    public const STOPPED = 'arrete';

    /** Champs traduisibles : une valeur rendue en français n'est pas écrite telle quelle dans une page étrangère. */
    private const TRANSLATED = ['country', 'region', 'cask', 'distillery', 'producer', 'age_statement'];

    /** Sites spécialisés, lus avant les boutiques inconnues ; le producteur passe avant eux. */
    private const SPECIALISTS = ['whiskybase.com', 'whisky.com', 'whisky.fr', 'whiskynotes.be', 'thewhiskyexchange.com', 'masterofmalt.com', 'distiller.com', 'rumratings.com', 'rumporter.com', 'rhumattitude.com',
        'ginfoundry.com', 'theginisin.com', 'cognac-expert.com', 'tequilamatchmaker.com', 'mezcalreviews.com', 'difforsguide.com'];

    public function __construct(private LiveEngine $engine, private WebSearch $search, private PageText $pages) {}

    /** @return list<string> tout ce que la recherche peut remplir */
    public static function targets(): array
    {
        return [...array_values(array_diff(BottleReading::FIELDS, ['name'])), self::STORY, ...self::CLASSIFICATION, self::DETAILS, self::AXES];
    }

    /**
     * @param  array<string, scalar>  $known  valeurs déjà lues sur les étiquettes ou saisies, pour reconnaître l'édition
     * @param  ?string  $page  page choisie par l'hôte, lue en premier
     * @param  list<string>  $only  seulement ces champs : relance ciblée sur ce qui manque
     * @param  list<string>  $seen  sites déjà lus, laissés de côté par une relance
     * @return array<string, mixed>
     */
    public function complete(string $name, ?Category $type, array $known, ?string $page = null, array $only = [], array $seen = [], string $kind = AiUsage::WEB_READ): array
    {
        $empty = ['fields' => [], 'story' => null, 'classification' => null, 'offer' => null, 'sources' => [], 'conflicts' => [], 'sites' => [], 'read' => null, 'message' => null, 'outcome' => self::STOPPED, 'refused' => [], 'billed' => false, 'photos' => []];
        $state = $this->engine->state(AiUsage::forKind($kind));
        if (! $state->available()) {
            return ['message' => $state->message] + $empty;
        }
        $wanted = array_values(array_diff($only ?: self::targets(), array_keys($known)));
        $sites = [];
        try {
            $links = self::ranked($this->search->links(self::query($name, $known, $only), $type?->name), $name, $known);
        } catch (OfferUnreadable $e) {
            if ($page === null) {
                return ['message' => $e->getMessage()] + $empty;
            }
            $links = [];
        }
        $links = array_values(array_filter($links, fn (string $u) => ! in_array(self::site($u), $seen, true)));
        $pages = $this->read(array_values(array_unique(array_filter([$page, ...$links]))), $name, $known, $sites, $kind === AiUsage::OFFER_WEB);
        $empty['sites'] = $sites;
        if ($pages === []) {
            // Rien de lisible : aucun appel facturé.
            return ['outcome' => self::NO_PAGE, 'message' => ($seen === [] ? 'Aucun site lisible ne parle de cette bouteille.' : 'Aucun autre site lisible ne parle de cette bouteille.').' La fiche garde ce qu’elle contient déjà.'] + $empty;
        }
        // Une offre à juger garde ce que les pages disent toutes ; le reste n'est repris que des pages de la même édition (décision 0097).
        $split = $kind === AiUsage::OFFER_WEB ? self::split($pages, $known, $page) : null;
        // Degré inconnu et pages en désaccord : plusieurs éditions, sans moyen de savoir laquelle. Aucun appel facturé.
        if ($split === null && count(array_unique(array_merge(...array_map(fn ($p) => EditionSection::degrees($p['text']), $pages)), SORT_REGULAR)) > 1) {
            return ['message' => 'Les sites trouvés décrivent plusieurs éditions. Saisissez le degré de la vôtre, puis relancez la recherche.'] + $empty;
        }
        // Photos de cette édition publiées par les pages lues (décision 0105) ; une offre a déjà la sienne.
        $empty['photos'] = $kind === AiUsage::OFFER_WEB ? [] : ProductPhoto::offers($name, $known, $pages);
        $empty['read'] = self::plainly($name, $type, $pages);
        $lists = self::references($type) + ['points' => array_intersect(['qualities', 'cautions'], $wanted) !== [], 'axes' => ! in_array(self::AXES, $wanted, true) ? [] : Axis::query()->orderBy('sort_order')->pluck('label', 'key')->all()];
        // Type inconnu : les pages le disent souvent (« single malt »), et l'avis en dépend.
        $lists['types'] = $lists['axes'] === [] || $type !== null ? [] : Category::query()->whereNull('parent_id')->orderBy('sort_order')->pluck('name', 'slug')->all();
        $reply = $this->engine->ask($kind, self::SYSTEM.($lists['axes'] === [] ? '' : self::AXES_RULES).($lists['points'] ? self::OFFER_RULES : '')."\n".LiveText::RULES, array_filter([
            'bouteille' => ['nom' => $name, 'type' => $type?->name] + $known,
            'champs_voulus' => $wanted,
            'pages' => array_map(fn ($p, $i) => ['source' => $i + 1, 'site' => $p['site'], 'texte' => $p['text']], $pages, array_keys($pages)),
            'familles' => $lists['families'], 'sous_types' => $lists['subcategories'], 'mots_cles' => $lists['tags'], 'caracteristiques' => $lists['details'], 'axes' => $lists['axes'], 'types' => $lists['types'],
        ]), self::schema($lists), repeatable: true, maxOutput: 5000);
        if ($reply->data === null) {
            return ['message' => $reply->why, 'billed' => $reply->bound > 0] + $empty;
        }
        $d = $reply->data;
        // Longueurs bornées ici, plus dans la structure demandée.
        $d = array_map(fn ($v) => is_array($v) && array_is_list($v) ? array_slice($v, 0, self::MAX_ENTRIES) : $v, $d);
        $d = $split === null ? $d : self::kept($d, $split['own']);
        $list = fn (string $key) => is_array($d[$key] ?? null) ? $d[$key] : [];
        [$fields, $conflicts, $refused] = self::fields($name, $list('fields'), $pages, $wanted);
        $story = in_array(self::STORY, $wanted, true) ? self::story($name, $list('histoire'), $pages) : null;
        [$classification, $disputed] = self::classification($name, $d, $pages, $lists, $type, $wanted);
        array_push($conflicts, ...$disputed);
        if ($split !== null) {
            $fields = array_values(array_filter($fields, fn (array $f) => $f['field'] !== 'abv'));
            $conflicts = [['field' => 'abv', 'values' => $split['degrees']], ...array_filter($conflicts, fn (array $c) => $c['field'] !== 'abv')];
        }
        $offer = $lists['axes'] === [] ? null : self::judged($name, $list, $pages, $lists['axes'], $lists['types']);
        // Annulée, reprise ou relancée à l'identique : la même recherche n'est pas payée deux fois.
        if ($fields !== [] || $story !== null || $classification !== null || $offer !== null) {
            $this->engine->remember($reply);
        }
        $used = array_unique(array_filter([...array_column($fields, 'url'), ...array_column($offer['points'] ?? [], 'url'), ...array_column($offer['axes'] ?? [], 'url'), $story['url'] ?? null, ...array_merge([], ...array_map(fn ($c) => array_column($c['proofs'], 'url'), array_values($classification ?? []))), ...array_merge([], ...array_map(fn ($c) => array_column($c['values'], 'url'), $conflicts))]));

        $nothing = $fields === [] && $story === null && $classification === null && $offer === null && $conflicts === [];

        return ['fields' => $fields, 'story' => $story, 'classification' => $classification, 'offer' => $offer, 'conflicts' => $conflicts, 'sites' => $sites, 'read' => $empty['read'],
            'outcome' => $nothing ? self::NOTHING : self::FOUND, 'refused' => $refused, 'billed' => $reply->bound > 0, 'photos' => $empty['photos'],
            'sources' => array_values(array_map(fn ($p) => ['url' => $p['url'], 'site' => $p['site']], array_filter($pages, fn ($p) => in_array($p['url'], $used, true)))),
            'message' => $nothing ? 'Les sites lus n’ajoutent rien de sûr sur cette bouteille.' : null];
    }

    /**
     * Pages d'une même offre qui n'écrivent pas le même degré, ou pas celui de l'offre : les degrés, avec leur source, et les pages qui
     * parlent sûrement de l'édition vendue (le degré connu, à défaut celui de la page du marchand). Nul s'il n'y a aucun désaccord.
     *
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @param  array<string, scalar>  $known
     * @return ?array{own: list<int>, degrees: list<array{value: float, site: string, url: string}>}
     */
    private static function split(array $pages, array $known, ?string $page): ?array
    {
        $own = is_numeric($known['abv'] ?? null) ? (float) $known['abv'] : null;
        $seen = $own === null ? [] : [(string) $own => ['value' => $own, 'site' => 'l’offre', 'url' => '']];
        $of = [];
        foreach ($pages as $i => $p) {
            $of[$i] = EditionSection::degrees($p['text'])[0] ?? null;
            if ($of[$i] !== null) {
                $seen[(string) $of[$i]] ??= ['value' => $of[$i], 'site' => $p['site'], 'url' => $p['url']];
                $own ??= $page !== null && self::site($p['url']) === self::site($page) ? $of[$i] : null;
            }
        }

        // Une page muette sur son degré ne dit pas laquelle elle décrit : seule celle du marchand est sûre.
        return count($seen) < 2 ? null : ['degrees' => array_values($seen), 'own' => array_values(array_map(fn (int $i) => $i + 1, array_filter(array_keys($pages),
            fn (int $i) => $own !== null && ($of[$i] === $own || ($of[$i] === null && $page !== null && self::site($pages[$i]['url']) === self::site($page))))))];
    }

    /** Propres à l'édition : d'une page d'un autre degré, ils pourraient décrire une autre bouteille. */
    private const OF_EDITION = ['cask', 'description', 'nose', 'palate', 'finish', 'volume_ml', 'batch', 'edition', 'bottled_year'];

    /**
     * Réponse sans ce qui, propre à l'édition, vient d'une page qui ne la décrit pas sûrement.
     *
     * @param  array<string, mixed>  $d
     * @param  list<int>  $own
     * @return array<string, mixed>
     */
    private static function kept(array $d, array $own): array
    {
        $sure = fn (mixed $x) => is_array($x) && in_array($x['source'] ?? null, $own, true);
        foreach (['familles', 'mots_cles', 'caracteristiques', 'intensites', 'qualites', 'vigilance'] as $key) {
            $d[$key] = array_values(array_filter(is_array($d[$key] ?? null) ? $d[$key] : [], $sure));
        }
        $d['fields'] = array_values(array_filter(is_array($d['fields'] ?? null) ? $d['fields'] : [], fn (mixed $f) => $sure($f) || ! in_array(is_array($f) ? ($f['field'] ?? null) : null, self::OF_EDITION, true)));

        return $d;
    }

    /**
     * Ce que les pages disent sans aucune IA (décision 0086), chaque valeur avec la page qui l'écrit : le type, si aucune page n'en
     * nomme un autre, et le seul degré écrit. Reste acquis si le moteur refuse la demande. Le moindre désaccord : rien.
     *
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @return ?array{category: ?array{slug: string, name: string, url: string, site: string, passage: string}, abv: ?array{value: float, url: string, site: string, passage: string}}
     */
    private static function plainly(string $name, ?Category $type, array $pages): ?array
    {
        $from = fn (array $p) => ['url' => $p['url'], 'site' => $p['site']];
        $types = $degrees = [];
        foreach ($pages as $p) {
            foreach ($type !== null ? [] : OfferIdentity::categories(mb_substr($p['text'], 0, 600)) as $c) {
                $types[$c['slug']] ??= ['slug' => $c['slug'], 'name' => $c['name'], 'passage' => mb_substr($p['text'], 0, 160)] + $from($p);
            }
            foreach (EditionSection::degrees($p['text']) as $d) {
                $written = preg_match('/[^.!?]{0,60}(?<![\d.,])'.str_replace('\.', '[.,]', preg_quote((string) $d, '/')).'(?:[.,]0+)?\s*[%°][^.!?]{0,40}/u', $p['text'], $m) ? trim($m[0]) : $d.' %';
                $degrees[(string) $d] ??= ['value' => $d, 'passage' => $written] + $from($p);
            }
        }
        // Le nom demandé peut lui aussi contredire les pages.
        $named = $type !== null ? [] : array_column(OfferIdentity::categories($name), 'slug');
        $category = count($types) === 1 && array_diff($named, array_keys($types)) === [] ? reset($types) : null;
        $abv = count($degrees) === 1 ? reset($degrees) : null;

        return $category === null && $abv === null ? null : ['category' => $category, 'abv' => $abv];
    }

    /**
     * Mots envoyés au moteur de recherche : la bouteille et ses repères d'édition, rien d'autre.
     *
     * @param  array<string, scalar>  $known
     * @param  list<string>  $only
     */
    private static function query(string $name, array $known, array $only): string
    {
        $has = fn (string $part) => str_contains(' '.DuplicateFinder::normalize($name).' ', ' '.DuplicateFinder::normalize($part).' ');
        $parts = [];
        foreach (['brand' => '%s', 'expression' => '%s', 'edition' => '%s', 'age_years' => '%s ans', 'vintage' => '%s', 'abv' => '%s%%'] as $key => $format) {
            $value = trim((string) ($known[$key] ?? ''));
            if ($value !== '' && ! $has($value)) {
                $parts[] = sprintf($format, $value);
            }
        }
        // Relance : les mots qui mènent aux pages où se trouve ce qui manque encore.
        if (array_intersect($only, ['nose', 'palate', 'finish', 'families']) !== []) {
            $parts[] = 'dégustation nez bouche finale tasting notes';
        } elseif (in_array(self::STORY, $only, true)) {
            $parts[] = 'histoire distillerie history';
        } elseif ($only !== []) {
            $parts[] = 'fiche technique cask region details';
        }

        return mb_substr($name, 0, 150).($parts === [] ? '' : ' '.implode(' ', $parts));
    }

    /**
     * Les fiches dont l'adresse porte le nom d'abord ; à égalité, le producteur, puis les sites spécialisés, puis l'ordre du moteur.
     *
     * @param  list<string>  $links
     * @param  array<string, scalar>  $known
     * @return list<string>
     */
    private static function ranked(array $links, string $name, array $known): array
    {
        $house = array_filter(explode(' ', DuplicateFinder::normalize(implode(' ', [$known['distillery'] ?? '', $known['brand'] ?? '', $name]))), fn (string $w) => strlen($w) >= 5);
        $generic = ['whisky', 'whiskey', 'cognac', 'armagnac', 'calvados', 'tequila', 'mezcal', 'vodka', 'distillerie', 'distillery', 'single', 'reserve', 'vieux', 'agricole', 'finish', 'years'];
        $words = WebSearch::words($name);
        $exact = fn (string $url) => WebSearch::score($url, $words) >= 0.6 ? 0 : 1;
        $rank = function (string $url) use ($house, $generic): int {
            $site = self::site($url);
            $label = (string) preg_replace('/[^a-z0-9]/', '', explode('.', $site)[0]);

            return in_array($site, self::SPECIALISTS, true) ? 1 : (array_filter(array_diff($house, $generic), fn (string $w) => str_contains($label, $w)) !== [] ? 0 : 2);
        };
        usort($links, fn (string $a, string $b) => [$exact($a), $rank($a)] <=> [$exact($b), $rank($b)]);

        return $links;
    }

    private static function site(string $url): string
    {
        return (string) preg_replace('/\Awww\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }

    /**
     * @param  list<string>  $links
     * @param  bool  $offer  offre à juger : un autre degré est un désaccord, pas une page écartée
     * @param  list<array{site: string, state: string}>  $sites  ce que chaque site a donné, dit à l'hôte
     * @return list<array{url: string, site: string, text: string}>
     */
    private function read(array $links, string $name, array $known, array &$sites, bool $offer = false): array
    {
        $end = microtime(true) + self::SECONDS;
        $before = $this->pages->reads();
        $pages = [];
        foreach ($links as $url) {
            if ($this->pages->reads() - $before >= self::READS || count($pages) >= self::PAGES || microtime(true) > $end) {
                break;
            }
            $asked = $this->pages->reads();
            try {
                $page = $this->pages->read($url);
            } catch (OfferUnreadable) {
                // Site qui refuse la lecture, ou page illisible : respecté, on passe au suivant.
                $sites[] = ['site' => self::site($url), 'state' => $this->pages->reads() > $asked ? 'illisible' : 'refuse'];

                continue;
            }
            $section = EditionSection::of($name, $page['blocks'], is_numeric($known['abv'] ?? null) ? (float) $known['abv'] : null, $known, $page['site'], $offer);
            $sites[] = ['site' => $page['site'], 'state' => $section === null ? 'autre' : 'lu'];
            if ($section !== null) {
                $pages[] = ['url' => $page['url'], 'site' => $page['site'], 'text' => $section, 'photo' => $page['photo'] ?? null];
            }
        }

        return $pages;
    }

    /**
     * Le passage cité, s'il est bien dans la page annoncée et parle de cette édition.
     *
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @return ?array{quote: string, url: string, site: string, text: string}
     */
    private static function proof(string $name, mixed $item, array $pages, int $min): ?array
    {
        $page = is_array($item) && is_int($item['source'] ?? null) ? ($pages[$item['source'] - 1] ?? null) : null;
        $quote = $page === null ? null : BottleReading::excerpt($item['passage'] ?? null, $page['text'], $min);

        return $quote === null || ! EditionSection::speaksOf($name, $quote, $page['text']) ? null : ['quote' => $quote] + $page;
    }

    /**
     * Synthèse courte en français, tenue par son passage : aucun chiffre qui n'y soit pas, et jamais un long texte recopié.
     *
     * @param  array{quote: string, text: string}  $proof
     */
    private static function synthesis(mixed $text, array $proof, int $max): ?string
    {
        $text = LiveText::clean($text, 2000);
        if ($text === null) {
            return null;
        }
        preg_match_all('/\d+(?:[.,]\d+)?/', $text, $numbers);
        foreach ($numbers[0] as $n) {
            if (! preg_match('/(?<![\d.,])'.preg_replace('/[.,]/', '[.,]', $n).'(?!\d|[.,]\d)/', $proof['quote'])) {
                return null;
            }
        }
        // Recopié de la page : une courte citation passe, pas un paragraphe.
        $copied = str_contains(DuplicateFinder::normalize($proof['text']), DuplicateFinder::normalize($text));
        $max = $copied ? min($max, 200) : $max;
        if (mb_strlen($text) > $max) {
            // Coupé à une phrase entière, sinon à un mot.
            $cut = mb_substr($text, 0, $max);
            $text = preg_match('/\A.{20,}[.!?…](?=\s|\z)/us', $cut, $m) ? $m[0] : rtrim((string) preg_replace('/\s+\S*\z/u', '', mb_substr($cut, 0, $max - 1)), ' ,;:').'…';
        }

        return $text;
    }

    /**
     * @param  list<mixed>  $list
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @param  list<string>  $wanted
     * @return array{0: list<array<string, mixed>>, 1: list<array{field: string, values: list<array{value: mixed, site: string, url: string}>}>, 2: list<string>} valeurs, désaccords, champs proposés sans preuve suffisante
     */
    private static function fields(string $name, array $list, array $pages, array $wanted): array
    {
        $out = $all = $proposed = [];
        foreach ($list as $f) {
            $field = is_array($f) ? ($f['field'] ?? null) : null;
            if (! is_string($field) || ! is_string($f['value'] ?? null) || ! in_array($field, $wanted, true) || ! in_array($field, BottleReading::FIELDS, true)) {
                continue;
            }
            $proposed[$field] = true;
            $text = in_array($field, BottleReading::TEXTS, true);
            $proof = self::proof($name, $f, $pages, $text ? 8 : 2);
            if ($proof === null || ($text && isset($out[$field]))) {
                continue;
            }
            $base = ['field' => $field, 'origin' => BottleReading::PAGE, 'url' => $proof['url'], 'passage' => $proof['quote']];
            if ($text) {
                $value = self::synthesis($f['value'], $proof, self::LENGTHS[$field]);
                if ($value !== null) {
                    $out[$field] = $base + ['value' => $value, 'confidence' => min(1, max(0, (float) ($f['confidence'] ?? 0)))];
                }

                continue;
            }
            if ($field === 'age_statement' && preg_match('/\bsans (?:mention d.)?[âa]ge\b|\bno age statement\b|\bNAS\b/iu', $proof['quote'])) {
                $f['value'] = 'Sans âge';
                $attested = true;
            } else {
                $attested = false;
            }
            $item = LabelResponse::parse((string) json_encode(['readable' => true, 'fields' => [
                ['field' => $field, 'value' => LiveText::clean($f['value'], 1000) ?? '', 'confidence' => $f['confidence'] ?? null, 'seen_on_label' => true],
            ]]), null, BottleReading::FIELDS)['items'][0] ?? null;
            if ($item === null) {
                continue;
            }
            if (! $attested && ! BottleReading::written($field, (string) $item['value'], $proof['quote'])) {
                // Traduit ou formulé autrement : gardé comme une déduction à relire. Un nombre ou un numéro de lot, non.
                if (! in_array($field, self::TRANSLATED, true)) {
                    continue;
                }
                $base['origin'] = BottleReading::DEDUCED;
                $item['confidence'] = min($item['confidence'], LabelResponse::INFERRED_MAX_CONFIDENCE);
            }
            $found = $base + ['value' => BottleReading::fit($field, $item['value']), 'confidence' => $item['confidence']];
            $all[$field][] = ['value' => $found['value'], 'site' => $proof['site'], 'url' => $proof['url']];
            // Ce qui est écrit prime sur ce qui est déduit.
            if (! isset($out[$field]) || ($out[$field]['origin'] === BottleReading::DEDUCED && $base['origin'] === BottleReading::PAGE)) {
                $out[$field] = $found;
            }
        }
        // Deux pages qui se contredisent : le champ reste à l'hôte, qui voit les deux valeurs.
        $conflicts = [];
        foreach ($all as $field => $values) {
            foreach ($values as $v) {
                if (! self::agree($out[$field]['value'], $v['value'])) {
                    $conflicts[] = ['field' => $field, 'values' => array_slice(array_values(collect($values)->unique(fn ($x) => DuplicateFinder::normalize($x['value']))->all()), 0, 3)];
                    unset($out[$field]);

                    break;
                }
            }
        }

        return [array_values($out), $conflicts, array_values(array_diff(array_keys($proposed), array_keys($out), array_column($conflicts, 'field')))];
    }

    /** Même valeur, ou l'une plus précise que l'autre (« Fût de sherry » et « Fût de sherry oloroso »). */
    private static function agree(mixed $a, mixed $b): bool
    {
        [$x, $y] = [explode(' ', DuplicateFinder::normalize($a)), explode(' ', DuplicateFinder::normalize($b))];

        return $x === $y || (! is_numeric($a) && (array_diff($x, $y) === [] || array_diff($y, $x) === []));
    }

    /**
     * @param  array<mixed>  $s
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @return ?array{title: ?string, text: string, origin: string, url: string, passage: string}
     */
    private static function story(string $name, array $s, array $pages): ?array
    {
        $proof = self::proof($name, $s, $pages, 15);
        $text = $proof === null ? null : self::synthesis($s['texte'] ?? null, $proof, 700);
        $title = $text === null ? null : self::synthesis($s['titre'] ?? null, $proof, 80);

        return $text === null ? null : ['title' => $title === null ? null : rtrim($title, '. '), 'text' => $text, 'origin' => BottleReading::PAGE, 'url' => $proof['url'], 'passage' => $proof['quote']];
    }

    /**
     * Classement dans les référentiels de l'application, chaque choix avec sa page et son passage. Rien n'est créé. Deux sites
     * qui se contredisent sur un sous-type ou une caractéristique : rien n'est posé, l'hôte voit les valeurs.
     *
     * @param  array<string, mixed>  $d
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @param  array<string, array<string, mixed>>  $lists
     * @param  list<string>  $wanted
     * @return array{0: ?array<string, array{value: mixed, proofs: list<array{key: string, label: string, value: string, url: string, site: string, passage: string}>}>, 1: list<array<string, mixed>>}
     */
    private static function classification(string $name, array $d, array $pages, array $lists, ?Category $type, array $wanted): array
    {
        $out = $conflicts = [];
        foreach (['families' => 'familles', 'tags' => 'mots_cles', 'subcategory' => 'sous_types', self::DETAILS => 'caracteristiques'] as $field => $key) {
            if (! in_array($field, $wanted, true)) {
                continue;
            }
            $kept = $proofs = $seen = [];
            foreach (is_array($d[$key] ?? null) ? $d[$key] : [] as $c) {
                $proof = self::proof($name, $c, $pages, 3);
                $choice = is_array($c) ? ($c['cle'] ?? null) : null;
                if ($proof === null || ! is_string($choice)) {
                    continue;
                }
                $value = match ($field) {
                    'families' => array_key_exists($choice, $lists['families']) ? $choice : null,
                    'subcategory' => array_key_exists($choice, $lists['subcategories']) ? $choice : null,
                    'tags' => in_array($choice, $lists['tags'], true) ? $choice : null,
                    default => self::detail($type, $choice, $c['valeur'] ?? null),
                };
                if ($value === null) {
                    continue;
                }
                $label = match ($field) {
                    'families' => $lists['families'][$choice], 'subcategory' => $lists['subcategories'][$choice], 'tags' => $choice, default => $lists['details'][$choice]['sens'],
                };
                $said = self::shown($field, $lists, $choice, $value);
                $row = ['key' => $choice, 'label' => $label, 'value' => $said, 'url' => $proof['url'], 'site' => $proof['site'], 'passage' => $proof['quote']];
                $seen[$choice][] = ['value' => $said, 'site' => $proof['site'], 'url' => $proof['url'], 'raw' => $value];
                if (! isset($kept[$choice])) {
                    $kept[$choice] = $value;
                    $proofs[] = $row;
                } elseif (is_array($value) && array_diff($value, $kept[$choice]) !== []) {
                    // Une liste se complète d'un site à l'autre ; chaque site garde son passage.
                    $kept[$choice] = array_values(array_unique([...$kept[$choice], ...$value]));
                    $proofs[] = $row;
                }
            }
            $dispute = fn (array $values, array $more = []) => ['field' => $field, 'values' => array_map(fn ($v) => array_diff_key($v, ['raw' => 1]), array_slice(array_values(collect($values)->unique('value')->all()), 0, 3))] + $more;
            if ($field === 'subcategory' && count($kept) > 1) {
                $conflicts[] = $dispute(array_merge(...array_values($seen)));
                $kept = [];
            }
            foreach ($field === self::DETAILS ? $seen : [] as $choice => $values) {
                if (! is_array($values[0]['raw']) && collect($values)->contains(fn ($v) => $v['raw'] !== $values[0]['raw'])) {
                    $conflicts[] = $dispute($values, ['detail' => $choice, 'label' => $lists['details'][$choice]['sens']]);
                    unset($kept[$choice]);
                }
            }
            $kept = match ($field) {
                'families' => array_slice($kept, 0, 4, true),
                'tags' => array_slice($kept, 0, 6, true),
                default => $kept,
            };
            if ($kept !== []) {
                $out[$field] = [
                    'value' => match ($field) {
                        'subcategory' => reset($kept), self::DETAILS => $kept, default => array_values($kept)
                    },
                    'proofs' => array_values(array_filter($proofs, fn ($p) => array_key_exists($p['key'], $kept))),
                ];
            }
        }

        return [$out === [] ? null : $out, $conflicts];
    }

    /** Valeur dite à l'hôte, avec les mots de l'application. */
    private static function shown(string $field, array $lists, string $choice, mixed $value): string
    {
        return match (true) {
            $field === 'subcategory' => $lists['subcategories'][$choice],
            $field === 'families' => $lists['families'][$choice],
            $field !== self::DETAILS => $choice,
            is_bool($value) => $value ? 'Oui' : 'Non',
            is_array($value) => implode(', ', $value),
            default => (string) ($lists['details'][$choice]['cles'][$value] ?? $value),
        };
    }

    /**
     * Intensités, qualités et points de vigilance tirés des pages, chacun avec son passage ; aucun prix n'y est repris.
     *
     * @param  \Closure(string): array<mixed>  $list
     * @param  list<array{url: string, site: string, text: string}>  $pages
     * @param  array<string, string>  $axes
     * @return ?array{axes: array<string, array{value: int, label: string, url: string, site: string, passage: string}>, category: ?array{slug: string, name: string}, points: list<array{side: string, text: string, url: string, site: string}>}
     */
    private static function judged(string $name, \Closure $list, array $pages, array $axes, array $types): ?array
    {
        $levels = $points = [];
        foreach ($list('intensites') as $a) {
            $proof = self::proof($name, $a, $pages, 3);
            $value = is_array($a) ? ($a['valeur'] ?? null) : null;
            if ($proof !== null && is_string($a['cle'] ?? null) && isset($axes[$a['cle']]) && is_int($value) && $value >= 0 && $value <= 5) {
                $levels[$a['cle']] ??= ['value' => $value, 'label' => $axes[$a['cle']], 'url' => $proof['url'], 'site' => $proof['site'], 'passage' => $proof['quote']];
            }
        }
        foreach (['qualites' => 'qualite', 'vigilance' => 'vigilance'] as $key => $side) {
            foreach (array_slice($list($key), 0, 3) as $p) {
                $proof = self::proof($name, $p, $pages, 8);
                $text = $proof === null ? null : self::synthesis($p['texte'] ?? null, $proof, 160);
                if ($text !== null && ! preg_match('/\b(?:chf|eur|usd|francs?|euros?)\b|[€$£]/iu', $text)) {
                    $points[] = ['side' => $side, 'text' => $text, 'url' => $proof['url'], 'site' => $proof['site']];
                }
            }
        }

        $found = array_values(array_unique(array_filter(array_map(fn ($t) => self::proof($name, $t, $pages, 3) === null || ! is_string($t['cle'] ?? null) ? null : $t['cle'], $list('types')))));
        // Deux types possibles : l'IA ne tranche pas.
        $type = count($found) === 1 && isset($types[$found[0]]) ? ['slug' => $found[0], 'name' => $types[$found[0]]] : null;

        return $levels === [] && $points === [] && $type === null ? null : ['axes' => $levels, 'points' => $points, 'category' => $type];
    }

    /** Valeur admise par le référentiel du type, sinon rien. */
    private static function detail(?Category $type, string $key, mixed $value): mixed
    {
        $def = CategoryFields::for($type?->slug)[$key] ?? null;
        $value = LiveText::clean($value, 300);
        if ($def === null || $value === null) {
            return null;
        }
        $value = match ($def['type']) {
            'bool' => ['oui' => true, 'non' => false][mb_strtolower($value)] ?? null,
            'list' => array_map('trim', explode(',', $value)),
            default => $value,
        };

        return CategoryFields::sanitize($type?->slug, [$key => $value])[$key] ?? null;
    }

    /** @return array{families: array<string, string>, subcategories: array<string, string>, tags: list<string>, details: array<string, mixed>} */
    private static function references(?Category $type): array
    {
        return [
            'families' => AromaFamily::query()->orderBy('sort_order')->pluck('label', 'key')->all(),
            'subcategories' => $type === null ? [] : Category::query()->where('parent_id', $type->id)->orderBy('sort_order')->pluck('name', 'slug')->all(),
            // Seulement des mots-clés déjà montrés sur la carte, les plus employés d'abord.
            'tags' => Tag::query()->whereHas('bottles', fn ($q) => $q->onCard())->withCount(['bottles' => fn ($q) => $q->onCard()])->orderByDesc('bottles_count')->orderBy('label')->limit(120)->pluck('label')->all(),
            'details' => array_map(fn (array $def) => match ($def['type']) {
                'enum' => ['sens' => $def['label'], 'cles' => $def['options'] ?? []],
                'bool' => ['sens' => $def['label'], 'cles' => ['oui' => 'Oui', 'non' => 'Non']],
                'list' => ['sens' => $def['label'].' (liste séparée par des virgules)'],
                default => ['sens' => $def['label']],
            }, CategoryFields::for($type?->slug)),
        ];
    }

    private const SYSTEM = <<<'TXT'
Tu remplis la fiche d'UNE bouteille de spiritueux déjà identifiée (« bouteille »), à partir de « pages », lues sur plusieurs
sites. Vise une fiche complète : cherche chaque élément de « champs_voulus » dans toutes les pages. Le propriétaire relira tout.
- N'utilise une page que si elle parle exactement de cette bouteille et de cette édition : même nom, même degré, même âge quand
  ils sont connus. Sinon ignore-la. Une page de liste ou d'une édition voisine n'est pas une source.
- Tout vient des pages, rien de mémoire. Pour chaque élément : source = numéro de la page, passage = la phrase ou le groupe de
  mots de cette page qui le prouve, recopié mot pour mot dans la langue de la page. Un élément sans passage est omis.
- fields : field est exactement l'un des noms de « champs_voulus », value un texte, confidence entre 0 et 1.
- fields, valeurs courtes : en français quand elles se traduisent (pays, région, fût). abv en % vol., volume_ml en ml ; âges et
  années en nombres entiers. age_statement : la mention de la page, ou « Sans âge » si la page l'écrit. Si plusieurs pages donnent
  un champ, donne une entrée par page.
- fields, textes (description, character, nose, palate, finish) : value = ta synthèse en français, une ou deux phrases courtes avec
  tes mots, fidèle au passage, sans superlatif commercial ni chiffre absent du passage ; character en quelques mots. Une entrée.
- histoire : titre court et texte de deux à quatre phrases en français, avec tes mots, sur un fait intéressant propre à cette
  bouteille, son édition, sa distillerie ou son vieillissement. passage contient tout ce que le texte affirme. Sinon tout vide, source 0.
- familles (quatre au plus), mots_cles (six au plus), sous_types, caracteristiques : cle est exactement une clé ou un mot des listes
  reçues, et seulement si un passage le justifie clairement. Dans le doute, omets. Si deux pages donnent un style ou une caractéristique différents, donne une entrée
  par page, sans trancher.
TXT;

    private const AXES_RULES = <<<'TXT'

- intensites : pour chaque axe reçu dans « axes » que les notes de dégustation décrivent, une valeur de 0 (absent) à 5 (très marqué),
  avec le passage qui la justifie. Un axe non décrit est omis.
TXT;

    private const OFFER_RULES = <<<'TXT'

- qualites et vigilance : au plus trois points courts chacun, utiles à un acheteur, tirés des pages (élaboration, maturation, avis
  de sources spécialisées), avec leur passage. Un argument commercial n'est pas une qualité. Aucun prix.
- types, si la liste est reçue : le type de spiritueux de la bouteille, avec le passage qui le dit.
TXT;

    /**
     * Structure simple à dessein : des listes de choix (jusqu'à 120 mots-clés) et des longueurs imposées dans huit tableaux
     * d'objets dépassaient ce que le moteur accepte de contraindre (HTTP 400, décision 0086). Les choix admis et leur nombre sont
     * dits dans les consignes, et chaque valeur est de toute façon contrôlée ici.
     *
     * @param  array<string, array<string, mixed>>  $lists
     * @return array<string, mixed>
     */
    public static function schema(array $lists): array
    {
        $text = ['type' => 'string'];
        $proof = ['source' => ['type' => 'integer'], 'passage' => $text];
        $list = fn (array $properties) => ['type' => 'array', 'items' => LiveText::object($properties + $proof)];
        $choices = fn (array $keys, array $more = []) => $keys === [] ? null : $list(['cle' => $text] + $more);
        $judge = $lists['points'] ?? false;

        return LiveText::object(array_filter([
            'fields' => $list(['field' => $text, 'value' => $text, 'confidence' => ['type' => 'number']]),
            'histoire' => LiveText::object(['titre' => $text, 'texte' => $text] + $proof),
            'familles' => $choices($lists['families']),
            'mots_cles' => $choices($lists['tags']),
            'sous_types' => $choices($lists['subcategories']),
            'caracteristiques' => $choices($lists['details'], ['valeur' => $text]),
            'intensites' => $choices($lists['axes'] ?? [], ['valeur' => ['type' => 'integer']]),
            'types' => $choices($lists['types'] ?? []),
            'qualites' => $judge ? $list(['texte' => $text]) : null,
            'vigilance' => $judge ? $list(['texte' => $text]) : null,
        ]));
    }
}
