<?php

namespace App\Ai;

use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\Label\LabelRequest;
use App\Ai\Label\LabelResponse;
use App\Models\AiJob;
use Illuminate\Contracts\Container\Container;

/**
 * API Gemini de Google avec une clé facturée à l'usage (lot 9A, décision 0046) : premier candidat
 * retenu par Lionel le 27.12, sans abonnement. Lecture d'étiquette seulement (photo → propositions).
 * Le moteur reste interchangeable : même file, mêmes plafonds, même relecture que les autres.
 *
 * VERROUILLÉ : indisponible quelle que soit la clé présente tant que `entretemps.ai.gemini_unlocked`
 * est faux (valeur figée dans config/entretemps.php). Le lever exige une PR revue et l'accord
 * explicite de Lionel (fournisseur, confidentialité, coût, clé). Même déverrouillé, AiBudget refuse
 * tout envoi au-delà des plafonds.
 */
final class GeminiApiProvider implements AiProvider
{
    public const NAME = 'api_gemini';

    /**
     * Tarifs USD par million de jetons (entrée, sortie), relevés le 27.12.2026 sur la page publique
     * des tarifs (niveau payant). Un modèle inconnu est compté au plus cher connu, y compris les
     * hausses annoncées au 1er janvier 2027. À revérifier avant toute activation.
     */
    public const PRICES_USD = [
        GeminiLabelRequest::MODEL => [0.25, 1.50],
        'gemini-3.5-flash-lite' => [0.30, 2.50],
        'gemini-3.8-flash' => [1.50, 7.50],
    ];

    /** Borne d'entrée d'une demande : photo + consignes + fiche (large marge). */
    public const INPUT_TOKENS_BOUND = 6000;

    /** Une seule tentative facturable par demande (pas de repli automatique). */
    public const ATTEMPTS_BOUND = 1;

    public function __construct(private ProposalWriter $writer, private Container $app) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function billable(): bool
    {
        return true;
    }

    /** Borne haute en CHF : entrée et sortie maximales (réflexion comprise), tarif le plus cher, marge. */
    public function estimate(AiJob $job): float
    {
        [$in, $out] = self::maxPrice();
        $usd = self::ATTEMPTS_BOUND * (self::INPUT_TOKENS_BOUND * $in
            + (GeminiLabelRequest::MAX_OUTPUT_TOKENS + GeminiLabelRequest::THINKING_TOKENS_BOUND) * $out) / 1_000_000;

        // Arrondi au centime supérieur : la borne n'est jamais sous-estimée.
        return ceil(round(self::chf($usd) * 100, 6)) / 100;
    }

    public function unavailableReason(): ?string
    {
        if (config('entretemps.ai.gemini_unlocked') !== true) {
            return 'Moteur « API Gemini » verrouillé jusqu’à la validation de Lionel (facturation à l’usage).';
        }
        if ((string) config('entretemps.ai.gemini_api_key') === '') {
            return 'Clé de l’API Gemini absente de l’hébergement (AI_GEMINI_API_KEY).';
        }

        return null;
    }

    public function dispatch(array $jobs): void
    {
        if ($reason = $this->unavailableReason()) {
            throw new DispatchRefused($reason);
        }
        $client = $this->app->make(GeminiClient::class);
        foreach ($jobs as $job) {
            if ($job->kind !== 'identification') {
                throw new DispatchRefused('Type de demande non pris en charge par l’API Gemini.');
            }
            $jpeg = TaskPhoto::jpeg($job, LabelRequest::PHOTO_SIDE);
            if ($jpeg === null) {
                AiLedger::release($job, 'aucune photo');
                $this->writer->finish($job, 'Aucune photo exploitable pour lire l’étiquette.', 0.0, self::NAME);

                continue;
            }
            $reply = $client->generate(GeminiLabelRequest::MODEL, GeminiLabelRequest::body($job->bottle, $jpeg));
            $cost = self::cost($reply->model, $reply->inputTokens, $reply->outputTokens);
            $error = match ($reply->stopReason) {
                'refusal' => 'Lecture refusée par le modèle.',
                'max_tokens' => 'Réponse tronquée (plafond de sortie atteint).',
                'end_turn' => $reply->text === null ? 'Réponse sans texte.' : null,
                default => 'Réponse inattendue du modèle.',
            };
            if ($error === null) {
                try {
                    $parsed = LabelResponse::parse((string) $reply->text);
                    if ($parsed['items']) {
                        $this->writer->store($job, $parsed['items'], self::NAME);
                    } else {
                        $error = $parsed['readable'] ? 'Aucun champ exploitable.' : 'Étiquette illisible.';
                    }
                } catch (\UnexpectedValueException $e) {
                    $error = $e->getMessage();
                }
            }
            // Coût mesuré (indicatif) : la réservation n'est relevée que s'il la dépasse ; elle n'est
            // jamais abaissée sans facture (décision 0028).
            if ($cost > AiLedger::totalFor($job)) {
                AiLedger::actual($job, $cost);
            }
            $this->writer->finish($job, $error, $cost, self::NAME);
        }
    }

    public static function cost(string $model, int $input, int $output): float
    {
        [$in, $out] = self::PRICES_USD[$model] ?? self::PRICES_USD[preg_replace('/-\d{3,}$/', '', $model)] ?? self::maxPrice();

        return round(self::chf(($input * $in + $output * $out) / 1_000_000), 4);
    }

    /** Conversion prudente : change figé (jamais sous 1) puis marge de change, TVA et arrondis. */
    private static function chf(float $usd): float
    {
        return $usd * max(1.0, (float) config('entretemps.ai.api_usd_chf')) * max(1.2, (float) config('entretemps.ai.cost_margin'));
    }

    /** @return array{0: float, 1: float} */
    private static function maxPrice(): array
    {
        return [max(array_column(self::PRICES_USD, 0)), max(array_column(self::PRICES_USD, 1))];
    }
}
