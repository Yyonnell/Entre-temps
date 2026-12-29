<?php

namespace App\Ai\Live;

use App\Ai\AiBudget;
use App\Ai\AiSettings;
use App\Ai\AiUsage;
use App\Ai\GeminiApiProvider;
use App\Ai\TrialScope;

/**
 * État du moteur réel pour la personne connectée (décision 0070), dit au même endroit pour tous les écrans : utilisable, ou
 * le premier motif qui l'en empêche. Lecture seule : ni appel, ni réservation, ni secret.
 */
final readonly class LiveState
{
    public const AVAILABLE = 'disponible';

    public const OFF = 'coupee';

    public const SIMULATED = 'simule';

    public const LOCKED = 'verrouille';

    public const TRIAL = 'recette';

    public const BUDGET = 'budget';

    public const DAILY = 'jour';

    private function __construct(public string $status, public string $message) {}

    public static function for(GeminiApiProvider $gemini, string $usage): self
    {
        $s = AiSettings::all();

        return match (true) {
            ! $s['enabled'] => new self(self::OFF, 'L’IA est coupée dans les réglages.'),
            $s['provider'] === 'simule' => new self(self::SIMULATED, 'Le moteur choisi est le moteur simulé : aucune IA n’est appelée.'),
            $s['provider'] !== GeminiApiProvider::NAME => new self(self::SIMULATED, 'Le moteur choisi ne répond pas en direct : seul « API Gemini » le fait.'),
            // Verrou, environnement ou clé : le motif exact vient du moteur ; sinon, seule la recette manque.
            $gemini->lockedReason() !== null => new self(self::LOCKED, (string) $gemini->lockedReason()),
            // L'accord d'un hôte vaut pour lui, l'ouverture aux invités pour la carte : jamais l'un pour l'autre.
            ! ($usage === AiUsage::GUESTS ? TrialScope::guests() : TrialScope::allows()) => new self(self::TRIAL, match (true) {
                TrialScope::until() !== null => 'L’IA a été ouverte par l’autre hôte : vos demandes restent locales.',
                TrialScope::lasting() => 'L’IA est fermée pour vous : elle s’ouvre dans la page « IA et budget ».',
                default => 'L’IA est fermée (elle se referme seule après '.TrialScope::HOURS.' heures).',
            }),
            ($refusal = AiBudget::refusal($gemini, GeminiApiProvider::bound(), $usage)) !== null => new self(self::BUDGET, $refusal),
            // Les demandes des invités ont leurs propres quotas (guest_ai) : elles n'entament pas celles des hôtes.
            $usage !== AiUsage::GUESTS && AiBudget::jobsToday() >= $s['daily_jobs'] => new self(self::DAILY, 'Le nombre de demandes du jour est atteint ('.$s['daily_jobs'].').'),
            default => new self(self::AVAILABLE, 'Moteur réel prêt : rien ne part sans votre demande.'),
        };
    }

    public function available(): bool
    {
        return $this->status === self::AVAILABLE;
    }

    /** @return array{status: string, message: string, usage: string, remaining_chf: float} */
    public function toArray(string $usage): array
    {
        return ['status' => $this->status, 'message' => $this->message, 'usage' => AiUsage::LABELS[$usage], 'remaining_chf' => AiBudget::summary()['remaining_chf']];
    }
}
