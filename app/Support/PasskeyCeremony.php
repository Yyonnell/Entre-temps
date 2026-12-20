<?php

namespace App\Support;

use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Support\WebAuthn;
use Throwable;
use Webauthn\PublicKeyCredential;

/**
 * Outils communs aux cérémonies WebAuthn de l'administration : les options
 * (dont le défi aléatoire) sont gardées en session et consommées une seule
 * fois ; la réponse du navigateur est lue strictement.
 */
class PasskeyCeremony
{
    private const PREFIX = 'gestion.passkey.';

    public static function remember(Request $request, string $ceremony, object $options): array
    {
        $request->session()->put(self::PREFIX.$ceremony, WebAuthn::toJson($options));

        return WebAuthn::toBrowserArray($options);
    }

    /**
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @return T
     */
    public static function pull(Request $request, string $ceremony, string $class): object
    {
        $serialized = $request->session()->pull(self::PREFIX.$ceremony);

        if (! is_string($serialized) || $serialized === '') {
            throw ValidationException::withMessages(['credential' => 'La demande a expiré. Réessayez.']);
        }

        return WebAuthn::fromJson($serialized, $class);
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
}
