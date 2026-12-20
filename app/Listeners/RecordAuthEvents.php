<?php

namespace App\Listeners;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Lockout;
use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Events\Dispatcher;
use Laravel\Fortify\Events\RecoveryCodeReplaced;
use Laravel\Fortify\Events\TwoFactorAuthenticationChallenged;
use Laravel\Fortify\Events\TwoFactorAuthenticationFailed;

/**
 * Journalisation des connexions à l'administration.
 * Aucune donnée saisie (adresse, mot de passe, code) n'est enregistrée.
 */
class RecordAuthEvents
{
    public function subscribe(Dispatcher $events): void
    {
        $events->listen(Login::class, fn (Login $e) => AuditLog::record('auth.login', $this->user($e->user), $this->loginContext()));
        $events->listen(Logout::class, fn (Logout $e) => AuditLog::record('auth.logout', $this->user($e->user)));
        // L'identifiant saisi n'est pas conservé : il peut contenir un mot de passe tapé par erreur.
        $events->listen(Failed::class, fn (Failed $e) => AuditLog::record('auth.password_failed', $this->user($e->user)));
        $events->listen(Lockout::class, fn () => AuditLog::record('auth.lockout'));
        $events->listen(TwoFactorAuthenticationChallenged::class, fn ($e) => AuditLog::record('auth.password_ok_totp_required', $this->user($e->user)));
        $events->listen(TwoFactorAuthenticationFailed::class, fn ($e) => AuditLog::record('auth.totp_failed', $this->user($e->user)));
        $events->listen(RecoveryCodeReplaced::class, fn ($e) => AuditLog::record('auth.recovery_code_used', $this->user($e->user)));
    }

    /** @return array<string, scalar|null> */
    private function loginContext(): array
    {
        $attributes = request()->attributes;

        return array_filter([
            'method' => $attributes->get('auth_method', 'password_totp'),
            'passkey_id' => $attributes->get('auth_passkey_id'),
        ], fn ($v) => $v !== null);
    }

    private function user(mixed $user): ?User
    {
        return $user instanceof User ? $user : null;
    }
}
