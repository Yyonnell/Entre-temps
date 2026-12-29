<?php

namespace App\Ai;

use App\Hosts\CurrentHost;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Recette du moteur réel (décision 0065) : fermée par défaut, ouverte pour quelques heures par un hôte qui accepte que
 * SES données utiles partent chez le fournisseur. Elle ne vaut que pour ses propres demandes : ni un invité, ni l'autre
 * hôte ne peut déclencher un appel. Les données des invités ne partent jamais.
 */
final class TrialScope
{
    public const HOURS = 4;

    /** En cache et non dans les réglages : expire seul, n'entre dans aucune sauvegarde, un cache vidé le referme. */
    private const KEY = 'ia-recette';

    public static function open(User $user): void
    {
        Cache::put(self::KEY, ['user' => $user->id, 'until' => now()->addHours(self::HOURS)->getTimestamp()], now()->addHours(self::HOURS));
    }

    public static function close(): void
    {
        Cache::forget(self::KEY);
    }

    public static function until(): ?Carbon
    {
        $until = Cache::get(self::KEY)['until'] ?? null;
        $at = is_int($until) ? Carbon::createFromTimestamp($until, config('app.timezone')) : null;

        return $at?->isFuture() ? $at : null;
    }

    /** La demande vient de l'hôte qui a ouvert la recette, connecté avec double authentification, même depuis la carte. */
    public static function allows(): bool
    {
        return self::until() !== null && self::host()?->id === (Cache::get(self::KEY)['user'] ?? 0);
    }

    /** Hôte connecté avec double authentification, en gestion comme sur la carte ; null pour un invité. */
    public static function host(): ?User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && $user->hasConfirmedTwoFactor() && CurrentHost::allows($user) ? $user : null;
    }
}
