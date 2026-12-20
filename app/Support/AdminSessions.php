<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Invalidation des connexions de l'administrateur :
 * sessions en base et cookie « se souvenir de moi » (jeton renouvelé).
 */
class AdminSessions
{
    public static function invalidateAll(User $user): int
    {
        return self::invalidateOthers($user, null);
    }

    /**
     * Ferme toutes les sessions de l'administrateur sauf `$keepSessionId`
     * (la session en cours, quand l'action vient du navigateur).
     */
    public static function invalidateOthers(User $user, ?string $keepSessionId): int
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        return DB::table('sessions')
            ->where('user_id', $user->getKey())
            ->when($keepSessionId !== null, fn ($q) => $q->where('id', '!=', $keepSessionId))
            ->delete();
    }
}
