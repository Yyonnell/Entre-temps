<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

/**
 * Verrou MariaDB nommé qui sérialise les écritures de l'administration : une restauration le
 * prend pour toute sa durée (sauvegarde préalable comprise), chaque requête d'écriture le prend
 * le temps de s'exécuter. Aucune modification ordinaire ne peut donc s'intercaler.
 */
final class WriteLock
{
    public const NAME = 'entretemps_ecritures';

    /** Attente maximale (secondes) avant de renoncer : `entretemps.write_lock_wait`. */
    public static function acquire(): bool
    {
        $wait = max(0, (int) config('entretemps.write_lock_wait', 10));

        return (int) (DB::selectOne('SELECT GET_LOCK(?, ?) AS ok', [self::NAME, $wait])->ok ?? 0) === 1;
    }

    public static function release(): void
    {
        DB::selectOne('SELECT RELEASE_LOCK(?) AS ok', [self::NAME]);
    }
}
