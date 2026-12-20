<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Confirmation récente de l'identité, valable `auth.password_timeout` secondes.
 *
 * - `auth.password_confirmed_at` (clé lue par le middleware `password.confirm`
 *   de Laravel) : posée par mot de passe + TOTP OU par une clé d'accès.
 *   Elle protège les actions sensibles courantes (liens, QR, suppression de clé).
 * - `auth.strong_confirmed_at` : posée uniquement par mot de passe + TOTP.
 *   Elle est exigée pour inscrire une nouvelle clé d'accès : une clé déjà
 *   inscrite (ou volée) ne permet pas d'en ajouter une autre.
 */
class RecentAuth
{
    public const CONFIRMED = 'auth.password_confirmed_at';

    public const STRONG = 'auth.strong_confirmed_at';

    public static function markConfirmed(Request $request, bool $strong): void
    {
        $request->session()->put(self::CONFIRMED, time());

        if ($strong) {
            $request->session()->put(self::STRONG, time());
        }
    }

    public static function isStrong(Request $request): bool
    {
        $at = (int) $request->session()->get(self::STRONG, 0);

        return $at > 0 && time() - $at <= (int) config('auth.password_timeout', 600);
    }
}
