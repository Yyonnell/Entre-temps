<?php

namespace App\Backup;

/** Noms exacts des exports sur l'hébergement : rien d'autre du disque n'est accessible. */
final class ExportFiles
{
    public const NAME = '/^entretemps-export-(incomplet-)?\d{8}-\d{6}(-\d{1,3})?\.zip$/';
}
