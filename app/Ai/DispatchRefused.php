<?php

namespace App\Ai;

use RuntimeException;

/**
 * Refus CERTAIN d'un envoi (réponse reçue, demande non acceptée) : la réservation de coût peut
 * être libérée. Toute autre erreur (délai dépassé, connexion coupée) est incertaine : l'appel a
 * peut-être été pris en compte, la réservation reste engagée.
 */
final class DispatchRefused extends RuntimeException {}
