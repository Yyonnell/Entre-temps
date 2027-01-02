<?php

namespace App\Merchant;

use App\Ai\Live\LiveText;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\Facades\Cache;

/**
 * Offre d'une page marchande quelconque (décision 0074) : seulement les données que la page publie pour les moteurs
 * (JSON-LD « Product », balises Open Graph), à défaut son titre. Texte non fiable, réduit ; prix en CHF non ambigu
 * seulement. Rien n'est enregistré ; aucun script n'est exécuté.
 */
final class PageOffer
{
    private const STATUS = ['instock' => 'en vente', 'limitedavailability' => 'stock limité', 'onlineonly' => 'en vente', 'outofstock' => 'épuisée', 'soldout' => 'épuisée', 'discontinued' => 'arrêtée', 'preorder' => 'en précommande'];

    public function __construct(private PublicFetch $fetch) {}

    /** @return array<string, mixed> */
    public function read(string $url): array
    {
        $link = PageLink::parse($url);

        return Cache::remember('offre-page:'.hash('sha256', $link->url), now()->addMinutes(10), function () use ($link) {
            $page = $this->fetch->page($link->url);

            return self::shape($page['html'], PageLink::parse($page['url']));
        });
    }

    /** @return array<string, mixed> */
    public static function shape(string $html, PageLink $link): array
    {
        $dom = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $ok = $html !== '' && $dom->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET | LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        if (! $ok) {
            throw new OfferUnreadable('Cette page n’est pas lisible.');
        }
        $x = new DOMXPath($dom);
        $meta = fn (string $name) => $x->evaluate('string((//meta[@property="'.$name.'" or @name="'.$name.'"]/@content)[1])');
        $heading = self::text($meta('og:title'), 200) ?? self::text($x->evaluate('string((//h1)[1])'), 200) ?? self::text($x->evaluate('string((//title)[1])'), 200);
        if ($heading !== null && preg_match('/just a moment|client challenge|attention required|access denied|captcha|are you (?:a )?(?:human|robot)|vérification de sécurité|accès refusé/iu', $heading)) {
            throw new OfferUnreadable('Le site demande une vérification et ne permet pas cette lecture.');
        }
        $site = self::text($meta('og:site_name'), 80);
        $seller = $site ?? (string) preg_replace('/\Awww\./', '', $link->host);

        $products = [];
        foreach ($x->query('//script[@type="application/ld+json"]') ?: [] as $script) {
            $data = json_decode(trim($script->textContent), true, 32);
            if (is_array($data)) {
                self::collect($data, $products);
            }
        }
        $products = array_values(array_filter($products, fn ($p) => self::text($p['name'] ?? null, 200) !== null));
        if (count($products) > 1 && $heading !== null) {
            // Produits liés ou recommandés : la page parle de celui dont elle porte le titre.
            $own = array_values(array_filter($products, fn ($p) => str_contains(mb_strtolower($heading), mb_strtolower((string) self::text($p['name'], 200)))));
            $named = fn ($p) => mb_strtolower((string) self::text($p['name'], 200));
            // Le même produit décrit deux fois reste entier : ses offres sont comparées entre elles.
            $products = $own !== [] ? array_values(array_filter($own, fn ($p) => $named($p) === $named($own[0]))) : $products;
        }
        $about = self::text($products[0]['description'] ?? null, 600) ?? self::text($meta('og:description'), 600) ?? self::text($meta('description'), 600);
        $items = [];
        $states = $offers = [];
        // Sans fiche produit publiée par la page, le nom n'est que son titre : à confirmer avant toute analyse.
        $sure = $products !== [];
        foreach ($products as $p) {
            $name = (string) self::text($p['name'], 200);
            $brand = self::text(is_array($p['brand'] ?? null) ? ($p['brand']['name'] ?? null) : ($p['brand'] ?? null), 80);
            if ($brand !== null && ! str_contains(mb_strtolower($name), mb_strtolower($brand))) {
                $name = mb_substr($brand.' '.$name, 0, 200);
            }
            $offers[$name] = [...$offers[$name] ?? [], ...self::offers($p)];
        }
        foreach ($offers as $name => $list) {
            [$price, $states[], $terms] = self::settle($list);
            $items[$name] = self::item((string) $name, count($offers) === 1 ? (string) $about : '', $price, $terms);
        }
        // Une disponibilité pour toute la page seulement si elle vaut pour tout ce qu'elle vend.
        $status = count(array_unique($states)) === 1 ? $states[0] : null;
        if ($items === [] && $heading !== null) {
            $name = self::title($heading, $site);
            $amount = $meta('product:price:amount') ?: $meta('og:price:amount');
            $currency = $meta('product:price:currency') ?: $meta('og:price:currency');
            $items[$name] = self::item($name, (string) $about, strtoupper($currency) === 'CHF' ? self::amount($amount) : null);
        }
        if ($items === []) {
            throw new OfferUnreadable('La page a été lue, mais sans nom de bouteille reconnaissable.');
        }
        $items = OfferText::grouped(array_values($items));
        // Photo du produit publiée par la page, si elle n'en vend qu'un : jamais celle d'une autre bouteille.
        $image = count($items) !== 1 ? null : (self::image($products[0]['image'] ?? null, $link) ?? ($sure ? self::image($meta('og:image'), $link) : null));

        return [
            'seller' => $seller, 'url' => $link->url, 'title' => $heading, 'status' => $status, 'read_at' => now()->toIso8601String(),
            'items' => array_slice($items, 0, QoqaOffer::MAX_ITEMS), 'more' => max(0, count($items) - QoqaOffer::MAX_ITEMS),
            // Présentation du vendeur, pour aider l'identification d'une seule bouteille.
            'about' => count($items) === 1 ? $about : null, 'sure' => $sure, 'image' => $image,
        ];
    }

    /** Adresse d'image publiée (texte, liste ou « ImageObject »), en https seulement. */
    private static function image(mixed $v, PageLink $page): ?string
    {
        $v = is_array($v) ? ($v['url'] ?? $v['contentUrl'] ?? (array_is_list($v) ? ($v[0] ?? null) : null)) : $v;
        $v = is_array($v) ? ($v['url'] ?? $v['contentUrl'] ?? null) : $v;
        if (! is_string($v) || trim($v) === '' || strlen($v) > 500) {
            return null;
        }
        try {
            return PageLink::parse(PageLink::resolve($page, trim($v)))->url;
        } catch (OfferUnreadable) {
            return null;
        }
    }

    /**
     * Description et caractéristiques publiées pour les moteurs, si la page ne décrit qu'un seul produit.
     *
     * @return list<string>
     */
    public static function told(string $html): array
    {
        $products = self::published($html);
        if (count($products) !== 1) {
            return [];
        }
        $out = [];
        $said = self::text($products[0]['description'] ?? null, 3000);
        if ($said !== null) {
            $out[] = strip_tags($said).'. ';
        }
        $more = $products[0]['additionalProperty'] ?? [];
        foreach (is_array($more) ? array_slice(array_is_list($more) ? $more : [$more], 0, 30) : [] as $p) {
            [$name, $value] = [self::text($p['name'] ?? null, 80), is_scalar($p['value'] ?? null) ? self::text((string) $p['value'], 200) : null];
            if ($name !== null && $value !== null) {
                $out[] = "{$name} : {$value}. ";
            }
        }

        return $out;
    }

    /**
     * Photo du seul produit décrit par la page, avec la licence qu'elle publie pour cette image (décision 0105). Une page de
     * plusieurs produits, ou sans fiche publiée, n'en donne pas.
     *
     * @return ?array{url: string, name: string, license: ?string}
     */
    public static function photo(string $html, PageLink $link): ?array
    {
        $products = self::published($html);
        $name = count($products) === 1 ? self::text($products[0]['name'] ?? null, 200) : null;
        $image = $name === null ? null : ($products[0]['image'] ?? null);
        $image = is_array($image) && array_is_list($image) ? ($image[0] ?? null) : $image;
        $url = self::image($image, $link);
        $license = is_array($image) && is_string($image['license'] ?? null) && strlen($image['license']) <= 120 ? $image['license'] : null;

        return $name === null || $url === null ? null : ['url' => $url, 'name' => $name, 'license' => $license];
    }

    /** @return list<array<string, mixed>> fiches produit publiées pour les moteurs */
    private static function published(string $html): array
    {
        preg_match_all('#<script\b[^>]*application/ld\+json[^>]*>(.*?)</script>#is', $html, $m);
        $products = [];
        foreach (array_slice($m[1], 0, 20) as $json) {
            $data = json_decode(trim($json), true, 32);
            if (is_array($data)) {
                self::collect($data, $products);
            }
        }

        return $products;
    }

    /** @param  list<array<string, mixed>>  $out */
    private static function collect(array $node, array &$out, int $depth = 0): void
    {
        if ($depth > 6 || count($out) >= 40) {
            return;
        }
        $types = array_map(fn ($t) => is_string($t) ? strtolower($t) : '', (array) ($node['@type'] ?? []));
        if (in_array('product', $types, true) || in_array('individualproduct', $types, true) || in_array('productgroup', $types, true)) {
            $out[] = $node;

            return;
        }
        foreach ($node as $child) {
            if (is_array($child)) {
                self::collect($child, $out, $depth + 1);
            }
        }
    }

    /**
     * Offres d'un produit, chacune avec SON prix, SA disponibilité, SON état et SA livraison.
     *
     * @param  array<string, mixed>  $product
     * @return list<array{prices: list<?float>, state: ?string, used: bool, delivery: ?float, unclear: bool}>
     */
    private static function offers(array $product): array
    {
        $list = is_array($product['offers'] ?? null) ? $product['offers'] : [];
        $list = array_is_list($list) ? $list : [$list];
        $flat = [];
        foreach (array_slice($list, 0, 50) as $o) {
            // Une offre groupée qui donne son détail : c'est le détail qui compte.
            $inner = is_array($o) && is_array($o['offers'] ?? null) ? $o['offers'] : null;
            array_push($flat, ...($inner === null || $inner === [] ? [$o] : (array_is_list($inner) ? array_slice($inner, 0, 50) : [$inner])));
        }
        $out = [];
        foreach ($flat as $o) {
            if (! is_array($o)) {
                continue;
            }
            $availability = is_string($o['availability'] ?? null) ? strtolower((string) preg_replace('#\A.*/#', '', $o['availability'])) : '';
            $spec = is_array($o['priceSpecification'] ?? null) ? (array_is_list($o['priceSpecification']) ? ($o['priceSpecification'][0] ?? []) : $o['priceSpecification']) : [];
            $spec = is_array($spec) ? $spec : [];
            $prices = match (true) {
                ($o['priceCurrency'] ?? $spec['priceCurrency'] ?? null) !== 'CHF' => [null],
                isset($o['lowPrice']) || isset($o['highPrice']) => [self::amount($o['lowPrice'] ?? null), self::amount($o['highPrice'] ?? $o['lowPrice'] ?? null)],
                default => [self::amount($o['price'] ?? $spec['price'] ?? null)],
            };
            $condition = $o['itemCondition'] ?? $product['itemCondition'] ?? null;
            [$delivery, $unclear] = self::delivery($o['shippingDetails'] ?? null);
            $out[] = ['prices' => $prices, 'state' => self::STATUS[$availability] ?? null, 'used' => is_string($condition) && preg_match('/(?:used|refurbished|damaged)condition\z/i', $condition) === 1, 'delivery' => $delivery, 'unclear' => $unclear];
        }

        return $out;
    }

    /**
     * Un seul prix, et les conditions que toutes les offres partagent. Des conditions différentes : on ne sait pas laquelle va avec
     * ce prix, donc aucune n'est donnée et le prix n'est pas une preuve (`mixed`).
     *
     * @param  list<array{prices: list<?float>, state: ?string, used: bool, delivery: ?float, unclear: bool}>  $offers
     * @return array{0: ?float, 1: ?string, 2: array{used: bool, delivery_chf: ?float, mixed: bool}}
     */
    private static function settle(array $offers): array
    {
        $prices = array_values(array_unique(array_merge([], ...array_column($offers, 'prices')), SORT_REGULAR));
        $same = fn (string $key) => count(array_unique(array_column($offers, $key), SORT_REGULAR)) <= 1;
        $first = $offers[0] ?? ['state' => null, 'used' => false, 'delivery' => null];

        return [count($prices) === 1 ? $prices[0] : null, $same('state') ? $first['state'] : null, [
            'used' => $same('used') && $first['used'], 'delivery_chf' => $same('delivery') ? $first['delivery'] : null,
            'mixed' => ! ($same('state') && $same('used') && $same('delivery')) || in_array(true, array_column($offers, 'unclear'), true),
        ]];
    }

    /**
     * Frais de livraison publiés, pour la Suisse quand la page distingue les pays. Plusieurs tarifs : lequel s'applique n'est pas connu.
     *
     * @return array{0: ?float, 1: bool}
     */
    private static function delivery(mixed $shipping): array
    {
        $list = array_values(array_filter(is_array($shipping) ? (array_is_list($shipping) ? $shipping : [$shipping]) : [], is_array(...)));
        $to = fn (array $s) => is_array($s['shippingDestination'] ?? null) ? ($s['shippingDestination']['addressCountry'] ?? null) : null;
        $list = array_filter($list, fn (array $s) => ! is_string($to($s)) || strtoupper($to($s)) === 'CH');
        $rates = [];
        foreach ($list as $s) {
            $rate = is_array($s['shippingRate'] ?? null) ? $s['shippingRate'] : [];
            $value = ($rate['currency'] ?? null) === 'CHF' ? ($rate['value'] ?? null) : null;
            $rates[] = is_numeric($value) && $value >= 0 && $value <= 1000 ? round((float) $value, 2) : null;
        }
        $rates = array_values(array_unique($rates, SORT_REGULAR));

        return [count($rates) === 1 ? $rates[0] : null, count($rates) > 1];
    }

    private static function amount(mixed $v): ?float
    {
        $v = is_string($v) ? str_replace(["'", '’', ' '], '', trim($v)) : $v;

        return is_numeric($v) && $v > 0 && $v <= 100_000 ? round((float) $v, 2) : null;
    }

    /**
     * @param  array{used: bool, delivery_chf: ?float, mixed: bool}  $terms
     * @return array<string, mixed>
     */
    private static function item(string $name, string $about, ?float $price, array $terms = ['used' => false, 'delivery_chf' => null, 'mixed' => false]): array
    {
        return [
            'name' => $name, 'price_chf' => $price,
            'abv' => OfferText::abv($name) ?? OfferText::abv($about), 'volume_cl' => OfferText::volumeCl($name) ?? OfferText::volumeCl($about),
            'bundle' => OfferText::isBundle($name), 'mixed_lot' => OfferText::mixed($about),
        ] + $terms;
    }

    /** « Rhum Exemple 12 ans | Cave Exemple » : le nom du site n'est pas celui de la bouteille. */
    private static function title(string $heading, ?string $site): string
    {
        $parts = preg_split('/\s+[|–—·•]\s+|\s+-\s+(?=[^-]*\z)/u', $heading) ?: [$heading];
        $parts = array_values(array_filter($parts, fn ($p) => trim($p) !== '' && ($site === null || mb_strtolower(trim($p)) !== mb_strtolower($site))));

        return $parts[0] ?? $heading;
    }

    private static function text(mixed $v, int $max): ?string
    {
        return is_string($v) ? LiveText::clean(html_entity_decode($v, ENT_QUOTES | ENT_HTML5, 'UTF-8'), $max) : null;
    }
}
