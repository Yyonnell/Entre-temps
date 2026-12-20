<?php

namespace App\Import;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Garde-fous communs à toute application ou annulation d'import, quel que soit
 * le point d'entrée (console, écrans de gestion) :
 * - un seul import à la fois (verrou MariaDB nommé, libéré même en cas d'erreur) ;
 * - sauvegarde vérifiée de la base avant toute écriture, sinon rien n'est fait.
 */
class ImportSafety
{
    public const LOCK = 'entretemps_import';

    /** Chemin de la dernière sauvegarde faite par ce processus. */
    public ?string $lastBackup = null;

    /**
     * @template T
     *
     * @param  callable(): T  $work
     * @return T
     */
    public function run(string $reason, callable $work): mixed
    {
        $got = (int) (DB::selectOne('SELECT GET_LOCK(?, 0) AS ok', [self::LOCK])->ok ?? 0);
        if ($got !== 1) {
            throw new RuntimeException('Un autre import est en cours d’application ou d’annulation : réessayer dans un instant.');
        }
        try {
            $this->lastBackup = $this->backup($reason);

            return $work();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS ok', [self::LOCK]);
        }
    }

    /** Sauvegarde vérifiée ; lève une exception si elle échoue (l'import n'est alors pas appliqué). */
    protected function backup(string $reason): string
    {
        $path = storage_path('app/private/backups/'.$reason.'-'.now()->format('Ymd-His-u').'.sql.gz');
        if (Artisan::call('app:backup-db', ['output' => $path]) !== 0) {
            throw new RuntimeException('Sauvegarde de la base impossible : rien n’a été modifié.');
        }

        return $path;
    }
}
