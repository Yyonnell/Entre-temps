<?php

namespace App\Ai;

use App\Models\AiJob;

/**
 * Moteur simulé : aucune IA, aucun réseau, aucun coût. Il dépose des propositions fictives et
 * déterministes, marquées comme telles, pour éprouver tout le parcours (file, propositions,
 * revue, coûts) sur TEST avant de brancher un vrai moteur.
 */
final class SimulatedProvider implements AiProvider
{
    public const SOURCE = 'Moteur simulé (aucune IA, donnée fictive)';

    public function __construct(private ProposalWriter $writer) {}

    public function name(): string
    {
        return 'simule';
    }

    public function billable(): bool
    {
        return false;
    }

    public function estimate(AiJob $job): float
    {
        return 0.0;
    }

    public function unavailableReason(): ?string
    {
        return null;
    }

    public function dispatch(array $jobs): void
    {
        foreach ($jobs as $job) {
            $bottle = AiPayload::bottle($job->bottle);
            $this->writer->store($job, [
                ['field' => 'character', 'value' => 'Proposition simulée pour « '.mb_substr((string) $bottle['name'], 0, 80).' »', 'source_label' => self::SOURCE, 'confidence' => 0.1, 'estimate' => true],
                ['field' => 'description', 'value' => 'Texte fictif produit par le moteur simulé : à remplacer par une description sourcée.', 'source_label' => self::SOURCE, 'confidence' => 0.1, 'estimate' => true],
            ]);
            $this->writer->finish($job, null, 0.0);
        }
    }
}
