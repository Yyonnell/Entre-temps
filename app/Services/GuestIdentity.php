<?php

namespace App\Services;

use App\Mail\GuestLoginLinkMail;
use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\GuestLoginLink;
use App\Models\GuestSession;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\HttpFoundation\Cookie as HttpCookie;

/**
 * Identité invitée pour Mon carnet (lot 3b, décision 0020).
 *
 * - Lien personnel : jeton aléatoire de 256 bits, envoyé par e-mail dans le fragment d'URL
 *   (#carnet=…), à usage unique et à durée limitée. Seule son empreinte est stockée.
 * - L'invité n'est créé qu'à l'ouverture du lien : une adresse jamais confirmée ne laisse
 *   qu'un lien expiré, purgé ensuite.
 * - La réponse à une demande de lien est identique que l'adresse soit connue ou non.
 * - L'identification ne donne jamais accès à la carte : la session de carte reste exigée.
 */
class GuestIdentity
{
    public const FRAGMENT_KEY = 'carnet';

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    /** Transports qui n'envoient rien (jeton écrit en clair dans un journal ou gardé en mémoire). */
    public const NON_DELIVERING_MAILERS = ['log', 'array'];

    /**
     * Envoie un lien de connexion. Retourne false si la limite par adresse est atteinte (rien n'est envoyé).
     *
     * @throws RuntimeException si aucun transport réel n'est configuré hors environnements d'essai
     */
    public function sendLink(string $email): bool
    {
        if (! app()->environment('local', 'testing', 'e2e') && in_array(config('mail.default'), self::NON_DELIVERING_MAILERS, true)) {
            throw new RuntimeException('Aucun envoi d’e-mail réel configuré (MAIL_MAILER).');
        }

        $email = self::normalizeEmail($email);
        $key = 'guest-link:'.CardAccess::hash($email);

        if (RateLimiter::tooManyAttempts($key, config('entretemps.guest.links_per_email'))) {
            return false;
        }
        RateLimiter::hit($key, 15 * 60);

        $token = self::encode(random_bytes(32));
        GuestLoginLink::query()->create([
            'email' => $email,
            'token_hash' => CardAccess::hash($token),
            'expires_at' => now()->addMinutes(config('entretemps.guest.link_minutes')),
        ]);

        Mail::to($email)->send(new GuestLoginLinkMail($this->urlFor($token), (int) config('entretemps.guest.link_minutes')));

        return true;
    }

    /**
     * Consomme un lien (une seule fois, même en cas de requêtes concurrentes) et ouvre une session.
     *
     * @return array{0: string, 1: GuestSession}|null
     */
    public function consume(string $token): ?array
    {
        if (! CardAccess::isWellFormedToken($token)) {
            return null;
        }

        return DB::transaction(function () use ($token) {
            $link = GuestLoginLink::query()
                ->where('token_hash', CardAccess::hash($token))
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($link === null) {
                return null;
            }

            $link->forceFill(['used_at' => now()])->save();
            $guest = $this->guestFor($link->email);
            AuditLog::record('guest.login_link', $guest);

            return $this->openSession($guest);
        });
    }

    /** @return array{0: string, 1: GuestSession} */
    public function openSession(Guest $guest): array
    {
        $sessionId = Str::random(64);
        $guest->forceFill(['last_login_at' => now()])->save();

        $session = $guest->sessions()->create([
            'session_hash' => CardAccess::hash($sessionId),
            'last_seen_at' => now(),
            'expires_at' => now()->addDays(config('entretemps.guest.session_days')),
        ]);

        return [$sessionId, $session];
    }

    public function resolveSession(?string $sessionId): ?GuestSession
    {
        if ($sessionId === null || $sessionId === '') {
            return null;
        }

        $session = GuestSession::query()
            ->with('guest')
            ->where('session_hash', CardAccess::hash($sessionId))
            ->where('expires_at', '>', now())
            ->first();

        if ($session === null || $session->guest === null) {
            return null;
        }

        if ($session->last_seen_at === null || $session->last_seen_at->lt(now()->subHour())) {
            $session->forceFill([
                'last_seen_at' => now(),
                'expires_at' => now()->addDays(config('entretemps.guest.session_days')),
            ])->save();
            $session->wasExtended = true;
        }

        return $session;
    }

    public function closeSession(?string $sessionId): void
    {
        if ($sessionId) {
            GuestSession::query()->where('session_hash', CardAccess::hash($sessionId))->delete();
        }
    }

    /** Ferme toutes les sessions de l'invité sauf, le cas échéant, celle indiquée. */
    public function closeOtherSessions(Guest $guest, ?GuestSession $keep = null): int
    {
        return $guest->sessions()->when($keep, fn ($q) => $q->whereKeyNot($keep->getKey()))->delete();
    }

    /**
     * Efface un invité (à sa demande ou par Lionel) : adresse, sessions, appareils et tous les liens
     * de cette adresse, en une transaction. Les liens sont supprimés d'abord et sous verrou : un lien
     * en cours d'ouverture se termine avant, puis l'invité qu'il a pu recréer est effacé (recherche
     * par adresse) ; ouvert après, il n'existe plus.
     */
    public function erase(string $email): void
    {
        $email = self::normalizeEmail($email);

        DB::transaction(function () use ($email) {
            GuestLoginLink::query()->where('email', $email)->lockForUpdate()->get();
            GuestLoginLink::query()->where('email', $email)->delete();
            Guest::query()->where('email', $email)->get()->each->delete();
        });
    }

    /** Liens expirés ou utilisés depuis plus d'un jour : purge quotidienne. */
    public function purge(): int
    {
        $links = GuestLoginLink::query()->where('expires_at', '<', now()->subDay())->delete();
        $sessions = GuestSession::query()->where('expires_at', '<', now())->delete();

        return $links + $sessions;
    }

    public function urlFor(string $token): string
    {
        return rtrim((string) config('app.url'), '/').'/#'.self::FRAGMENT_KEY.'='.$token;
    }

    public function cookieFor(string $sessionId, GuestSession $session): HttpCookie
    {
        $minutes = max(1, (int) ceil(now()->diffInSeconds($session->expires_at) / 60));

        return Cookie::make(config('entretemps.guest.cookie'), $sessionId, $minutes, '/', null, config('session.secure'), true, false, 'lax');
    }

    public function forgetCookie(): HttpCookie
    {
        return Cookie::forget(config('entretemps.guest.cookie'));
    }

    private function guestFor(string $email): Guest
    {
        $existing = Guest::query()->where('email', $email)->first();
        if ($existing) {
            return $existing;
        }

        try {
            $guest = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => $email]);
            AuditLog::record('guest.created', $guest);

            return $guest;
        } catch (UniqueConstraintViolationException) {
            return Guest::query()->where('email', $email)->firstOrFail();
        }
    }

    private static function encode(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }
}
