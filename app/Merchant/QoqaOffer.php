<?php

namespace App\Merchant;

use App\Ai\Live\LiveText;
use App\Support\DuplicateFinder;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Offre QoQa par son interface publique pour assistants (décision 0071) : nom, prix, format et degré écrits par le
 * marchand, repris comme du texte non fiable. Ce qui n'est pas écrit reste inconnu. Rien n'est enregistré.
 */
final class QoqaOffer
{
    public const MAX_ITEMS = 12;

    private const STATUS = ['ready' => 'pas encore en vente', 'live' => 'en vente', 'soldout' => 'épuisée', 'over' => 'terminée'];

    public function __construct(private PublicFetch $fetch, private PageOffer $page) {}

    /** @return array<string, mixed> */
    public function read(OfferLink $link): array
    {
        // La même offre relue dans les dix minutes ne sollicite pas le site.
        return Cache::remember("offre-qoqa:{$link->locale}:{$link->id}", now()->addMinutes(10), function () use ($link) {
            $offer = self::shape($this->fetch->json('api.qoqa.ch', "/v2/agents/offers/{$link->id}?locale={$link->locale}"), $link);
            if (count($offer['items']) !== 1 || $offer['more'] > 0) {
                return $offer;
            }
            // Une seule bouteille : sa page publique complète l'interface (décision 0097). Un refus est respecté, l'offre suffit.
            try {
                return self::completed($offer, $this->page->read($link->url));
            } catch (Throwable) {
                // Complément seulement : aucune panne de la page ne fait perdre l'offre déjà lue.
                return $offer;
            }
        });
    }

    /**
     * Repères de la page publique qui manquent à l'interface, si elle parle bien de la même bouteille. Prix, lots et état restent ceux
     * de l'interface : rien de ce qu'elle a dit n'est remplacé.
     *
     * @param  array<string, mixed>  $offer
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    public static function completed(array $offer, array $page): array
    {
        $item = $offer['items'][0];
        $other = count($page['items']) === 1 && $page['more'] === 0 ? $page['items'][0] : null;
        $text = $other === null ? '' : implode(' ', array_filter([$other['name'], $page['title'] ?? null]));
        // Chaque mot du nom doit se retrouver ; un âge différent annonce une autre bouteille.
        if ($other === null || ! self::holds($text, $item['bottle']) || (OfferText::age($item['bottle']) ?? OfferText::age($text)) !== OfferText::age($text)) {
            return $offer;
        }
        $item['abv'] ??= $other['abv'];
        // Le format d'une bouteille ne se lit pas sur la page d'un lot.
        $item['volume_cl'] ??= $item['bundle'] || $other['bundle'] ? null : $other['volume_cl'];

        return ['items' => [self::aged($item, $text)], 'about' => $offer['about'] ?? $page['about'] ?? null, 'image' => $page['image'] ?? null] + $offer;
    }

    private static function holds(string $text, string $name): bool
    {
        $words = fn (string $s) => array_filter(explode(' ', DuplicateFinder::normalize($s)), fn (string $w) => strlen($w) > 1);

        return $words($name) !== [] && array_diff($words($name), $words($text)) === [];
    }

    /** L'âge écrit dans le titre complète un nom qui ne le dit pas : il distingue l'édition. */
    private static function aged(array $item, string $text): array
    {
        $age = OfferText::age($item['bottle']) === null ? OfferText::age($text) : null;
        if ($age === null || preg_match('/(?<!\d)'.$age.'(?!\d)/', $item['bottle']) === 1 || ! self::holds($text, $item['bottle'])) {
            return $item;
        }
        $same = $item['name'] === $item['bottle'];
        $item['bottle'] = mb_substr("{$item['bottle']} {$age} ans", 0, 200);

        return ($same ? ['name' => $item['bottle']] : []) + $item;
    }

    /**
     * @param  array<string, mixed>  $o
     * @return array<string, mixed>
     */
    public static function shape(array $o, OfferLink $link): array
    {
        $title = LiveText::clean($o['name'] ?? null, 200) ?? LiveText::clean($o['title'] ?? null, 200);
        $chf = ($o['currency'] ?? 'CHF') === 'CHF';
        // Réponse externe : un type inattendu vaut « inconnu », jamais une erreur.
        $status = is_string($o['status'] ?? null) ? $o['status'] : '';
        $around = implode(' ', array_filter([$title, LiveText::clean($o['title'] ?? null, 300), LiveText::clean($o['subtitle'] ?? null, 300)]));
        $items = [];
        foreach (is_array($o['products'] ?? null) ? $o['products'] : [] as $product) {
            if (! is_array($product)) {
                continue;
            }
            $name = LiveText::clean($product['name'] ?? null, 200) ?? $title;
            $variants = array_values(array_filter(is_array($product['variants'] ?? null) ? $product['variants'] : [], 'is_array')) ?: [[]];
            foreach ($variants as $v) {
                $label = LiveText::clean($v['name'] ?? null, 120);
                // « Bouteille », « à l'unité » : un conditionnement, pas une édition ; le nom qui dit déjà sa quantité l'emporte.
                $label = $label !== null && preg_match('/\A(?:(?:la |une? )?(?:bouteille|flasche|bottle)|(?:à )?l[’\']unité|unité|standard)\z/iu', $label) ? (OfferText::quantity((string) $name) === null ? '1 bouteille' : null) : $label;
                $full = $label !== null && (count($variants) > 1 || OfferText::quantity($label) !== null) && ! str_contains((string) $name, $label) ? "{$name} · {$label}" : $name;
                if ($full !== null) {
                    $items[] = self::item($full, trim("{$name} {$label}"), $chf ? self::price($v['price'] ?? null) : null, $around, count($items) === 0);
                }
            }
        }
        if ($items === [] && $title !== null) {
            $min = self::price($o['price_range_min'] ?? null);
            $items[] = self::item($title, $title, $chf && $min === self::price($o['price_range_max'] ?? null) ? $min : null, $around, true);
        }
        if ($items === []) {
            throw new OfferUnreadable('L’offre a été trouvée, mais sans nom de bouteille lisible.');
        }
        $items = OfferText::grouped($items);
        // Une précision du titre ne vaut pour une bouteille que si l'offre n'en contient qu'une.
        if (count($items) > 1) {
            $items = array_map(fn (array $i) => array_diff_key($i, ['_abv' => 1, '_volume' => 1]), $items);
        } else {
            $items[0]['abv'] ??= $items[0]['_abv'];
            // D'un lot, seul le format attesté d'une bouteille est repris : jamais un total possible.
            $count = $items[0]['bundle'] ? ($items[0]['packs'][0]['quantity'] ?? null) : 1;
            $sure = $items[0]['bundle'] ? ($items[0]['packs'][0]['unit_chf'] ?? null) !== null : true;
            $items[0]['volume_cl'] ??= $sure && $count !== null ? ($count === 1 ? $items[0]['_volume'] : OfferText::eachVolume($around, $count)) : null;
            unset($items[0]['_abv'], $items[0]['_volume']);
            $items[0] = self::aged($items[0], $around);
        }

        return [
            'seller' => $link->merchant, 'url' => $link->url, 'title' => $title, 'status' => self::STATUS[$status] ?? null,
            'read_at' => now()->toIso8601String(), 'items' => array_slice($items, 0, self::MAX_ITEMS), 'more' => max(0, count($items) - self::MAX_ITEMS),
            'about' => count($items) === 1 ? LiveText::clean($o['description'] ?? null, 600) : null,
        ];
    }

    /** @return array<string, mixed> */
    private static function item(string $name, string $text, ?float $price, string $around, bool $first): array
    {
        return [
            'name' => $name, 'price_chf' => $price, 'abv' => OfferText::abv($text), 'volume_cl' => OfferText::volumeCl($text),
            // Prix d'un lot : jamais comparé à celui d'une bouteille.
            'bundle' => OfferText::isBundle($text) || (OfferText::quantity($text) === null && OfferText::isBundle($around)),
            'mixed_lot' => OfferText::mixed($around),
            '_abv' => OfferText::abv($around), '_volume' => OfferText::volumeCl($around),
        ];
    }

    private static function price(mixed $v): ?float
    {
        return is_numeric($v) && $v > 0 && $v <= 100_000 ? round((float) $v, 2) : null;
    }
}
