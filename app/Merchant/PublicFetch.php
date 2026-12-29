<?php

namespace App\Merchant;

use GuzzleHttp\Exception\TransferException;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;

/**
 * Lecture d'une source publique autorisée (décision 0071). L'adresse saisie par l'hôte n'est JAMAIS appelée : l'appelant
 * n'en tire qu'un identifiant, et la requête part vers un domaine figé ici. HTTPS seulement, adresses IP toutes publiques
 * et épinglées (pas de seconde résolution), aucune redirection, ni cookie, ni identifiant, ni script ; durée et taille
 * bornées.
 */
class PublicFetch
{
    public const HOSTS = ['api.qoqa.ch'];

    public const TIMEOUT_SECONDS = 8;

    public const MAX_BYTES = 512_000;

    /** @return array<string, mixed> */
    public function json(string $host, string $path): array
    {
        if (! in_array($host, self::HOSTS, true) || ! preg_match('#\A/[a-z0-9/_-]+(\?[a-z0-9=&_-]*)?\z#', $path)) {
            throw new OfferUnreadable('Ce site n’est pas lu automatiquement.');
        }
        $ips = $this->resolve($host);
        if ($ips === [] || array_filter($ips, fn (string $ip) => ! self::isPublic($ip)) !== []) {
            throw new OfferUnreadable('Le site ne répond pas à une adresse publique : lecture refusée.');
        }
        try {
            $response = Http::withUserAgent('Lecture-offre/1.0')->accept('application/json')
                ->connectTimeout(4)->timeout(self::TIMEOUT_SECONDS)->withoutRedirecting()
                ->withOptions([
                    'cookies' => false,
                    'curl' => [CURLOPT_RESOLVE => [$host.':443:'.implode(',', $ips)], CURLOPT_PROTOCOLS => CURLPROTO_HTTPS],
                    'progress' => function ($total, $done) {
                        if ($total > self::MAX_BYTES || $done > self::MAX_BYTES) {
                            throw new OfferUnreadable('La page est trop volumineuse pour être lue.');
                        }
                    },
                ])->get('https://'.$host.$path);
        } catch (ConnectionException|RequestException|TransferException) {
            throw new OfferUnreadable('Le site n’a pas répondu à temps.');
        }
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
