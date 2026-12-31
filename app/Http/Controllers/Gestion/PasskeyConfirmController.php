<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Support\PasskeyCeremony;
use App\Support\RecentAuth;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateVerificationOptions;
use Laravel\Passkeys\Actions\VerifyPasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * Confirmation récente par clé d'accès (actions sensibles courantes).
 * Seules les clés de l'administrateur connecté sont acceptées. Cette
 * confirmation ne suffit pas pour inscrire une nouvelle clé (voir RecentAuth).
 */
class PasskeyConfirmController extends Controller
{
    public function options(Request $request, GenerateVerificationOptions $generate): JsonResponse
    {
        return response()->json(['options' => PasskeyCeremony::remember($request, 'confirm', $generate($request->user()))]);
    }

    public function store(Request $request, VerifyPasskey $verify): JsonResponse
    {
        $user = $request->user();
        $credential = PasskeyCeremony::credential($request);
        $options = PasskeyCeremony::pull($request, 'confirm', PublicKeyCredentialRequestOptions::class);

        try {
            $passkey = $verify($credential, $options, $user);
        } catch (InvalidPasskeyException) {
            AuditLog::record('auth.confirm_failed', $user, ['method' => 'passkey']);

            throw ValidationException::withMessages(['credential' => 'Clé d’accès non reconnue ou refusée.']);
        }

        RecentAuth::markConfirmed($request, strong: false);
        $request->session()->regenerate();
        AuditLog::record('auth.confirmed', $user, ['method' => 'passkey', 'passkey_id' => $passkey->getKey()]);

        return response()->json(['redirect' => redirect()->intended('/gestion/acces')->getTargetUrl(), 'csrf' => $request->session()->token()]);
    }
}
