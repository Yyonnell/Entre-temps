<?php

namespace App\Merchant;

use GuzzleHttp\Exception\TransferException;
use GuzzleHttp\Handler\CurlHandler;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * Lecture d'une page publique sur geste de l'hôte (décisions 0071 et 0074). HTTPS seulement, adresses IP toutes
 * publiques et épinglées (pas de seconde résolution), connexion directe par cURL sans aucun proxy, adresse jointe revérifiée ; chaque redirection repasse tous les contrôles ; ni cookie, ni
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

    /** Pages web réellement demandées (hors robots.txt et redirections), pour borner une recherche sur plusieurs sites. */
    public int $reads = 0;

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
            $this->reads++;
            $response = $this->get($link->url, $link->host, 'text/html,application/xhtml+xml', self::MAX_PAGE_BYTES);
            if ($response->redirect()) {
                $this->reads--;
                $url = PageLink::resolve($link, (string) $response->header('Location'));

                continue;
            }

            return ['url' => $link->url, 'html' => $this->html($response)];
        }
        throw new OfferUnreadable('Ce lien mène à trop de redirections.');
    }

    /** Photo publiée par une page déjà lue : mêmes contrôles à chaque redirection, type d'image exigé, taille bornée. */
    public function image(string $url): string
    {
        $robots = [];
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            $link = PageLink::parse($url);
            $robots[$link->host] ??= $this->robots($link->host);
            if (! Robots::allows($robots[$link->host], $link->path)) {
                throw new OfferUnreadable('Ce site demande que cette image ne soit pas lue automatiquement.');
            }
            $response = $this->get($link->url, $link->host, 'image/webp,image/jpeg,image/png', self::MAX_PAGE_BYTES);
            if ($response->redirect()) {
                $url = PageLink::resolve($link, (string) $response->header('Location'));

                continue;
            }
            if (! $response->ok() || preg_match('#\Aimage/(?:jpeg|png|webp)\b#i', (string) $response->header('Content-Type')) !== 1 || $response->header('Content-Encoding') !== '') {
                throw new OfferUnreadable('Cette image n’est pas lisible.');
            }

            return $response->body();
        }
        throw new OfferUnreadable('Cette image mène à trop de redirections.');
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

    /**
     * Consignes du site. Seule une absence confirmée (404 ou 410) vaut « rien d'interdit » ; une redirection est suivie sous
     * les mêmes contrôles ; toute autre réponse laisse les consignes inconnues, et la page n'est pas lue.
     */
    private function robots(string $host): string
    {
        $url = 'https://'.$host.'/robots.txt';
        for ($i = 0; $i <= self::MAX_REDIRECTS; $i++) {
            $link = PageLink::parse($url);
            $response = $this->get($link->url, $link->host, 'text/plain', self::MAX_BYTES);
            if (in_array($response->status(), [301, 302, 303, 307, 308], true)) {
                $url = PageLink::resolve($link, (string) $response->header('Location'));

                continue;
            }
            if (in_array($response->status(), [404, 410], true)) {
                return '';
            }
            $body = $response->body();
            // Une page web servie à la place du fichier ne dit rien des consignes.
            if ($response->status() !== 200 || $response->header('Content-Encoding') !== '' || preg_match('/\A(?:\xEF\xBB\xBF)?\s*</', $body)
                || str_contains(strtolower((string) $response->header('Content-Type')), 'html')) {
                break;
            }

            return mb_scrub($body, 'UTF-8');
        }
        throw new OfferUnreadable('Les règles de lecture de ce site n’ont pas pu être vérifiées : la page n’est pas lue.');
    }

    /** Une requête, et une seule, vers des adresses contrôlées et épinglées. */
    private function get(string $url, string $host, string $accept, int $max): Response
    {
        $ips = $this->resolve($host);
        if ($ips === [] || array_filter($ips, fn (string $ip) => ! self::isPublic($ip)) !== []) {
            throw new OfferUnreadable('Le site ne répond pas à une adresse publique : lecture refusée.');
        }

        return $this->send($url, $host, $ips, $accept, $max);
    }

    /** @param  list<string>  $ips  adresses publiques déjà contrôlées */
    protected function send(string $url, string $host, array $ips, string $accept, int $max): Response
    {
        try {
            // Transport imposé : le client par défaut pourrait choisir un autre transport, qui ignorerait l'épinglage.
            $response = Http::setHandler($this->transport())->withUserAgent(self::AGENT)->accept($accept)->withHeaders(['Accept-Encoding' => 'identity', 'Accept-Language' => 'fr-CH,fr;q=0.9,de;q=0.6,en;q=0.5'])
                ->connectTimeout(4)->timeout(self::TIMEOUT_SECONDS)->withoutRedirecting()->withOptions(self::options($host, $ips, $max))->get($url);
        } catch (ConnectionException|RequestException|TransferException) {
            throw new OfferUnreadable('Le site n’a pas répondu à temps, ou sa réponse est trop volumineuse.');
        }
        if (! in_array($this->peer($response), $ips, true)) {
            throw new OfferUnreadable('La connexion au site n’a pas pu être vérifiée : lecture refusée.');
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
            // Vide : aucun proxy, même déclaré dans l'environnement ; il résoudrait le nom à notre place.
            'proxy' => '',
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

    /** cURL direct, seul transport qui respecte l'épinglage ; absent de l'hébergement : aucune lecture. */
    protected function transport(): callable
    {
        if (! function_exists('curl_exec') || ! defined('CURLOPT_RESOLVE')) {
            throw new OfferUnreadable('L’hébergement ne permet pas de lire un lien en sécurité.');
        }

        return new CurlHandler;
    }

    /** Adresse réellement jointe, selon cURL ; inconnue : la réponse est refusée. */
    protected function peer(Response $response): ?string
    {
        $ip = $response->handlerStats()['primary_ip'] ?? null;

        return is_string($ip) && $ip !== '' ? $ip : null;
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
