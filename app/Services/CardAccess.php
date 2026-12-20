<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\CardAccessLink;
use App\Models\CardSession;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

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
            [$new, $token] = $this->createLink($link->label);
            $this->revoke($link);
            $link->forceFill(['replaced_by_id' => $new->id])->save();
            AuditLog::record('card_link.renewed', $new);

            return [$new, $token];
        });
    }

    /** Échange un jeton contre une session. Retourne l'identifiant en clair ou null. */
    public function openSession(string $token): ?string
    {
        if (strlen($token) < 32 || strlen($token) > 128) {
            return null;
        }

        $link = CardAccessLink::query()->active()->where('token_hash', self::hash($token))->first();

        if ($link === null) {
            return null;
        }

        $sessionId = Str::random(64);

        CardSession::query()->create([
            'session_hash' => self::hash($sessionId),
            'card_access_link_id' => $link->id,
            'last_seen_at' => now(),
            'expires_at' => now()->addDays(config('entretemps.card_session_days')),
        ]);

        return $sessionId;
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

        // Durée glissante, mise à jour au plus une fois par heure.
        if ($session->last_seen_at === null || $session->last_seen_at->lt(now()->subHour())) {
            $session->forceFill([
                'last_seen_at' => now(),
                'expires_at' => now()->addDays(config('entretemps.card_session_days')),
            ])->save();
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

    public static function hash(string $value): string
    {
        return hash('sha256', $value);
    }

    private function newToken(): string
    {
        // 32 octets aléatoires, encodage base64url sans remplissage (43 caractères).
        return rtrim(strtr(base64_encode(random_bytes(32)), '+/', '-_'), '=');
    }
}
