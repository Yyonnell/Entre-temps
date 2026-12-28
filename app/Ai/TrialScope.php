<?php

namespace App\Ai;

use App\Hosts\CurrentHost;
use App\Models\Bottle;
use App\Models\OwnerRating;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

/**
 * Périmètre de recette du moteur réel (décision 0065) : fermé par défaut, ouvert pour quelques heures par un hôte qui
 * atteste n'utiliser que des données fictives. Pendant ce temps, seuls partent les éléments marqués « démonstration »
 * ou créés depuis l'ouverture, et seulement à la demande d'un hôte connecté. Partout ailleurs, réponse locale.
 */
final class TrialScope
{
    public const HOURS = 4;

    /** En cache et non dans les réglages : expire seul, n'entre dans aucune sauvegarde, un cache vidé le referme. */
    private const KEY = 'ia-recette';

    public static function open(): void
    {
        Cache::put(self::KEY, now()->getTimestamp(), now()->addHours(self::HOURS));
    }

    public static function close(): void
    {
        Cache::forget(self::KEY);
    }

    public static function since(): ?Carbon
    {
        $at = Cache::get(self::KEY);
        $since = is_numeric($at) ? Carbon::createFromTimestamp((int) $at, config('app.timezone')) : null;

        return $since !== null && $since->copy()->addHours(self::HOURS)->isFuture() ? $since : null;
    }

    public static function until(): ?Carbon
    {
        return self::since()?->addHours(self::HOURS);
    }

    /** La personne qui demande est un hôte actif, avec double authentification, même depuis la carte des invités. */
    public static function byHost(): bool
    {
        $user = Auth::guard('web')->user();

        return $user instanceof User && $user->hasConfirmedTwoFactor() && CurrentHost::allows($user);
    }

    /** Élément fictif : marqué « démonstration », ou créé depuis l'ouverture de la recette. */
    public static function accepts(Model $item): bool
    {
        $since = self::since();

        return $since !== null && ($item->getAttribute('is_demo') || $item->getAttribute('created_at')?->gte($since));
    }

    /** Toute la collection et toutes les évaluations sont fictives : leurs résumés peuvent alors partir. */
    public static function collectionIsFictive(): bool
    {
        $since = self::since();
        $real = fn (Builder $q) => $q->where('is_demo', false)->where(fn ($w) => $w->whereNull('created_at')->orWhere('created_at', '<', $since));

        return $since !== null && ! $real(Bottle::query())->exists() && ! $real(OwnerRating::query())->exists();
    }
}
