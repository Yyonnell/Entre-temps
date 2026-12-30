<?php

namespace App\Merchant;

use App\Ai\Label\EditionSection;
use App\Support\DuplicateFinder;
use Illuminate\Support\Facades\Cache;

/**
 * Prix réellement affichés par des marchands pour UNE bouteille (décision 0085) : une recherche, quelques pages lues, sans IA.
 * Un prix ne vient que des données que la page publie pour les moteurs, en CHF et sans ambiguïté ; une autre édition, un lot ou
 * une bouteille d'occasion est écarté. Le résultat sert aux calculs de PriceEvidence et n'est pas enregistré.
 */
class PriceSearch
{
    /** Pages demandées au plus et temps donné, pour une seule bouteille. */
    public const READS = 5;

    public const SECONDS = 12;

    /** Au-delà, d'autres prix n'apprennent rien de plus. */
    public const ENOUGH = 4;

    /** Un même nom n'est pas recherché deux fois dans la journée. */
    public const REMEMBER_HOURS = 12;

    public function __construct(private WebSearch $search, private PublicFetch $fetch) {}

    /**
     * @param  ?string  $except  page de l'offre analysée : son prix est celui à juger, pas un comparable
     * @return array{offers: list<array<string, mixed>>, sites: list<array{site: string, state: string}>, message: ?string, searched: bool}
     */
    public function find(string $name, ?string $type = null, ?float $abv = null, ?string $except = null, int $reads = self::READS, int $seconds = self::SECONDS): array
    {
        $abv ??= OfferText::abv($name);
        $own = $except === null ? null : self::site($except);
        $key = 'prix-verifies:'.hash('sha256', DuplicateFinder::normalize($name).'|'.$abv.'|'.$reads);
        $found = Cache::get($key);
        if (! is_array($found)) {
            try {
                $links = $this->search->links('acheter '.$name.($abv === null ? '' : ' '.$abv.'%').' prix CHF', $type, true);
            } catch (OfferUnreadable $e) {
                return ['offers' => [], 'sites' => [], 'message' => $e->getMessage(), 'searched' => false];
            }
            // Marchands suisses d'abord : ailleurs, le prix est rarement en francs.
            usort($links, fn (string $a, string $b) => str_ends_with(self::site($b), '.ch') <=> str_ends_with(self::site($a), '.ch'));
            $found = $this->read($links, $name, $abv, $reads, $seconds);
            Cache::put($key, $found, now()->addHours(self::REMEMBER_HOURS));
        }
        // Le doute se juge sur tout ce qui a été lu, l'offre analysée comprise.
        [$all, $doubt] = $abv === null ? self::sorted($found['offers']) : [$found['offers'], null];
        $offers = array_values(array_filter($all, fn (array $o) => self::site($o['source_url']) !== $own));

        return ['offers' => $offers, 'sites' => $found['sites'], 'searched' => true,
            'message' => $doubt ?? ($offers === [] ? 'Aucun prix en francs suisses trouvé pour cette bouteille précise.' : null)];
    }

    /**
     * Degré non demandé : plusieurs degrés lus sous le même nom sont plusieurs éditions, dont rien ne dit laquelle est la bonne.
     * Un prix sans degré n'est alors pas compté non plus.
     *
     * @param  list<array<string, mixed>>  $offers
     * @return array{0: list<array<string, mixed>>, 1: ?string}
     */
    private static function sorted(array $offers): array
    {
        $degrees = array_values(array_unique(array_filter(array_column($offers, 'abv'), fn ($v) => $v !== null), SORT_REGULAR));
        sort($degrees);
        if ($degrees === []) {
            return [$offers, null];
        }
        $several = count($degrees) > 1;
        $offers = array_map(fn (array $o) => $several || $o['abv'] === null
            ? ['comparable' => false, 'doubt' => $o['abv'] === null ? 'degré non précisé' : self::percent($o['abv'])] + $o : $o, $offers);

        return [$offers, $several ? 'Plusieurs éditions portent ce nom ('.implode(', ', array_map(self::percent(...), $degrees)).') : précisez le degré pour comparer les prix.' : null];
    }

    private static function percent(float $abv): string
    {
        return rtrim(rtrim(number_format($abv, 2, ',', ''), '0'), ',').' %';
    }

    /**
     * @param  list<string>  $links
     * @return array{offers: list<array<string, mixed>>, sites: list<array{site: string, state: string}>}
     */
    private function read(array $links, string $name, ?float $abv, int $reads, int $seconds): array
    {
        $end = microtime(true) + $seconds;
        $before = $this->fetch->reads;
        $offers = $sites = [];
        foreach ($links as $url) {
            if ($this->fetch->reads - $before >= $reads || count($offers) >= self::ENOUGH || microtime(true) > $end) {
                break;
            }
            try {
                $page = $this->fetch->page($url);
                $offer = PageOffer::shape($page['html'], PageLink::parse($page['url']));
            } catch (OfferUnreadable) {
                $sites[] = ['site' => self::site($url), 'state' => 'illisible'];

                continue;
            }
            $item = count($offer['items']) === 1 && $offer['more'] === 0 ? $offer['items'][0] : null;
            // Degré absent de la fiche produit : celui que la page écrit, si elle n'en écrit qu'un.
            $written = $item === null || $item['abv'] !== null ? [] : EditionSection::degrees(PageText::extract($page['html']));
            $theirs = $item['abv'] ?? (count($written) === 1 ? $written[0] : null);
            $state = match (true) {
                $item === null || ! EditionSection::same($name, $item['name'], $abv, $theirs) => 'autre',
                $item['bundle'] => 'lot',
                $item['used'] => 'occasion',
                $item['mixed'] => 'incertain',
                $item['price_chf'] === null => 'sans-prix',
                default => 'lu',
            };
            $sites[] = ['site' => self::site($offer['url']), 'state' => $state];
            if ($state === 'lu') {
                $offers[] = [
                    'amount_chf' => $item['price_chf'], 'volume_cl' => $item['volume_cl'], 'abv' => $theirs, 'merchant' => $offer['seller'], 'source_url' => $offer['url'],
                    'observed_on' => now()->toDateString(), 'status' => $offer['status'], 'delivery_chf' => $item['delivery_chf'], 'origin' => 'engine', 'doubt' => null,
                    // Une bouteille épuisée garde son prix pour mémoire, sans compter dans la comparaison.
                    'comparable' => ! in_array($offer['status'], ['épuisée', 'arrêtée'], true),
                ];
            }
        }

        return ['offers' => $offers, 'sites' => $sites];
    }

    private static function site(string $url): string
    {
        return (string) preg_replace('/\Awww\./', '', strtolower((string) parse_url($url, PHP_URL_HOST)));
    }
}
