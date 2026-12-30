<?php

namespace App\Merchant;

use App\Ai\Live\LiveText;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Recherche de pages publiques sur une bouteille (décision 0079), par l'API Tavily en formule gratuite. Seuls le nom, le type
 * et les repères d'édition de la bouteille partent, sur un geste de l'hôte. Seules les adresses trouvées servent : chaque page est ensuite lue par
 * PublicFetch, sous tous ses contrôles. Aucun réessai.
 */
class WebSearch
{
    public const URL = 'https://api.tavily.com/search';

    public const MAX_LINKS = 8;

    /** Réseaux sociaux et places de marché : ni sources fiables, ni pages lisibles. */
    private const EXCLUDED = ['facebook.com', 'instagram.com', 'youtube.com', 'tiktok.com', 'pinterest.com', 'x.com', 'reddit.com', 'amazon.com', 'amazon.fr', 'amazon.de', 'ebay.com', 'ebay.ch'];

    /** Ce qui empêche la recherche, en clair et sans rien révéler de la clé ; null si elle est prête. */
    public static function why(): ?string
    {
        return match (true) {
            self::available() => null,
            config('entretemps.ai.web_search_unlocked') === true && in_array(app()->environment(), (array) config('entretemps.ai.web_search_environments'), true) => 'Recherche sur Internet inactive : la clé Tavily manque dans le fichier .env de l’hébergement.',
            default => 'La recherche sur Internet n’est pas ouverte sur cette version.',
        };
    }

    public static function available(): bool
    {
        return config('entretemps.ai.web_search_unlocked') === true
            && in_array(app()->environment(), (array) config('entretemps.ai.web_search_environments'), true)
            && (string) config('entretemps.ai.web_search_key') !== '';
    }

    /**
     * @param  bool  $swiss  préfère les pages suisses, pour des prix en francs
     * @return list<string> adresses, dans l'ordre du moteur, une par site
     */
    public function links(string $name, ?string $type, bool $swiss = false): array
    {
        if (! self::available()) {
            throw new OfferUnreadable('La recherche sur Internet n’est pas ouverte.');
        }
        $query = LiveText::clean(trim($name.' '.$type), 250);
        if ($query === null || ! $this->take()) {
            throw new OfferUnreadable('Le nombre de recherches du mois est atteint.');
        }
        try {
            $r = Http::withToken((string) config('entretemps.ai.web_search_key'))->acceptJson()->connectTimeout(4)->timeout(10)->withoutRedirecting()->post(self::URL, [
                // « basic » : un crédit par recherche ; ni réponse rédigée, ni contenu repris du moteur.
                'query' => $query, 'search_depth' => 'basic', 'topic' => 'general', 'max_results' => self::MAX_LINKS * 2, 'auto_parameters' => false,
                'include_answer' => false, 'include_raw_content' => false, 'include_images' => false, 'exclude_domains' => self::EXCLUDED,
            ] + ($swiss ? ['country' => 'switzerland'] : []));
        } catch (ConnectionException|RequestException) {
            throw new OfferUnreadable('La recherche sur Internet n’a pas répondu.');
        }
        if (in_array($r->status(), [429, 432, 433], true)) {
            throw new OfferUnreadable('Le quota gratuit de recherches est atteint pour l’instant.');
        }
        if (in_array($r->status(), [401, 403], true)) {
            throw new OfferUnreadable('La clé de recherche est refusée : vérifiez-la sur l’hébergement.');
        }
        if (! $r->ok() || ! is_array($r->json('results'))) {
            throw new OfferUnreadable('La recherche sur Internet n’a pas abouti.');
        }
        $links = [];
        foreach ($r->json('results') as $found) {
            try {
                $link = PageLink::parse(is_array($found) && is_string($found['url'] ?? null) ? $found['url'] : '');
            } catch (OfferUnreadable) {
                continue;
            }
            if (strlen($link->url) <= 500) {
                $links[(string) preg_replace('/\Awww\./', '', $link->host)] ??= $link->url;
            }
        }

        return array_slice(array_values($links), 0, self::MAX_LINKS);
    }

    /** Frein propre à l'application, très en dessous du quota gratuit. */
    private function take(): bool
    {
        $key = 'recherche-web:'.now()->format('Y-m');
        Cache::add($key, 0, now()->addDays(40));

        return (int) Cache::increment($key) <= (int) config('entretemps.ai.web_search_monthly_max');
    }
}
