<?php

namespace App\Support;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Invalidation complète des connexions de l'administrateur :
 * sessions en base et cookie « se souvenir de moi » (jeton renouvelé).
 */
class AdminSessions
{
    public static function invalidateAll(User $user): int
    {
        $user->setRememberToken(Str::random(60));
        $user->save();

        return DB::table('sessions')->where('user_id', $user->getKey())->delete();
    }
}
