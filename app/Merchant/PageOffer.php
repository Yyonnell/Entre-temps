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
            $products = $own !== [] ? [$own[0]] : $products;
        }
        $about = self::text($products[0]['description'] ?? null, 600) ?? self::text($meta('og:description'), 600) ?? self::text($meta('description'), 600);
        $items = [];
        $status = null;
        // Sans fiche produit publiée par la page, le nom n'est que son titre : à confirmer avant toute analyse.
        $sure = $products !== [];
        foreach ($products as $p) {
            $name = (string) self::text($p['name'], 200);
            $brand = self::text(is_array($p['brand'] ?? null) ? ($p['brand']['name'] ?? null) : ($p['brand'] ?? null), 80);
            if ($brand !== null && ! str_contains(mb_strtolower($name), mb_strtolower($brand))) {
                $name = mb_substr($brand.' '.$name, 0, 200);
            }
            [$price, $state] = self::price($p['offers'] ?? null);
            $status ??= $state;
            $items[$name] ??= self::item($name, count($products) === 1 ? (string) $about : '', $price, self::terms($p));
        }
        if ($items === [] && $heading !== null) {
            $name = self::title($heading, $site);
            $amount = $meta('product:price:amount') ?: $meta('og:price:amount');
            $currency = $meta('product:price:currency') ?: $meta('og:price:currency');
            $items[$name] = self::item($name, (string) $about, strtoupper($currency) === 'CHF' ? self::amount($amount) : null);
        }
        if ($items === []) {
            throw new OfferUnreadable('La page a été lue, mais sans nom de bouteille reconnaissable.');
        }
        $items = array_values($items);

        return [
            'seller' => $seller, 'url' => $link->url, 'title' => $heading, 'status' => $status, 'read_at' => now()->toIso8601String(),
            'items' => array_slice($items, 0, QoqaOffer::MAX_ITEMS), 'more' => max(0, count($items) - QoqaOffer::MAX_ITEMS),
            // Présentation du vendeur, pour aider l'identification d'une seule bouteille.
            'about' => count($items) === 1 ? $about : null, 'sure' => $sure,
        ];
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

    /** Un seul prix en francs suisses, sinon inconnu. @return array{0: ?float, 1: ?string} */
    private static function price(mixed $offers): array
    {
        $list = is_array($offers) ? (array_is_list($offers) ? $offers : [$offers]) : [];
        $prices = [];
        $state = null;
        foreach (array_slice($list, 0, 50) as $o) {
            if (! is_array($o)) {
                continue;
            }
            $availability = is_string($o['availability'] ?? null) ? strtolower((string) preg_replace('#\A.*/#', '', $o['availability'])) : '';
            $state ??= self::STATUS[$availability] ?? null;
            $spec = is_array($o['priceSpecification'] ?? null) ? (array_is_list($o['priceSpecification']) ? ($o['priceSpecification'][0] ?? []) : $o['priceSpecification']) : [];
            $spec = is_array($spec) ? $spec : [];
            if (($o['priceCurrency'] ?? $spec['priceCurrency'] ?? null) !== 'CHF') {
                $prices[] = null;

                continue;
            }
            if (isset($o['lowPrice']) || isset($o['highPrice'])) {
                $prices[] = self::amount($o['lowPrice'] ?? null);
                $prices[] = self::amount($o['highPrice'] ?? $o['lowPrice'] ?? null);
            } else {
                $prices[] = self::amount($o['price'] ?? $spec['price'] ?? null);
            }
        }
        $prices = array_values(array_unique($prices, SORT_REGULAR));

        return [count($prices) === 1 ? $prices[0] : null, $state];
    }

    private static function amount(mixed $v): ?float
    {
        $v = is_string($v) ? str_replace(["'", '’', ' '], '', trim($v)) : $v;

        return is_numeric($v) && $v > 0 && $v <= 100_000 ? round((float) $v, 2) : null;
    }

    /**
     * État et livraison, seulement s'ils sont publiés et sans équivoque.
     *
     * @param  array<string, mixed>  $product
     * @return array{used: bool, delivery_chf: ?float}
     */
    private static function terms(array $product): array
    {
        $offer = is_array($product['offers'] ?? null) ? $product['offers'] : [];
        $offer = array_is_list($offer) ? ($offer[0] ?? []) : $offer;
        $offer = is_array($offer) ? $offer : [];
        $condition = $offer['itemCondition'] ?? $product['itemCondition'] ?? null;
        $shipping = $offer['shippingDetails'] ?? null;
        // Plusieurs tarifs de livraison : lequel s'applique n'est pas connu.
        $shipping = is_array($shipping) && array_is_list($shipping) ? (count($shipping) === 1 ? $shipping[0] : null) : $shipping;
        $rate = is_array($shipping) ? ($shipping['shippingRate'] ?? null) : null;
        $value = is_array($rate) && ($rate['currency'] ?? null) === 'CHF' ? ($rate['value'] ?? null) : null;

        return ['used' => is_string($condition) && preg_match('/(?:used|refurbished|damaged)condition\z/i', $condition) === 1,
            'delivery_chf' => is_numeric($value) && $value >= 0 && $value <= 1000 ? round((float) $value, 2) : null];
    }

    /**
     * @param  array{used: bool, delivery_chf: ?float}  $terms
     * @return array<string, mixed>
     */
    private static function item(string $name, string $about, ?float $price, array $terms = ['used' => false, 'delivery_chf' => null]): array
    {
        return [
            'name' => $name, 'price_chf' => $price,
            'abv' => OfferText::abv($name) ?? OfferText::abv($about), 'volume_cl' => OfferText::volumeCl($name) ?? OfferText::volumeCl($about),
            'bundle' => OfferText::isBundle($name),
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
