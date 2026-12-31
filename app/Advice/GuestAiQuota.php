<?php

namespace App\Advice;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** Quotas du jour des demandes d'invités à l'IA, conseil et analyse du profil ensemble : par session de carte et pour toute la carte. */
final class GuestAiQuota
{
    /** Prend une place, ou rend le refus à montrer. */
    public static function take(Request $request): ?JsonResponse
    {
        $day = now()->toDateString();
        $keys = [
            'guest-ai:s:'.($request->attributes->get('card_session')?->id ?? 'x').':'.$day => (int) config('entretemps.guest_ai.per_session_per_day'),
            'guest-ai:all:'.$day => (int) config('entretemps.guest_ai.per_day'),
        ];
        // Vérification et réservation des deux quotas d'un seul tenant, sous verrou : la dernière place ne se
        // donne qu'une fois, y compris entre deux sessions pour le quota de la carte.
        try {
            $granted = Cache::lock('guest-ai-quota', 5)->block(3, function () use ($keys) {
                foreach ($keys as $key => $max) {
                    if ((int) Cache::get($key, 0) >= $max) {
                        return false;
                    }
                }
                foreach (array_keys($keys) as $key) {
                    Cache::put($key, (int) Cache::get($key, 0) + 1, now()->endOfDay());
                }

                return true;
            });
        } catch (LockTimeoutException) {
            return response()->json(['message' => 'Beaucoup de demandes en même temps : réessaie dans un instant.'], 503);
        }

        return $granted ? null : response()->json(['message' => 'J’ai beaucoup conseillé aujourd’hui : utilise les suggestions de « Me conseiller », ou reviens demain.'], 429);
    }
}
