<?php

namespace App\Merchant;

use RuntimeException;

/** Offre illisible : le message est montré tel quel à l'hôte, qui passe à la saisie ou à une capture. */
final class OfferUnreadable extends RuntimeException {}
