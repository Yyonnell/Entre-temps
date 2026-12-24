<?php

namespace App\Backup;

use RuntimeException;

/** La sauvegarde ou la collection a changé depuis l'aperçu : il faut contrôler à nouveau. */
class StalePreview extends RuntimeException {}
