<?php

namespace App\Http\Controllers\Gestion;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\AdminSessions;
use App\Support\PasskeyCeremony;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Laravel\Passkeys\Actions\GenerateRegistrationOptions;
use Laravel\Passkeys\Actions\StorePasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Passkey;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * Gestion des clés d'accès de l'administrateur (page Sécurité).
 * - Inscription : confirmation récente par mot de passe + TOTP (`strong.confirm`).
 * - Suppression et fermeture des autres sessions : confirmation récente (`password.confirm`).
 * La liste n'expose jamais la clé publique ni l'identifiant WebAuthn.
 */
class PasskeyController extends Controller
{
    public const MAX_PASSKEYS = 10;

    public function index(Request $request): JsonResponse
    {
        return response()->json([
            'passkeys' => $this->user($request)->passkeys()->orderBy('created_at')->get()->map(fn (Passkey $p) => $this->present($p))->all(),
        ]);
    }

    public function options(Request $request, GenerateRegistrationOptions $generate): JsonResponse
    {
        $user = $this->user($request);

        $this->ensureBelowLimit($user);

        return response()->json(['options' => PasskeyCeremony::remember($request, 'registration', $generate($user))]);
    }

    public function store(Request $request, StorePasskey $store): JsonResponse
    {
        $user = $this->user($request);
        $data = $request->validate(['name' => ['required', 'string', 'max:60']]);
        $credential = PasskeyCeremony::credential($request);
        $options = PasskeyCeremony::pull($request, 'registration', PublicKeyCredentialCreationOptions::class);

        try {
            // Limite vérifiée à l'enregistrement définitif, sous verrou de la ligne
            // administrateur : deux inscriptions simultanées ne peuvent pas dépasser 10 clés.
            $passkey = DB::transaction(function () use ($user, $store, $data, $credential, $options) {
                User::query()->whereKey($user->getKey())->lockForUpdate()->first();
                $this->ensureBelowLimit($user);

                return $store($user, trim($data['name']), $credential, $options);
            });
        } catch (InvalidPasskeyException) {
            AuditLog::record('passkey.register_failed', $user);

            throw ValidationException::withMessages(['credential' => 'Inscription de la clé refusée. Réessayez.']);
        }

        AuditLog::record('passkey.registered', $user, ['passkey_id' => $passkey->getKey(), 'name' => $passkey->name]);

        return response()->json(['passkey' => $this->present($passkey)], 201);
    }

    public function destroy(Request $request, Passkey $passkey): JsonResponse
    {
        $user = $this->user($request);
        abort_unless((string) $passkey->user_id === (string) $user->getKey(), 404);

        $passkey->delete();
        // Une clé révoquée a pu servir à ouvrir d'autres sessions : elles sont toutes fermées.
        $closed = AdminSessions::invalidateOthers($user, $request->session()->getId());

        AuditLog::record('passkey.deleted', $user, ['passkey_id' => $passkey->getKey(), 'name' => $passkey->name, 'closed_sessions' => $closed]);

        return response()->json(['closedSessions' => $closed]);
    }

    public function closeOtherSessions(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $closed = AdminSessions::invalidateOthers($user, $request->session()->getId());

        AuditLog::record('auth.other_sessions_closed', $user, ['closed_sessions' => $closed]);

        return response()->json(['closedSessions' => $closed]);
    }

    private function ensureBelowLimit(User $user): void
    {
        if ($user->passkeys()->count() >= self::MAX_PASSKEYS) {
            throw ValidationException::withMessages(['name' => 'Nombre maximal de clés atteint ('.self::MAX_PASSKEYS.'). Supprimez-en une d’abord.']);
        }
    }

    /** @return array<string, mixed> */
    private function present(Passkey $passkey): array
    {
        return [
            'id' => $passkey->getKey(),
            'name' => $passkey->name,
            'authenticator' => $passkey->authenticator,
            'createdAt' => $passkey->created_at?->toIso8601String(),
            'lastUsedAt' => $passkey->last_used_at?->toIso8601String(),
        ];
    }

    private function user(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
