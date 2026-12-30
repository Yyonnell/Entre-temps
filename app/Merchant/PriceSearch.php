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
        $own = $except === null ? null : self::site($except);
        $key = 'prix-releves:'.hash('sha256', DuplicateFinder::normalize($name).'|'.$abv.'|'.$reads);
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
        $offers = array_values(array_filter($found['offers'], fn (array $o) => self::site($o['source_url']) !== $own));

        return ['offers' => $offers, 'sites' => $found['sites'], 'searched' => true,
            'message' => $offers === [] ? 'Aucun prix en francs suisses trouvé pour cette bouteille précise.' : null];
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
            $state = match (true) {
                $item === null || ! EditionSection::same($name, $item['name'], $abv, $item['abv']) => 'autre',
                $item['bundle'] => 'lot',
                $item['used'] => 'occasion',
                $item['price_chf'] === null => 'sans-prix',
                default => 'lu',
            };
            $sites[] = ['site' => self::site($offer['url']), 'state' => $state];
            if ($state === 'lu') {
                $offers[] = [
                    'amount_chf' => $item['price_chf'], 'volume_cl' => $item['volume_cl'], 'abv' => $item['abv'], 'merchant' => $offer['seller'], 'source_url' => $offer['url'],
                    'observed_on' => now()->toDateString(), 'status' => $offer['status'], 'delivery_chf' => $item['delivery_chf'], 'origin' => 'engine',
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
