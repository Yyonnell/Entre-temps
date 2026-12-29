<?php

namespace App\Ai;

use App\Hosts\CurrentHost;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Ouverture du moteur réel (décisions 0065 et 0077) : fermée par défaut, ouverte par un hôte qui accepte que SES données
 * utiles partent chez le fournisseur. Elle ne vaut que pour ses propres demandes : ni un invité, ni l'autre hôte ne peut
 * déclencher un appel. Les données des invités ne partent jamais.
 *
 * Deux modes, choisis par la configuration (`entretemps.ai.lasting_opening_environments`) : quelques heures (par défaut), ou jusqu'à la
 * coupure par l'hôte, chacun ayant alors son propre accord.
 */
final class TrialScope
{
    public const HOURS = 4;

    /** En cache et non dans les réglages : expire seul, n'entre dans aucune sauvegarde, un cache vidé le referme. */
    private const KEY = 'ia-recette';

    public static function lasting(): bool
    {
        return in_array(app()->environment(), (array) config('entretemps.ai.lasting_opening_environments'), true);
    }

    public static function open(User $user): void
    {
        if (self::lasting()) {
            $user->forceFill(['ai_opened_at' => now()])->save();

            return;
        }
        Cache::put(self::KEY, ['user' => $user->id, 'until' => now()->addHours(self::HOURS)->getTimestamp()], now()->addHours(self::HOURS));
    }

    /** Coupure immédiate : l'ouverture limitée en cours, et l'accord durable de cet hôte seulement. */
    public static function close(?User $user = null): void
    {
        Cache::forget(self::KEY);
        User::query()->whereKey($user?->id ?? self::host()?->id)->whereNotNull('ai_opened_at')->update(['ai_opened_at' => null]);
    }

    /** Fin de l'ouverture limitée en cours ; null si elle est fermée ou durable. */
    public static function until(): ?Carbon
    {
        $until = self::lasting() ? null : (Cache::get(self::KEY)['until'] ?? null);
        $at = is_int($until) ? Carbon::createFromTimestamp($until, config('app.timezone')) : null;

        return $at?->isFuture() ? $at : null;
    }

    /** La demande vient d'un hôte qui a ouvert le moteur, connecté avec double authentification, même depuis la carte. */
    public static function allows(): bool
    {
        $host = self::host();
        if ($host === null) {
            return false;
        }

        // Relu en base : une coupure faite sur un autre appareil vaut aussitôt, même pendant un envoi groupé.
        return self::lasting()
            ? User::query()->whereKey($host->id)->whereNotNull('ai_opened_at')->exists()
            : self::until() !== null && $host->id === (Cache::get(self::KEY)['user'] ?? 0);
    }

    /** Hôte connecté avec double authentification, en gestion comme sur la carte ; null pour un invité. */
    public static function host(): ?User
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && $user->hasConfirmedTwoFactor() && CurrentHost::allows($user) ? $user : null;
    }
}
