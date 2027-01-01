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

    /** Un même nom n'est pas recherché deux fois dans la journée ; une recherche vaine est reprise plus tôt. */
    public const REMEMBER_HOURS = 12;

    public const REMEMBER_VAIN_HOURS = 1;

    /** Seconde recherche, seulement si la première n'a donné aucun prix comparable (décision 0086) : pages et temps en plus. */
    public const MORE_READS = 3;

    public const MORE_SECONDS = 8;

    /** Pourquoi une page trouvée n'a pas donné de prix, en clair. */
    private const WHY = ['autre' => 'autre bouteille', 'liste' => 'page de plusieurs produits', 'edition' => 'autre degré', 'degre' => 'degré non précisé par le vendeur',
        'lot' => 'lot ou coffret', 'occasion' => 'occasion', 'incertain' => 'conditions de vente contradictoires', 'sans-prix' => 'aucun prix en francs publié', 'epuisee' => 'épuisée', 'illisible' => 'lecture impossible ou refusée par le site'];

    public function __construct(private WebSearch $search, private PublicFetch $fetch) {}

    /**
     * @param  bool  $again  une seconde recherche, autrement formulée, si la première est vaine
     * @param  ?int  $volume  format attesté, en cl : il précise la seconde recherche ; inconnu, aucun format n'est supposé
     * @param  ?string  $except  page de l'offre analysée : son prix est celui à juger, pas un comparable
     * @return array{offers: list<array<string, mixed>>, sites: list<array{site: string, state: string}>, message: ?string, searched: bool}
     */
    public function find(string $name, ?string $type = null, ?float $abv = null, ?string $except = null, int $reads = self::READS, int $seconds = self::SECONDS, bool $again = false, ?int $volume = null): array
    {
        $abv ??= OfferText::abv($name);
        $own = $except === null ? null : self::site($except);
        $key = 'prix-verifies:'.hash('sha256', DuplicateFinder::normalize($name).'|'.$abv.'|'.$reads);
        // Ce que l'hôte verra : le doute se juge sur tout ce qui a été lu, l'offre analysée comprise, qui n'est pas un comparable.
        $shown = function (array $found) use ($abv, $own): array {
            [$all, $doubt] = $abv === null ? self::sorted($found['offers']) : [$found['offers'], null];

            return [array_values(array_filter($all, fn (array $o) => self::site($o['source_url']) !== $own)), $doubt];
        };
        $compared = fn (array $offers) => array_filter($offers, fn (array $o) => $o['comparable']) !== [];
        $keep = fn (string $key, array $f) => Cache::put($key, $f, now()->addHours($compared($f['offers']) ? self::REMEMBER_HOURS : self::REMEMBER_VAIN_HOURS));
        $degree = $abv === null ? '' : ' '.$abv.'%';
        $found = Cache::get($key);
        if (! is_array($found)) {
            try {
                $found = $this->read(self::ranked($this->search->links('acheter '.$name.$degree.' prix CHF', $type, true), $name), $name, $abv, $reads, $seconds);
            } catch (OfferUnreadable $e) {
                return ['offers' => [], 'sites' => [], 'message' => $e->getMessage(), 'searched' => false];
            }
            $keep($key, $found);
        }
        [$offers, $doubt] = $shown($found);
        // Seconde recherche si aucun prix d'un AUTRE marchand n'est comparable. Plusieurs degrés sous ce nom : elle n'y changerait
        // rien, c'est à l'hôte de préciser le sien. Gardée à part : le marchand mis de côté dépend de l'offre analysée.
        if ($again && $doubt === null && ! $compared($offers)) {
            $second = $key.':2:'.$volume;
            $more = Cache::get($second);
            if (! is_array($more)) {
                // Beaucoup de boutiques suisses écrivent en allemand ; les sites déjà lus ne sont pas redemandés.
                try {
                    $seen = array_column($found['sites'], 'site');
                    $links = array_filter($this->search->links($name.$degree.($volume === null ? '' : " {$volume}cl").' kaufen Schweiz Shop', $type, true), fn (string $u) => ! in_array(self::site($u), $seen, true));
                    $more = $this->read(self::ranked(array_values($links), $name), $name, $abv, self::MORE_READS, self::MORE_SECONDS);
                    $keep($second, $more);
                } catch (OfferUnreadable) {
                    // La première recherche reste le résultat.
                    $more = ['offers' => [], 'sites' => []];
                }
            }
            $known = array_column($found['offers'], 'source_url');
            $found = ['offers' => [...$found['offers'], ...array_filter($more['offers'], fn (array $o) => ! in_array($o['source_url'], $known, true))],
                'sites' => array_values(array_unique([...$found['sites'], ...$more['sites']], SORT_REGULAR))];
            [$offers, $doubt] = $shown($found);
        }

        return ['offers' => $offers, 'sites' => $found['sites'], 'searched' => true,
            'message' => $doubt ?? ($offers === [] ? 'Aucun prix en francs suisses trouvé pour cette bouteille précise.'.self::discarded($found['sites']) : null)];
    }

    /**
     * Marchands suisses d'abord : ailleurs, le prix est rarement en francs. Puis les adresses qui portent le nom cherché.
     *
     * @param  list<string>  $links
     * @return list<string>
     */
    private static function ranked(array $links, string $name): array
    {
        $words = WebSearch::words($name);
        usort($links, fn (string $a, string $b) => [str_ends_with(self::site($b), '.ch'), WebSearch::score($b, $words)] <=> [str_ends_with(self::site($a), '.ch'), WebSearch::score($a, $words)]);

        return $links;
    }

    /**
     * Pages trouvées puis écartées : combien, et pourquoi.
     *
     * @param  list<array{site: string, state: string}>  $sites
     */
    private static function discarded(array $sites): string
    {
        $why = array_count_values(array_map(fn (array $s) => self::WHY[$s['state']] ?? 'écartée', array_filter($sites, fn (array $s) => $s['state'] !== 'lu')));
        arsort($why);

        return $why === [] ? '' : ' '.array_sum($why).(array_sum($why) > 1 ? ' pages trouvées mais écartées : ' : ' page trouvée mais écartée : ').implode(', ', array_map(fn (string $w, int $n) => "{$w} ({$n})", array_keys($why), $why)).'.';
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
                $item === null => 'liste',
                ! EditionSection::same($name, $item['name'], null, null) && ! EditionSection::same($name, $item['name'], $abv, $theirs) => 'autre',
                ! EditionSection::same($name, $item['name'], $abv, $theirs) => $theirs === null ? 'degre' : 'edition',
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
                    'observed_on' => now()->toDateString(), 'status' => $offer['status'], 'delivery_chf' => $item['delivery_chf'], 'origin' => 'engine', 'doubt' => null, 'image' => $offer['image'] ?? null,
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
