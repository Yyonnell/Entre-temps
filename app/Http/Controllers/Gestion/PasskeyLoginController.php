<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\PasskeyCeremony;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Connexion de l'administrateur par clé d'accès seule (décision de Lionel du
 * 20.12.2026) : la clé, avec vérification de l'utilisateur (biométrie ou code
 * de l'appareil), vaut deux facteurs et résiste à l'hameçonnage.
 * Le parcours mot de passe + TOTP reste disponible en secours.
 */
class PasskeyLoginController extends Controller
{
    public function options(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        return response()->json(['options' => PasskeyCeremony::remember($request, 'login', $generate())]);
    }

    public function store(Request $request, VerifyPasskey $verify): JsonResponse
    {
        $credential = PasskeyCeremony::credential($request);
        $options = PasskeyCeremony::pull($request, 'login', PublicKeyCredentialRequestOptions::class);

        try {
            $passkey = $verify($credential, $options);
        } catch (InvalidPasskeyException) {
            AuditLog::record('auth.passkey_failed');

            throw ValidationException::withMessages(['credential' => 'Clé d’accès non reconnue ou refusée.']);
        }

        $user = $passkey->user;

        // Le TOTP reste obligatoire sur le compte : c'est la voie de secours.
        if (! $user instanceof User || ! $user->hasConfirmedTwoFactor()) {
            AuditLog::record('auth.passkey_refused', $user instanceof User ? $user : null);

            throw ValidationException::withMessages(['credential' => 'Connexion impossible avec ce compte.']);
        }

        $request->attributes->set('auth_method', 'passkey');
        $request->attributes->set('auth_passkey_id', $passkey->getKey());

        Auth::guard('web')->login($user);
        $request->session()->regenerate();

        return response()->json(['redirect' => url('/gestion')]);
    }
}
