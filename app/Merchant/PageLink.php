<?php

namespace App\Merchant;

use App\Ai\Live\LiveText;

/** Adresse publique collée par l'hôte ou donnée par une redirection (décision 0074) : contrôlée à chaque fois, jamais élargie. */
final readonly class PageLink
{
    private function __construct(public string $url, public string $host, public string $path) {}

    public static function parse(string $url): self
    {
        $url = trim($url);
        $p = strlen($url) <= 2000 && ! preg_match('/[\x00-\x20\x7F\\\\]/', $url) ? parse_url($url) : false;
        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            throw new OfferUnreadable('Cette adresse n’est pas valide.');
        }
        if (strtolower($p['scheme']) !== 'https' || isset($p['user']) || isset($p['pass']) || (isset($p['port']) && $p['port'] !== 443)) {
            throw new OfferUnreadable('Seule une adresse publique en https:// peut être lue.');
        }
        $host = strtolower(rtrim($p['host'], '.'));
        if (preg_match('/[^\x20-\x7E]/', $host)) {
            $host = function_exists('idn_to_ascii') ? (string) idn_to_ascii($host) : '';
        }
        // Un vrai nom de domaine public : ni adresse IP, ni nom interne.
        if (! preg_match('/\A(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+(?:[a-z]{2,}|xn--[a-z0-9-]+)\z/', $host) || preg_match('/\.(?:local|localhost|internal|intranet|lan|home|corp|test|invalid|example|onion|arpa)\z/', $host)) {
            throw new OfferUnreadable('Cette adresse ne désigne pas un site public.');
        }
        $path = self::flat(self::encode(($p['path'] ?? '') === '' ? '/' : $p['path']));
        $query = isset($p['query']) ? '?'.self::encode($p['query']) : '';

        return new self('https://'.$host.$path.$query, $host, $path.$query);
    }

    /**
     * Écriture unique d'un chemin ou d'une requête : ce qui est comparé à robots.txt est exactement ce qui est demandé.
     * Un caractère ordinaire n'est jamais codé, les autres le sont toujours, en majuscules.
     */
    public static function encode(string $s): string
    {
        $s = (string) preg_replace('/%(?![0-9A-Fa-f]{2})/', '%25', $s);
        $s = (string) preg_replace_callback('/%([0-9A-Fa-f]{2})/', fn ($m) => preg_match('/[A-Za-z0-9._~-]/', $c = chr((int) hexdec($m[1]))) ? $c : strtoupper($m[0]), $s);

        return (string) preg_replace_callback("/[^A-Za-z0-9._~!$&'()*+,;=:@\/?%-]/", fn ($m) => rawurlencode($m[0]), $s);
    }

    /** « . » et « .. » résolus ici, comme le ferait le transport après le contrôle. */
    private static function flat(string $path): string
    {
        $out = [];
        $parts = explode('/', ltrim($path, '/'));
        foreach ($parts as $i => $part) {
            if ($part === '..') {
                array_pop($out);
            }
            if ($part !== '.' && $part !== '..') {
                $out[] = $part;
            } elseif ($i === count($parts) - 1) {
                $out[] = '';
            }
        }

        // Barres de tête réduites à une seule, comme dans la requête envoyée.
        return '/'.ltrim(implode('/', $out), '/');
    }

    /** Adresse d'une redirection, absolue ou relative ; elle repasse ensuite par parse(). */
    public static function resolve(self $from, string $location): string
    {
        return match (true) {
            $location === '' => throw new OfferUnreadable('Ce lien ne mène à aucune page.'),
            str_starts_with($location, '//') => 'https:'.$location,
            str_starts_with($location, '/') => 'https://'.$from->host.$location,
            preg_match('/\A[a-z][a-z0-9+.-]*:/i', $location) === 1 => $location,
            default => 'https://'.$from->host.preg_replace('#[^/]*\z#', '', (string) strtok($from->path, '?')).$location,
        };
    }

    /** Nom plausible écrit dans l'adresse (« /rhum-exemple-12-ans-70cl ») : proposé, à confirmer. */
    public static function guess(string $url): ?string
    {
        $path = rawurldecode((string) parse_url(trim($url), PHP_URL_PATH));
        foreach (array_reverse(array_filter(explode('/', $path))) as $segment) {
            $s = (string) preg_replace('/\.(?:html?|php|aspx?)\z/i', '', $segment);
            $words = array_values(array_filter(preg_split('/[-_+\s]+/u', $s) ?: [], fn ($w) => $w !== '' && ! preg_match('/\A(?:\d{5,}|p\d+|sku.*)\z/i', $w)));
            if (count(array_filter($words, fn ($w) => preg_match('/\p{L}{3,}/u', $w))) >= 2) {
                return LiveText::clean(mb_strtoupper(mb_substr($t = implode(' ', $words), 0, 1)).mb_substr($t, 1), 200);
            }
        }

        return null;
    }
}
