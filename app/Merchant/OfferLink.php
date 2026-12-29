<?php

namespace App\Merchant;

/**
 * Lien marchand collé par l'hôte (décision 0071) : contrôlé, puis réduit au marchand et à un numéro d'offre. Seuls les
 * marchands qui proposent un accès public prévu pour cela figurent ici.
 */
final readonly class OfferLink
{
    private function __construct(public string $merchant, public string $id, public string $locale, public string $url) {}

    public static function isQoqa(string $url): bool
    {
        return preg_match('/(?:\A|\.)qoqa\.ch\z/', strtolower((string) parse_url(trim($url), PHP_URL_HOST))) === 1;
    }

    public static function parse(string $url): self
    {
        $url = trim($url);
        $p = strlen($url) <= 500 && ! preg_match('/[\x00-\x20\x7F\\\\]/', $url) ? parse_url($url) : false;
        if ($p === false || ! isset($p['scheme'], $p['host'])) {
            throw new OfferUnreadable('Cette adresse n’est pas valide.');
        }
        if (strtolower($p['scheme']) !== 'https' || isset($p['user']) || isset($p['pass']) || (isset($p['port']) && $p['port'] !== 443)) {
            throw new OfferUnreadable('Seule une adresse publique en https:// peut être lue.');
        }
        $host = strtolower($p['host']);
        if ($host !== 'qoqa.ch' && ! preg_match('/\A[a-z0-9-]+\.qoqa\.ch\z/', $host)) {
            throw new OfferUnreadable('Ce site n’est pas lu automatiquement : pour l’instant, seul QoQa l’est.');
        }
        if (! preg_match('#\A/(?:(fr|de)/)?offers/([1-9]\d{0,8})(?:[-/][\w%.-]*)?/?\z#', $p['path'] ?? '', $m)) {
            throw new OfferUnreadable('Ce lien QoQa ne désigne pas une offre : ouvrez l’offre, puis copiez son adresse.');
        }

        return new self('QoQa', $m[2], $m[1] ?: 'fr', 'https://www.qoqa.ch/'.($m[1] ?: 'fr').'/offers/'.$m[2]);
    }
}
