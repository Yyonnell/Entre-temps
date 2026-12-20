<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialOptions;

/**
 * Outils communs aux cérémonies WebAuthn de l'administration.
 *
 * - Les options (dont le défi aléatoire de 32 octets) sont gardées en session
 *   avec leur heure de création.
 * - Un défi expire côté serveur après `TTL_SECONDS`, quel que soit le délai
 *   annoncé au navigateur.
 * - Un défi n'est accepté qu'une fois, même si deux requêtes concurrentes lisent
 *   la même session : sa consommation est inscrite dans le cache par une
 *   opération atomique (`Cache::add`, insertion unique sur le cache en base).
 * - La réponse du navigateur est lue strictement.
 */
class PasskeyCeremony
{
    private const PREFIX = 'gestion.passkey.';

    /** Durée de validité d'un défi côté serveur (le navigateur dispose de 60 s). */
    public const TTL_SECONDS = 120;

    public static function remember(Request $request, string $ceremony, PublicKeyCredentialOptions $options): array
    {
        $request->session()->put(self::PREFIX.$ceremony, [
            'options' => WebAuthn::toJson($options),
            'created_at' => now()->getTimestamp(),
        ]);

        return WebAuthn::toBrowserArray($options);
    }

    /**
     * Retire les options de la session et réserve leur défi pour un usage unique.
     *
     * @template T of PublicKeyCredentialOptions
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function pull(Request $request, string $ceremony, string $class): PublicKeyCredentialOptions
    {
        $stored = $request->session()->pull(self::PREFIX.$ceremony);

        $serialized = is_array($stored) ? ($stored['options'] ?? null) : null;
        $createdAt = is_array($stored) ? (int) ($stored['created_at'] ?? 0) : 0;

        if (! is_string($serialized) || $serialized === '' || now()->getTimestamp() - $createdAt > self::TTL_SECONDS) {
            throw self::expired();
        }

        $options = WebAuthn::fromJson($serialized, $class);

        // Réservation atomique : une seconde requête portant le même défi échoue,
        // même si elle a lu la session avant que la première ne l'ait modifiée.
        $key = 'passkey-challenge:'.hash('sha256', $options->challenge);
        if (! Cache::add($key, true, self::TTL_SECONDS)) {
            throw self::expired();
        }

        return $options;
    }

    public static function credential(Request $request): PublicKeyCredential
    {
        $request->validate([
            'credential' => ['required', 'array'],
            'credential.id' => ['required', 'string', 'max:1024'],
            'credential.rawId' => ['required', 'string', 'max:1024'],
            'credential.type' => ['required', 'string', 'in:public-key'],
            'credential.response' => ['required', 'array'],
        ]);

        try {
            return WebAuthn::fromJson(json_encode($request->input('credential'), JSON_THROW_ON_ERROR), PublicKeyCredential::class);
        } catch (Throwable) {
            throw ValidationException::withMessages(['credential' => 'Réponse de la clé d’accès illisible.']);
        }
    }

    private static function expired(): ValidationException
    {
        return ValidationException::withMessages(['credential' => 'La demande a expiré ou a déjà été utilisée. Réessayez.']);
    }
}
