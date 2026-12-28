<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\CardSession;
use App\Models\Guest;
use App\Models\GuestSession;
use App\Services\GuestIdentity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Identité invitée « Mon carnet » (lot 3b, décision 0020).
 *
 * - Demande de lien et connexion par mot de passe : session de carte exigée.
 * - Ouverture du lien reçu : possible sur un nouvel appareil sans session de carte ; elle
 *   n'ouvre jamais la carte, qui reste soumise à son propre lien d'accès. Elle permet, pendant
 *   quelques minutes, de choisir un mot de passe (première connexion ou mot de passe oublié).
 * - Pas de clé d'accès (passkey) pour les invités (décision 0025, choix de Lionel).
 */
class GuestIdentityController extends Controller
{
    public function __construct(private readonly GuestIdentity $identity) {}

    public function show(Request $request): JsonResponse
    {
        $session = $this->identity->resolveSession($request->cookie(config('entretemps.guest.cookie')));

        if ($session === null) {
            return response()->json(['identified' => false]);
        }

        $response = response()->json(['identified' => true] + $this->present($session->guest, $session));

        return $session->wasExtended ? $response->withCookie($this->identity->cookieFor((string) $request->cookie(config('entretemps.guest.cookie')), $session)) : $response;
    }

    public function requestLink(Request $request): JsonResponse
    {
        $data = $request->validate(['email' => ['required', 'string', 'email:strict', 'max:254']], [
            'email.*' => 'Adresse e-mail invalide.',
        ]);

        try {
            $this->identity->sendLink($data['email']);
        } catch (Throwable $e) {
            Log::warning('Envoi du lien Mon carnet impossible : '.$e::class);

            return response()->json(['error' => 'mail_unavailable'], 503);
        }

        // Réponse identique que l'adresse soit connue, nouvelle ou limitée.
        return response()->json(['ok' => true]);
    }

    public function consume(Request $request): JsonResponse
    {
        $token = $request->input('token');
        $opened = is_string($token) ? $this->identity->consume($token, $request->cookie(config('entretemps.guest.cookie'))) : null;

        if ($opened === null) {
            return response()->json(['error' => 'invalid_link'], 401);
        }

        if ($opened === false) {
            return response()->json(['error' => 'ask_host'], 409);
        }

        [$sessionId, $session] = $opened;
        $this->closePrevious($request, $session);

        return response()->json(['identified' => true] + $this->present($session->guest, $session))
            ->withCookie($this->identity->cookieFor($sessionId, $session));
    }

    /** Preuve facultative de l'adresse, depuis le carnet ouvert : le lien part à l'adresse du carnet, jamais ailleurs. */
    public function confirmEmail(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        if ($guest->email_verified_at !== null) {
            return response()->json(['ok' => true]);
        }
        try {
            $sent = $this->identity->sendLink($guest->email);
        } catch (Throwable $e) {
            Log::warning('Envoi du lien Mon carnet impossible : '.$e::class);

            return response()->json(['error' => 'mail_unavailable'], 503);
        }

        return $sent ? response()->json(['ok' => true]) : response()->json(['error' => 'too_many_attempts'], 429);
    }

    /** Inscription (décision 0061) : carnet ouvert aussitôt ; l'e-mail de bienvenue est informatif et ne bloque rien. */
    public function register(Request $request): JsonResponse
    {
        $data = $request->validate([
            'first_name' => ['required', 'string', 'max:60', 'regex:/\A[\p{L}\p{M}][\p{L}\p{M} .\'’-]*\z/u'],
            'email' => ['required', 'string', 'email:strict', 'max:254'],
            'password' => ['required', 'string', 'max:200', 'confirmed', Password::min(10)],
        ], [
            'first_name.*' => 'Prénom invalide (lettres seulement).',
            'email.*' => 'Adresse e-mail invalide.',
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
            'password.min' => 'Au moins 10 caractères.',
            'password.*' => 'Mot de passe invalide.',
        ]);

        $card = $request->attributes->get('card_session');
        // Sans accès à la carte, l'inscription passe par une dégustation rejointe (décision 0062).
        $access = $card instanceof CardSession ? $card->session_hash : $request->attributes->get('event_session');
        abort_unless(is_string($access), 401);
        $opened = $this->identity->register($data['email'], trim($data['first_name']), $data['password'], $access);
        if ($opened === false) {
            return response()->json(['error' => 'too_many_attempts'], 429);
        }
        if ($opened === null) {
            throw ValidationException::withMessages(['email' => 'Cette adresse a déjà un carnet. Connecte-toi, ou utilise « Mot de passe oublié ? ».']);
        }

        [$sessionId, $session] = $opened;
        $this->closePrevious($request, $session);
        $guest = $session->guest;
        defer(function () use ($guest) {
            try {
                $this->identity->sendWelcome($guest);
            } catch (Throwable $e) {
                Log::warning('Envoi du message de bienvenue impossible : '.$e::class);
            }
        });

        return response()->json(['identified' => true] + $this->present($guest, $session), 201)
            ->withCookie($this->identity->cookieFor($sessionId, $session));
    }

    public function loginWithPassword(Request $request): JsonResponse
    {
        $data = $request->validate([
            'email' => ['required', 'string', 'max:254'],
            'password' => ['required', 'string', 'max:200'],
        ], ['*' => 'Adresse e-mail ou mot de passe incorrect.']);

        $opened = $this->identity->loginWithPassword($data['email'], $data['password']);
        if ($opened === false) {
            return response()->json(['error' => 'too_many_attempts'], 429);
        }
        if ($opened === null) {
            throw ValidationException::withMessages(['password' => 'Adresse e-mail ou mot de passe incorrect.']);
        }

        [$sessionId, $session] = $opened;
        $this->closePrevious($request, $session);

        return response()->json(['identified' => true] + $this->present($session->guest, $session))
            ->withCookie($this->identity->cookieFor($sessionId, $session));
    }

    public function setPassword(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $session = $request->attributes->get('guest_session');
        abort_unless($session instanceof GuestSession, 401);
        $data = $request->validate([
            'password' => ['required', 'string', 'max:200', 'confirmed', Password::min(10)],
            'current_password' => ['nullable', 'string', 'max:200'],
        ], [
            'password.confirmed' => 'Les deux mots de passe ne correspondent pas.',
            'password.min' => 'Au moins 10 caractères.',
            'password.*' => 'Mot de passe invalide.',
        ]);

        if (! $this->identity->setPassword($guest, $session, $data['password'], $data['current_password'] ?? null)) {
            throw ValidationException::withMessages(['current_password' => 'Mot de passe actuel incorrect. Sinon, demande un lien par e-mail.']);
        }

        return response()->json(['identified' => true] + $this->present($guest->refresh(), $session->refresh()));
    }

    public function logout(Request $request): JsonResponse
    {
        $this->identity->closeSession($request->cookie(config('entretemps.guest.cookie')));

        return response()->json(['ok' => true])->withCookie($this->identity->forgetCookie());
    }

    public function closeOthers(Request $request): JsonResponse
    {
        $closed = $this->identity->closeOtherSessions($this->guest($request), $request->attributes->get('guest_session'));

        return response()->json(['closedSessions' => $closed]);
    }

    /** Effacement à la demande de l'invité : adresse, sessions et clés. */
    public function destroy(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        AuditLog::record('guest.erased_by_guest', $guest);
        $this->identity->erase($guest->email);

        return response()->json(['ok' => true])->withCookie($this->identity->forgetCookie());
    }

    /** @return array<string, mixed> */
    private function present(Guest $guest, GuestSession $session): array
    {
        return [
            // Repère opaque de l'invité pour l'interface (ne pas mélanger deux carnets sur un appareil partagé).
            'ref' => $guest->interfaceRef(),
            'firstName' => $guest->first_name,
            'email' => $guest->maskedEmail(),
            'emailVerified' => $guest->email_verified_at !== null,
            'hasPassword' => $guest->credential()->exists(),
            // Lien e-mail ouvert il y a peu : mot de passe à choisir sans l'ancien.
            'canSetPassword' => $session->password_until !== null && $session->password_until->isFuture(),
        ];
    }

    /** Une nouvelle connexion sur cet appareil remplace la précédente (autre invité compris). */
    private function closePrevious(Request $request, GuestSession $new): void
    {
        $previous = $this->identity->resolveSession($request->cookie(config('entretemps.guest.cookie')));
        if ($previous !== null && $previous->getKey() !== $new->getKey()) {
            $previous->delete();
        }
    }

    private function guest(Request $request): Guest
    {
        $guest = $request->attributes->get('guest');
        abort_unless($guest instanceof Guest, 401);

        return $guest;
    }
}
