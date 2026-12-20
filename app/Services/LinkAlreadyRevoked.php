<?php

namespace App\Services;

use RuntimeException;

/** Le lien a déjà été révoqué ou renouvelé (éventuellement par une requête concurrente). */
class LinkAlreadyRevoked extends RuntimeException {}
