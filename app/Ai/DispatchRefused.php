<?php

namespace App\Ai;

use RuntimeException;

/**
 * Refus CERTAIN d'un envoi (réponse reçue, demande non acceptée) : la réservation de coût peut
 * être libérée. Toute autre erreur (délai dépassé, connexion coupée) est incertaine : l'appel a
 * peut-être été pris en compte, la réservation reste engagée.
 */
final class DispatchRefused extends RuntimeException
{
    /**
     * @param  ?int  $status  réponse HTTP du fournisseur, s'il a répondu
     * @param  ?string  $detail  motif technique prédéfini, jamais le texte du fournisseur : pour le journal du serveur
     */
    public function __construct(string $message, public readonly ?int $status = null, public readonly ?string $detail = null)
    {
        parent::__construct($message);
    }
}
