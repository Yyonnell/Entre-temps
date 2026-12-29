<?php

namespace App\Merchant;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Lecture d'une page publique sur geste de l'hôte (décisions 0071 et 0074). HTTPS seulement, adresses IP toutes
 * publiques et épinglées (pas de seconde résolution) ; chaque redirection repasse tous les contrôles ; ni cookie, ni
 * identifiant, ni script ; durée et taille bornées ; robots.txt respecté. Interface (json) : domaine figé ici.
 */
class PublicFetch
{
    public const HOSTS = ['api.qoqa.ch'];

    public const TIMEOUT_SECONDS = 8;

    public const MAX_BYTES = 512_000;

    public const MAX_PAGE_BYTES = 3_000_000;

    public const MAX_REDIRECTS = 3;

    /** Nom honnête et générique : aucune donnée personnelle. */
    public const AGENT = 'Lecture-offre/1.0';

    /** @return array<string, mixed> */
    public function json(string $host, string $path): array
    {
        if (! in_array($host, self::HOSTS, true) || ! preg_match('#\A/[a-z0-9/_-]+(\?[a-z0-9=&_-]*)?\z#', $path)) {
            throw new OfferUnreadable('Ce site n’est pas lu automatiquement.');
        }
        $response = $this->get('https://'.$host.$path, $host, 'application/json', self::MAX_BYTES);
        if ($response->status() === 429) {
            throw new OfferUnreadable('Trop de lectures en peu de temps : réessayez dans une minute.');
        }
        if ($response->status() === 404) {
            throw new OfferUnreadable('Cette offre n’existe plus ou n’est pas publique.');
        }
        if (! $response->ok()) {
            throw new OfferUnreadable('Le site n’a pas permis la lecture de cette offre.');
        }
        $body = $response->body();
        $data = strlen($body) <= self::MAX_BYTES ? json_decode($body, true) : null;
        if (! is_array($data)) {
            throw new OfferUnreadable('La réponse du site n’est pas lisible.');
        }

        return $data;
    }

    /**
     * Page publique quelconque : adresse contrôlée, puis chaque redirection contrôlée de la même façon.
     *
     * @return array{url: string, html: string}
     */
    public function page(string $url): array
    {
        $robots = [];
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            $link = PageLink::parse($url);
            $robots[$link->host] ??= $this->robots($link->host);
            if (! Robots::allows($robots[$link->host], $link->path)) {
                throw new OfferUnreadable('Ce site demande que cette page ne soit pas lue automatiquement.');
            }
            $response = $this->get($link->url, $link->host, 'text/html,application/xhtml+xml', self::MAX_PAGE_BYTES);
            if ($response->redirect()) {
                $url = PageLink::resolve($link, (string) $response->header('Location'));

                continue;
            }

            return ['url' => $link->url, 'html' => $this->html($response)];
        }
        throw new OfferUnreadable('Ce lien mène à trop de redirections.');
    }

    private function html(Response $response): string
    {
        $status = $response->status();
        if (in_array($status, [404, 410], true)) {
            throw new OfferUnreadable('Cette page n’existe plus ou n’est pas publique.');
        }
        if (! $response->ok()) {
            throw new OfferUnreadable('Le site n’a pas permis la lecture de cette page.');
        }
        $type = strtolower((string) $response->header('Content-Type'));
        if (! str_contains($type, 'html') || $response->header('Content-Encoding') !== '') {
            throw new OfferUnreadable('Ce lien ne mène pas à une page lisible.');
        }
        $body = $response->body();
        if (preg_match('/charset=["\']?\s*(iso-8859-1|windows-1252|iso-8859-15)/i', $type.' '.substr($body, 0, 2000), $m)) {
            $body = mb_convert_encoding($body, 'UTF-8', $m[1]);
        }

        return mb_scrub($body, 'UTF-8');
    }

    /** Consignes du site ; absentes : lecture permise ; refusées ou en panne : on s'abstient. */
    private function robots(string $host): string
    {
        $response = $this->get('https://'.$host.'/robots.txt', $host, 'text/plain', self::MAX_BYTES);
        $status = $response->status();
        if (in_array($status, [401, 403, 429], true) || $status >= 500) {
            throw new OfferUnreadable('Le site n’a pas permis la lecture de cette page.');
        }

        return $response->ok() ? mb_scrub($response->body(), 'UTF-8') : '';
    }

    /** Une requête, et une seule, vers des adresses contrôlées et épinglées. */
    private function get(string $url, string $host, string $accept, int $max): Response
    {
        $ips = $this->resolve($host);
        if ($ips === [] || array_filter($ips, fn (string $ip) => ! self::isPublic($ip)) !== []) {
            throw new OfferUnreadable('Le site ne répond pas à une adresse publique : lecture refusée.');
        }
        try {
            $response = Http::withUserAgent(self::AGENT)->accept($accept)->withHeaders(['Accept-Encoding' => 'identity', 'Accept-Language' => 'fr-CH,fr;q=0.9,de;q=0.6,en;q=0.5'])
                ->connectTimeout(4)->timeout(self::TIMEOUT_SECONDS)->withoutRedirecting()->withOptions(self::options($host, $ips, $max))->get($url);
        } catch (ConnectionException|RequestException|TransferException) {
            throw new OfferUnreadable('Le site n’a pas répondu à temps, ou sa réponse est trop volumineuse.');
        }
        if (strlen($response->body()) > $max) {
            throw new OfferUnreadable('La page est trop volumineuse pour être lue.');
        }

        return $response;
    }

    /**
     * Options de transport, contrôlées telles quelles par un essai : une option refusée par le client HTTP lèverait
     * une erreur à chaque lecture réelle, que des réponses fictives ne montrent pas.
     *
     * @param  list<string>  $ips
     * @return array<string, mixed>
     */
    public static function options(string $host, array $ips, int $max): array
    {
        return [
            'cookies' => false,
            'protocols' => ['https'],
            'decode_content' => false,
            'curl' => [CURLOPT_RESOLVE => [$host.':443:'.implode(',', $ips)]],
            'progress' => function ($total, $done) use ($max) {
                if ($total > $max || $done > $max) {
                    throw new OfferUnreadable('La page est trop volumineuse pour être lue.');
                }
            },
        ];
    }

    /** @return list<string> */
    protected function resolve(string $host): array
    {
        return array_values(gethostbynamel($host) ?: []);
    }

    /** Ni réseau privé, ni boucle locale, ni lien local (métadonnées d'hébergeur), ni plage réservée. */
    public static function isPublic(string $ip): bool
    {
        return filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_GLOBAL_RANGE) !== false;
    }
}
