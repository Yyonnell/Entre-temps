<?php

namespace App\Services;

use App\Mail\GuestHostLinkMail;
use App\Mail\GuestLoginLinkMail;
use App\Mail\GuestWelcomeMail;
use App\Models\AnonymousReview;
use App\Models\AuditLog;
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
use Throwable;

/**
 * Identité invitée pour Mon carnet (lot 3b, décision 0020).
 *
 * - Lien personnel : jeton aléatoire de 256 bits, envoyé par e-mail dans le fragment d'URL
 *   (#carnet=…), à usage unique et à durée limitée. Seule son empreinte est stockée.
 * - Inscription immédiate (décision 0061) : le carnet s'ouvre sans confirmation, l'adresse reste non prouvée
 *   jusqu'à l'ouverture d'un lien reçu par e-mail.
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
        self::ensureDelivery();

        $email = self::normalizeEmail($email);
        $key = 'guest-link:'.CardAccess::hash($email);

        if (RateLimiter::tooManyAttempts($key, config('entretemps.guest.links_per_email'))) {
            return false;
        }
        RateLimiter::hit($key, 15 * 60);

        $token = self::encode(random_bytes(32));
        $link = GuestLoginLink::query()->create([
            'email' => $email,
            'token_hash' => CardAccess::hash($token),
            'expires_at' => now()->addHours(self::LINK_HOURS),
        ]);
        try {
            Mail::to($email)->send(new GuestLoginLinkMail($this->urlFor($token), self::LINK_HOURS));
        } catch (Throwable $e) {
            $link->delete();

            throw $e;
        }
        // Un seul lien demandé vaut à la fois : le dernier envoyé remplace les précédents. Celui d'un hôte n'est pas touché.
        GuestLoginLink::query()->where('email', $email)->whereNull('guest_id')->whereNull('used_at')->where('id', '<', $link->getKey())->delete();

        return true;
    }

    /** Lien demandé par l'invité (mot de passe oublié) : à usage unique, 24 heures (décision 0089). */
    public const LINK_HOURS = 24;

    /** Lien envoyé par un hôte : l'invité n'est pas forcément devant son téléphone. */
    public const HOST_LINK_HOURS = 24;

    /**
     * Lien envoyé par un hôte qui répond de la personne (décision 0064) : il ouvre ce carnet, avec tout son contenu, à
     * l'adresse indiquée. Rien ne change avant son ouverture ; un nouvel envoi annule le précédent.
     *
     * @return bool false si l'adresse appartient déjà à un autre carnet
     */
    public function sendHostLink(Guest $guest, string $email): bool
    {
        self::ensureDelivery();
        $email = self::normalizeEmail($email);
        $token = self::encode(random_bytes(32));

        $link = DB::transaction(function () use ($guest, $email, $token) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->firstOrFail();
            if (Guest::query()->where('email', $email)->whereKeyNot($guest->getKey())->exists()) {
                return null;
            }
            GuestLoginLink::query()->where('guest_id', $guest->getKey())->delete();

            return GuestLoginLink::query()->create([
                'email' => $email,
                'guest_id' => $guest->getKey(),
                'token_hash' => CardAccess::hash($token),
                'expires_at' => now()->addHours(self::HOST_LINK_HOURS),
            ]);
        });
        if ($link === null) {
            return false;
        }

        try {
            Mail::to($email)->send(new GuestHostLinkMail($this->urlFor($token), self::HOST_LINK_HOURS));
        } catch (Throwable $e) {
            $link->delete();

            throw $e;
        }

        return true;
    }

    /**
     * Inscription immédiate (décision 0061) : le carnet est créé et ouvert aussitôt, sans confirmation. L'adresse
     * n'est pas prouvée : elle reste marquée comme telle, et son propriétaire reprend la main par « Mot de passe
     * oublié » (voir consume). Une adresse déjà connue n'est ni ouverte ni modifiée. Chaque essai compte, réussi ou non,
     * ce qui borne aussi la recherche d'adresses inscrites.
     *
     * @return array{0: string, 1: GuestSession}|null|false null si l'adresse a déjà un carnet, false si une limite est atteinte
     */
    public function register(string $email, string $firstName, string $password, string $accessHash): array|null|false
    {
        $email = self::normalizeEmail($email);
        if (RateLimiter::hit('guest-register:'.$accessHash, 3600) > config('entretemps.guest.registrations_per_access')
            || RateLimiter::hit('guest-register-day', 86400) > config('entretemps.guest.registrations_per_day')) {
            return false;
        }
        $hash = Hash::make($password);

        try {
            return DB::transaction(function () use ($email, $firstName, $hash) {
                if (Guest::query()->where('email', $email)->lockForUpdate()->exists()) {
                    return null;
                }
                $guest = Guest::query()->create(['uuid' => (string) Str::uuid7(), 'email' => $email, 'first_name' => $firstName]);
                $guest->credential()->create(['password' => $hash]);
                // Annoncé dans le formulaire : profil actif et visible des hôtes, réglable à tout moment.
                $guest->profile()->create(['enabled' => true, 'shared' => true]);
                AuditLog::record('guest.registered', $guest);

                return $this->openSession($guest, proven: true);
            });
        } catch (UniqueConstraintViolationException) {
            return null;
        }
    }

    /**
     * Unique e-mail de bienvenue, informatif : l'adresse n'est pas prouvée, il ne transmet donc aucun accès. Il renvoie
     * à l'adresse du site, où la carte garde ses contrôles habituels.
     */
    public function sendWelcome(Guest $guest): void
    {
        self::ensureDelivery();
        Mail::to($guest->email)->send(new GuestWelcomeMail(rtrim((string) config('app.url'), '/').'/'));
    }

    private static function ensureDelivery(): void
    {
        if (! app()->environment('local', 'testing', 'e2e') && in_array(config('mail.default'), self::NON_DELIVERING_MAILERS, true)) {
            throw new RuntimeException('Aucun envoi d’e-mail réel configuré (MAIL_MAILER).');
        }
    }

    /**
     * Consomme un lien (une seule fois, même en cas de requêtes concurrentes) et ouvre une session.
     *
     * Première preuve d'une adresse inscrite sans confirmation (décision 0061). Rien ne dit que l'auteur du carnet et
     * le propriétaire de l'adresse sont la même personne, sauf si le lien est ouvert là où ce carnet l'est déjà :
     * - même navigateur : le carnet est gardé, l'adresse devient prouvée, les autres connexions sont fermées ;
     * - ailleurs : rien n'est ouvert, montré ni effacé ; un hôte, qui connaît la personne, envoie son propre lien ou
     *   efface le carnet (décision 0064).
     *
     * @param  string|null  $held  session de carnet présentée par le navigateur qui ouvre le lien
     * @return array{0: string, 1: GuestSession}|null|false null si le lien ne vaut plus, false s'il faut passer par un hôte
     */
    public function consume(string $token, ?string $held = null): array|null|false
    {
        if (! CardAccess::isWellFormedToken($token)) {
            return null;
        }

        return DB::transaction(function () use ($token, $held) {
            $link = GuestLoginLink::query()
                ->where('token_hash', CardAccess::hash($token))
                ->whereNull('used_at')
                ->where('expires_at', '>', now())
                ->lockForUpdate()
                ->first();

            if ($link === null) {
                return null;
            }

            if ($link->guest_id !== null) {
                return $this->consumeHostLink($link);
            }

            $known = Guest::query()->where('email', $link->email)->lockForUpdate()->first();
            if ($known !== null && $known->email_verified_at === null && ! $this->holds($known, $held)) {
                // Lien non consommé : il reste valable dans le navigateur où ce carnet est ouvert.
                return false;
            }

            $link->forceFill(['used_at' => now(), 'first_name' => null, 'password' => null, 'card_session_hash' => null])->save();
            $guest = Guest::query()->whereKey($this->guestFor($link->email)->getKey())->lockForUpdate()->firstOrFail();
            AuditLog::record('guest.login_link', $guest);
            if ($guest->email_verified_at === null) {
                $closed = $this->closeOtherSessions($guest);
                $guest->forceFill(['email_verified_at' => now()])->save();
                AuditLog::record('guest.email_verified', $guest, ['closed_sessions' => $closed]);
            }

            [$sessionId, $session] = $this->openSession($guest);
            $session->forceFill(['password_until' => now()->addMinutes(self::PASSWORD_WINDOW_MINUTES)])->save();

            return [$sessionId, $session];
        });
    }

    /**
     * Lien d'un hôte : le carnet désigné est gardé en entier et passe à l'adresse qui a reçu le lien. L'ancien mot de passe
     * et toutes les connexions sont annulés.
     *
     * @return array{0: string, 1: GuestSession}|null
     */
    private function consumeHostLink(GuestLoginLink $link): ?array
    {
        $guest = Guest::query()->whereKey($link->guest_id)->lockForUpdate()->first();
        // L'adresse a pu ouvrir son propre carnet depuis l'envoi : aucune fusion.
        if ($guest === null || Guest::query()->where('email', $link->email)->whereKeyNot($guest->getKey())->lockForUpdate()->exists()) {
            return null;
        }

        $link->forceFill(['used_at' => now()])->save();
        // Les liens encore en route vers l'ancienne adresse ne servent plus.
        GuestLoginLink::query()->where('email', $guest->email)->whereKeyNot($link->getKey())->delete();
        $changed = $guest->email !== $link->email;
        $guest->forceFill(['email' => $link->email, 'email_verified_at' => now()])->save();
        GuestCredential::query()->where('guest_id', $guest->getKey())->delete();
        $closed = $this->closeOtherSessions($guest);
        AuditLog::record('guest.host_link', $guest, ['email_changed' => $changed, 'closed_sessions' => $closed]);

        [$sessionId, $session] = $this->openSession($guest);
        $session->forceFill(['password_until' => now()->addMinutes(self::PASSWORD_WINDOW_MINUTES)])->save();

        return [$sessionId, $session];
    }

    /** Ce navigateur a-t-il déjà ce carnet ouvert ? Relu sous le verrou de l'invité. */
    private function holds(Guest $guest, ?string $sessionId): bool
    {
        return $sessionId !== null && $sessionId !== '' && $guest->sessions()
            ->where('session_hash', CardAccess::hash($sessionId))->where('expires_at', '>', now())->exists();
    }

    /** Efface un carnet et tout ce qui en dépend ; les avis transmis anonymement et rattachés à lui partent aussi. */
    private function deleteNotebook(Guest $guest): void
    {
        AnonymousReview::query()->whereIn('id', $guest->tastings()->whereNotNull('anonymous_review_id')->select('anonymous_review_id'))->delete();
        $guest->delete();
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

            return $this->openSession($guest, proven: true);
        });

        if ($opened !== null) {
            RateLimiter::clear($key);
        }

        return $opened;
    }

    /**
     * Choix ou remplacement du mot de passe : dans la fenêtre ouverte par un lien e-mail ou par une connexion récente
     * avec le mot de passe (décision 0066), sinon avec l'ancien. Sous le verrou de l'invité, l'état (session encore valide, fenêtre,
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
            if (! $live->mayChoosePassword() && ($credential === null || $current === null || ! Hash::check($current, $credential->password))) {
                return false;
            }

            GuestCredential::query()->updateOrCreate(['guest_id' => $locked->getKey()], ['password' => Hash::make($password)]);
            $live->forceFill(['password_until' => null, 'authenticated_at' => null])->save();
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

    /**
     * @param  bool  $proven  mot de passe saisi à l'instant : pas redemandé pour en changer pendant quelques minutes
     * @return array{0: string, 1: GuestSession}
     */
    public function openSession(Guest $guest, bool $proven = false): array
    {
        $sessionId = Str::random(64);
        $guest->forceFill(['last_login_at' => now()])->save();

        $session = $guest->sessions()->create([
            'session_hash' => CardAccess::hash($sessionId),
            'last_seen_at' => now(),
            'authenticated_at' => $proven ? now() : null,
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
                $this->deleteNotebook($guest);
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

    /** Lien personnel de Mon carnet : il n'ouvre jamais la carte. */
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
