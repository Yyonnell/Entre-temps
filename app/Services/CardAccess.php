<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CardAccessLink;
use App\Models\CardSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Accès invités à la carte.
 *
 * - Un lien d'accès porte un jeton aléatoire (256 bits). Seule son empreinte
 *   SHA-256 sert à la recherche ; une copie chiffrée permet de réimprimer le QR.
 * - Le jeton est transmis dans le fragment d'URL (#acces=…), jamais envoyé au
 *   serveur par le navigateur, puis échangé par POST contre une session.
 * - Chaque session reste rattachée à son lien : révoquer le lien coupe
 *   immédiatement toutes les sessions qui en sont issues.
 */
class CardAccess
{
    public const FRAGMENT_KEY = 'acces';

    /** @return array{0: CardAccessLink, 1: string} lien et jeton en clair */
    public function createLink(string $label): array
    {
        $token = $this->newToken();

        $link = CardAccessLink::query()->create([
            'uuid' => (string) Str::uuid7(),
            'label' => $label,
            'token_hash' => self::hash($token),
            'token_encrypted' => $token,
        ]);

        AuditLog::record('card_link.created', $link);

        return [$link, $token];
    }

    /** Désigne le seul QR du bar (décision 0055) ; faux si le lien vient d'être révoqué. */
    public function designateBar(CardAccessLink $link): bool
    {
        return DB::transaction(function () use ($link) {
            // Toutes les lignes sont verrouillées dans le même ordre : jamais deux QR du bar.
            $links = CardAccessLink::query()->orderBy('id')->lockForUpdate()->get();
            $target = $links->find($link->getKey());
            if ($target === null || ! $target->isActive()) {
                return false;
            }
            CardAccessLink::query()->whereKeyNot($target->getKey())->where('is_bar', true)->update(['is_bar' => false]);
            $target->forceFill(['is_bar' => true])->save();
            AuditLog::record('card_link.bar_designated', $target);

            return true;
        });
    }

    public function revoke(CardAccessLink $link): void
    {
        DB::transaction(function () use ($link) {
            if ($link->revoked_at === null) {
                $link->forceFill(['revoked_at' => now()])->save();
            }
            // Les sessions sont aussi supprimées : rien ne survit à la révocation.
            $link->sessions()->delete();
        });

        AuditLog::record('card_link.revoked', $link);
    }

    /**
     * Remplace un lien par un nouveau : l'ancien QR cesse de fonctionner.
     *
     * @return array{0: CardAccessLink, 1: string}
     */
    public function renew(CardAccessLink $link): array
    {
        return DB::transaction(function () use ($link) {
            // Verrou de ligne : deux renouvellements simultanés du même lien ne
            // peuvent pas produire deux remplaçants. Le second voit le lien révoqué.
            $locked = CardAccessLink::query()->whereKey($link->getKey())->lockForUpdate()->first();
            if ($locked === null || ! $locked->isActive()) {
                throw new LinkAlreadyRevoked;
            }

            [$new, $token] = $this->createLink($locked->label);
            $this->revoke($locked);
            $locked->forceFill(['replaced_by_id' => $new->id])->save();
            // Le QR du bar renouvelé reste le QR du bar.
            if ($locked->is_bar) {
                $this->designateBar($new);
            }
            AuditLog::record('card_link.renewed', $new);

            return [$new, $token];
        });
    }

    /**
     * Échange un jeton contre une session.
     *
     * @return array{0: string, 1: CardSession}|null identifiant en clair et session
     */
    public function openSession(string $token): ?array
    {
        if (! self::isWellFormedToken($token)) {
            return null;
        }

        $link = CardAccessLink::query()->active()->where('token_hash', self::hash($token))->first();

        if ($link === null) {
            return null;
        }

        $sessionId = Str::random(64);

        $session = CardSession::query()->create([
            'session_hash' => self::hash($sessionId),
            'card_access_link_id' => $link->id,
            'last_seen_at' => now(),
            'expires_at' => now()->addDays(config('entretemps.card_session_days')),
        ]);

        return [$sessionId, $session];
    }

    /** Retrouve une session valide dont le lien source est toujours actif. */
    public function resolveSession(?string $sessionId): ?CardSession
    {
        if ($sessionId === null || $sessionId === '') {
            return null;
        }

        $session = CardSession::query()
            ->with('link')
            ->where('session_hash', self::hash($sessionId))
            ->where('expires_at', '>', now())
            ->first();

        if ($session === null || $session->link === null || ! $session->link->isActive()) {
            return null;
        }

        // Durée glissante, mise à jour au plus une fois par heure. Le cookie est
        // alors réémis avec la même échéance (voir RequireCardSession).
        if ($session->last_seen_at === null || $session->last_seen_at->lt(now()->subHour())) {
            $session->forceFill([
                'last_seen_at' => now(),
                'expires_at' => now()->addDays(config('entretemps.card_session_days')),
            ])->save();
            $session->wasExtended = true;
        }

        return $session;
    }

    public function closeSession(?string $sessionId): void
    {
        if ($sessionId) {
            CardSession::query()->where('session_hash', self::hash($sessionId))->delete();
        }
    }

    public function urlFor(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/#'.self::FRAGMENT_KEY.'='.$token;
    }

    /**
     * Jeton canonique : exactement 43 caractères base64url, décodant 32 octets
     * et se réencodant à l'identique (aucune variante ni remplissage accepté).
     */
    public static function isWellFormedToken(string $token): bool
    {
        if (preg_match('/\A[A-Za-z0-9_-]{43}\z/', $token) !== 1) {
            return false;
        }

        $raw = base64_decode(strtr($token, '-_', '+/'), true);

        return $raw !== false && strlen($raw) === 32 && self::encode($raw) === $token;
    }

    /** Cookie de session de carte, d'échéance identique à celle de la session. */
    public function cookieFor(string $sessionId, CardSession $session): Cookie
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($session->expires_at) / 60));

        return \Illuminate\Support\Facades\Cookie::make(
            config('entretemps.card_cookie'), $sessionId, $minutes, '/', null, config('session.secure'), true, false, 'lax',
        );
    }

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    /** Jeton aléatoire au même format que les liens de carte (43 caractères base64url). */
    public static function newRandomToken(): string
    {
        return self::encode(random_bytes(32));
    }

    private function newToken(): string
    {
        // 32 octets aléatoires, encodage base64url sans remplissage (43 caractères).
        return self::encode(random_bytes(32));
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
