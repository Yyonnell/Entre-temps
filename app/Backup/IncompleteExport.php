<?php

namespace App\Backup;

use RuntimeException;

/** Des photos référencées par la base manquent sur le disque : l'export complet est refusé. */
class IncompleteExport extends RuntimeException
{
    /** @param  list<string>  $missing */
    public function __construct(public readonly array $missing)
    {
        parent::__construct(count($missing).' fichier(s) référencé(s) par la base sont absents du disque : export complet impossible.');
    }
}
