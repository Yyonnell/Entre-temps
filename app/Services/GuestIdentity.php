<?php

namespace App\Services;

use App\Mail\GuestLoginLinkMail;
use App\Mail\GuestWelcomeMail;
use App\Models\AnonymousReview;
use App\Models\AuditLog;
use App\Models\CardSession;
use App\Models\Guest;
use App\Models\GuestCredential;
use App\Models\GuestLoginLink;
use App\Models\GuestSession;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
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
 * - Mot de passe (lot 3f, décision 0025) : choisi ou remplacé seulement juste après l'ouverture d'un
 *   lien (preuve de l'adresse) ou avec l'ancien ; connexion par e-mail + mot de passe ensuite.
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
        return $this->deliver($email, []);
    }

    /**
     * Inscription (décision 0056) : rien n'est créé avant l'ouverture de l'unique e-mail de bienvenue. Une adresse
     * qui a déjà un mot de passe reçoit le lien de connexion habituel, sans rien changer à son carnet ; la réponse au
     * demandeur est la même. Le mot de passe choisi ne s'applique que si le lien est ouvert dans la session de carte
     * qui l'a demandé : personne ne peut préparer un carnet au nom d'autrui avec son propre mot de passe.
     */
    public function register(string $email, string $firstName, string $password, CardSession $card): bool
    {
        return $this->deliver($email, [
            'first_name' => $firstName,
            'password' => Hash::make($password),
            'card_session_hash' => $card->session_hash,
        ], $card);
    }

    /** @param  array<string, string>  $registration */
    private function deliver(string $email, array $registration, ?CardSession $card = null): bool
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
        ] + $registration);

        $minutes = (int) config('entretemps.guest.link_minutes');
        $known = GuestCredential::query()->whereHas('guest', fn ($q) => $q->where('email', $email))->exists();
        Mail::to($email)->send($card === null || $known
            ? new GuestLoginLinkMail($this->urlFor($token), $minutes)
            : new GuestWelcomeMail($this->urlFor($token, $card->link?->token_encrypted), $minutes));

        return true;
    }

    /**
     * Consomme un lien (une seule fois, même en cas de requêtes concurrentes) et ouvre une session.
     *
     * @return array{0: string, 1: GuestSession}|null
     */
    public function consume(string $token, ?CardSession $card = null): ?array
    {
        if (! CardAccess::isWellFormedToken($token)) {
            return null;
        }

        return DB::transaction(function () use ($token, $card) {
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

            [$sessionId, $session] = $this->openSession($guest);
            if (! $this->completeRegistration($link, $guest, $card)) {
                $session->forceFill(['password_until' => now()->addMinutes(self::PASSWORD_WINDOW_MINUTES)])->save();
            }
            $link->forceFill(['first_name' => null, 'password' => null, 'card_session_hash' => null])->save();

            return [$sessionId, $session];
        });
    }

    /** Applique une inscription en attente ; vrai si le mot de passe choisi est désormais celui du carnet. */
    private function completeRegistration(GuestLoginLink $link, Guest $guest, ?CardSession $card): bool
    {
        if ($link->password === null || GuestCredential::query()->where('guest_id', $guest->getKey())->exists()) {
            return false;
        }
        if ($card === null || $link->card_session_hash === null || ! hash_equals($link->card_session_hash, $card->session_hash)) {
            // Lien ouvert ailleurs : l'adresse est confirmée, le mot de passe (et le prénom) se choisissent ici.
            return false;
        }
        if ($guest->first_name === null) {
            $guest->forceFill(['first_name' => $link->first_name])->save();
        }
        GuestCredential::query()->create(['guest_id' => $guest->getKey(), 'password' => $link->password]);
        AuditLog::record('guest.registered', $guest);

        return true;
    }

    /** Durée pendant laquelle un lien ouvert permet de choisir un mot de passe sans l'ancien. */
    public const PASSWORD_WINDOW_MINUTES = 15;

    /** Essais de mot de passe au plus par adresse sur 15 minutes. */
    public const PASSWORD_ATTEMPTS = 5;

    /**
     * Connexion par e-mail et mot de passe. Même réponse (null) pour une adresse inconnue, sans mot de
     * passe ou un mauvais mot de passe ; une seule vérification d'empreinte dans tous les cas (empreinte
     * factice préétablie, même algorithme et même coût). Le compteur d'essais est incrémenté avant la
     * vérification (atomique) : la limite tient même sous requêtes concurrentes. Vérification, réécriture
     * éventuelle de l'empreinte et ouverture de la session se font sous le verrou de l'invité.
     *
     * @return array{0: string, 1: GuestSession}|null|false false si la limite d'essais est atteinte
     */
    public function loginWithPassword(string $email, string $password): array|null|false
    {
        $email = self::normalizeEmail($email);
        $key = 'guest-password:'.CardAccess::hash($email);
        if (RateLimiter::hit($key, 15 * 60) > self::PASSWORD_ATTEMPTS) {
            return false;
        }

        $opened = DB::transaction(function () use ($email, $password) {
            $guest = Guest::query()->where('email', $email)->lockForUpdate()->first();
            $credential = $guest ? GuestCredential::query()->where('guest_id', $guest->getKey())->lockForUpdate()->first() : null;
            $valid = Hash::check($password, $credential?->password ?? self::dummyHash());
            if (! $valid || $credential === null) {
                return null;
            }
            if (Hash::needsRehash($credential->password)) {
                $credential->forceFill(['password' => Hash::make($password)])->save();
            }
            AuditLog::record('guest.login_password', $guest);

            return $this->openSession($guest);
        });

        if ($opened !== null) {
            RateLimiter::clear($key);
        }

        return $opened;
    }

    /**
     * Choix ou remplacement du mot de passe : dans la fenêtre ouverte par un lien e-mail, ou avec
     * l'ancien mot de passe. Sous le verrou de l'invité, l'état (session encore valide, fenêtre,
     * empreinte actuelle) est relu avant d'écrire ; les autres connexions sont fermées dans la même
     * transaction et la fenêtre est refermée.
     */
    public function setPassword(Guest $guest, GuestSession $session, string $password, ?string $current): bool
    {
        return DB::transaction(function () use ($guest, $session, $password, $current) {
            $locked = Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $live = GuestSession::query()->whereKey($session->getKey())->where('guest_id', $guest->getKey())
                ->where('expires_at', '>', now())->lockForUpdate()->first();
            if ($locked === null || $live === null) {
                return false;
            }
            $credential = GuestCredential::query()->where('guest_id', $locked->getKey())->lockForUpdate()->first();
            $inWindow = $live->password_until !== null && $live->password_until->isFuture();
            if (! $inWindow && ($credential === null || $current === null || ! Hash::check($current, $credential->password))) {
                return false;
            }

            GuestCredential::query()->updateOrCreate(['guest_id' => $locked->getKey()], ['password' => Hash::make($password)]);
            $live->forceFill(['password_until' => null])->save();
            $closed = $this->closeOtherSessions($locked, $live);
            AuditLog::record('guest.password_set', $locked, ['closed_sessions' => $closed]);

            return true;
        });
    }

    /** Empreinte factice calculée une fois par algorithme et coût, puis seulement vérifiée. */
    private static function dummyHash(): string
    {
        $driver = (string) config('hashing.driver');
        $cost = json_encode(config("hashing.{$driver}") ?? config('hashing.bcrypt'));

        return Cache::rememberForever('guest-password-dummy:'.$driver.':'.hash('sha256', (string) $cost), fn () => Hash::make(Str::random(40)));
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
            foreach (Guest::query()->where('email', $email)->get() as $guest) {
                // Les avis transmis anonymement et rattachés à ce carnet partent avec lui.
                AnonymousReview::query()->whereIn('id', $guest->tastings()->whereNotNull('anonymous_review_id')->select('anonymous_review_id'))->delete();
                $guest->delete();
            }
        });
    }

    /** Liens expirés ou utilisés depuis plus d'un jour : purge quotidienne. */
    public function purge(): int
    {
        $links = GuestLoginLink::query()->where('expires_at', '<', now()->subDay())->delete();
        $sessions = GuestSession::query()->where('expires_at', '<', now())->delete();

        return $links + $sessions;
    }

    /** Lien Mon carnet ; avec le jeton de la carte (e-mail de bienvenue), le même lien ouvre aussi la carte. */
    public function urlFor(string $token, ?string $cardToken = null): string
    {
        $card = $cardToken === null ? '' : CardAccess::FRAGMENT_KEY.'='.$cardToken.'&';

        return rtrim((string) config('app.url'), '/').'/#'.$card.self::FRAGMENT_KEY.'='.$token;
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
