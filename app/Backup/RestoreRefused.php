<?php

namespace App\Backup;

use RuntimeException;

/** Restauration refusée ou interrompue avant toute modification de la collection. */
class RestoreRefused extends RuntimeException {}
