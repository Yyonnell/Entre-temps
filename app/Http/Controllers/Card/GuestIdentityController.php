<?php

namespace App\Http\Controllers\Card;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\Guest;
use App\Models\GuestPasskey;
use App\Models\GuestSession;
use App\Services\GuestIdentity;
use App\Support\PasskeyCeremony;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Throwable;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\AuthenticatorAttestationResponse;
use Webauthn\CredentialRecord;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Identité invitée « Mon carnet » (lot 3b, décision 0020).
 *
 * - Demande de lien et connexion par clé : session de carte exigée.
 * - Ouverture du lien reçu : possible sur un nouvel appareil sans session de carte ; elle
 *   n'ouvre jamais la carte, qui reste soumise à son propre lien d'accès.
 * - Clés d'accès des invités : table distincte ; une clé d'invité n'ouvre jamais
 *   l'administration et une clé d'administrateur n'ouvre jamais un carnet.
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

        $response = response()->json(['identified' => true] + $this->present($session->guest));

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
        $opened = is_string($token) ? $this->identity->consume($token) : null;

        if ($opened === null) {
            return response()->json(['error' => 'invalid_link'], 401);
        }

        [$sessionId, $session] = $opened;
        $this->closePrevious($request, $session);

        return response()->json(['identified' => true] + $this->present($session->guest))
            ->withCookie($this->identity->cookieFor($sessionId, $session));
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

    public function passkeyOptions(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        $guest = $this->guest($request);
        $this->ensureBelowLimit($guest);

        return response()->json(['options' => PasskeyCeremony::remember($request, 'invite-registration', $generate($guest))]);
    }

    public function storePasskey(Request $request): JsonResponse
    {
        $guest = $this->guest($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $credential = PasskeyCeremony::credential($request);
        $options = PasskeyCeremony::pull($request, 'invite-registration', PublicKeyCredentialCreationOptions::class);

        if (! $credential->response instanceof AuthenticatorAttestationResponse) {
            throw $this->refused();
        }

        try {
            $source = WebAuthn::attestationValidator()->check($credential->response, $options, Passkeys::relyingPartyId());
        } catch (Throwable) {
            throw $this->refused();
        }

        $credentialId = Base64UrlSafe::encodeUnpadded($source->publicKeyCredentialId);

        $passkey = DB::transaction(function () use ($guest, $data, $source, $credentialId) {
            Guest::query()->whereKey($guest->getKey())->lockForUpdate()->first();
            $this->ensureBelowLimit($guest);

            if (GuestPasskey::query()->where('credential_hash', hash('sha256', $credentialId))->exists()) {
                throw $this->refused();
            }

            return $guest->passkeys()->create([
                'uuid' => (string) Str::uuid7(),
                'name' => trim($data['name']),
                'credential_id' => $credentialId,
                'credential_hash' => hash('sha256', $credentialId),
                'credential' => json_decode(WebAuthn::toJson($source), true, flags: JSON_THROW_ON_ERROR),
            ]);
        });

        AuditLog::record('guest.passkey_registered', $guest, ['passkey' => $passkey->uuid]);

        return response()->json(['passkey' => $this->presentPasskey($passkey)], 201);
    }

    public function destroyPasskey(Request $request, string $passkey): JsonResponse
    {
        $guest = $this->guest($request);
        $key = $guest->passkeys()->where('uuid', $passkey)->first();
        abort_if($key === null, 404);

        $key->delete();
        // Une clé retirée a pu ouvrir d'autres sessions : elles sont fermées.
        $closed = $this->identity->closeOtherSessions($guest, $request->attributes->get('guest_session'));
        AuditLog::record('guest.passkey_deleted', $guest, ['passkey' => $passkey, 'closed_sessions' => $closed]);

        return response()->json(['closedSessions' => $closed]);
    }

    public function loginOptions(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        return response()->json(['options' => PasskeyCeremony::remember($request, 'invite-login', $generate())]);
    }

    public function login(Request $request): JsonResponse
    {
        $credential = PasskeyCeremony::credential($request);
        $options = PasskeyCeremony::pull($request, 'invite-login', PublicKeyCredentialRequestOptions::class);

        if (! $credential->response instanceof AuthenticatorAssertionResponse) {
            throw $this->unknown();
        }

        $credentialId = Base64UrlSafe::encodeUnpadded($credential->rawId);

        $guest = DB::transaction(function () use ($credential, $options, $credentialId) {
            $passkey = GuestPasskey::query()->with('guest')->where('credential_hash', hash('sha256', $credentialId))->lockForUpdate()->first();
            if ($passkey === null || $passkey->credential_id !== $credentialId || $passkey->guest === null) {
                throw $this->unknown();
            }

            $record = WebAuthn::fromJson(json_encode($passkey->credential, JSON_THROW_ON_ERROR), CredentialRecord::class);
            if ($record->userHandle !== $passkey->guest->getPasskeyUserHandle()) {
                throw $this->unknown();
            }

            try {
                $updated = WebAuthn::assertionValidator()->check($record, $credential->response, $options, Passkeys::relyingPartyId(), $record->userHandle);
            } catch (Throwable) {
                throw $this->unknown();
            }

            $passkey->forceFill([
                'credential' => json_decode(WebAuthn::toJson($updated), true, flags: JSON_THROW_ON_ERROR),
                'last_used_at' => now(),
            ])->save();

            return $passkey->guest;
        });

        [$sessionId, $session] = $this->identity->openSession($guest);
        $this->closePrevious($request, $session);
        AuditLog::record('guest.login_passkey', $guest);

        return response()->json(['identified' => true] + $this->present($guest))
            ->withCookie($this->identity->cookieFor($sessionId, $session));
    }

    /** @return array<string, mixed> */
    private function present(Guest $guest): array
    {
        return [
            // Repère opaque de l'invité pour l'interface (ne pas mélanger deux carnets sur un appareil partagé).
            'ref' => substr(hash_hmac('sha256', 'carnet|'.$guest->uuid, (string) config('app.key')), 0, 16),
            'email' => $guest->maskedEmail(),
            'devices' => $guest->passkeys()->orderBy('created_at')->get()->map(fn (GuestPasskey $p) => $this->presentPasskey($p))->all(),
        ];
    }

    /** @return array<string, mixed> */
    private function presentPasskey(GuestPasskey $passkey): array
    {
        return [
            'id' => $passkey->uuid,
            'name' => $passkey->name,
            'createdAt' => $passkey->created_at?->toIso8601String(),
            'lastUsedAt' => $passkey->last_used_at?->toIso8601String(),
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

    private function ensureBelowLimit(Guest $guest): void
    {
        $max = (int) config('entretemps.guest.max_passkeys');
        if ($guest->passkeys()->count() >= $max) {
            throw ValidationException::withMessages(['name' => "Nombre maximal d’appareils atteint ({$max}). Retirez-en un d’abord."]);
        }
    }

    private function guest(Request $request): Guest
    {
        $guest = $request->attributes->get('guest');
        abort_unless($guest instanceof Guest, 401);

        return $guest;
    }

    private function refused(): ValidationException
    {
        return ValidationException::withMessages(['credential' => 'Enregistrement refusé. Réessayez.']);
    }

    private function unknown(): ValidationException
    {
        return ValidationException::withMessages(['credential' => 'Appareil non reconnu. Utilisez le lien par e-mail.']);
    }
}
