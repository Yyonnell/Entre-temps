<?php

namespace App\Ai;

use App\Models\AiJob;

/**
 * Moteur d'analyse (décision 0017). Un moteur facturable n'est jamais choisi automatiquement :
 * il est déclaré dans le registre AiProviders (décision 0030), verrouillé jusqu'à l'accord de Lionel, et AiBudget l'arrête
 * avant toute dépense au-delà des plafonds.
 */
interface AiProvider
{
    public function name(): string;

    /** Vrai si un appel peut entraîner une facture (API payante, crédits d'usage…). */
    public function billable(): bool;

    /** Coût estimé d'une demande, en CHF, avant envoi. */
    public function estimate(AiJob $job): float;

    /** Moteur configuré et utilisable ; sinon la raison, affichée dans Plus › IA. */
    public function unavailableReason(): ?string;

    /**
     * Envoie un groupe de demandes. Lève une exception si l'envoi échoue : les demandes restent
     * alors en file (ou passent en échec après le nombre maximal de tentatives).
     *
     * @param  list<AiJob>  $jobs
     */
    public function dispatch(array $jobs): void;
}
