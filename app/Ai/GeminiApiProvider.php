<?php

namespace App\Ai;

use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\Gemini\GeminiQualityRequest;
use App\Ai\Label\LabelRequest;
use App\Ai\Label\LabelResponse;
use App\Models\AiJob;
use App\Quality\QualityActions;
use Illuminate\Contracts\Container\Container;

/**
 * API Gemini de Google avec une clé facturée à l'usage (lot 9A, décision 0046) : premier candidat
 * retenu par Lionel le 27.12, sans abonnement. Lecture d'étiquette (photo → propositions) et champs vides des
 * actions qualité ; les usages directs passent par LiveEngine, avec la même clé et les mêmes plafonds.
 * Le moteur reste interchangeable : même file, mêmes plafonds, même relecture que les autres.
 *
 * Déverrouillé pour TEST seulement (accord de Lionel du 28.12, décision 0065) : hors des environnements listés dans
 * `entretemps.ai.gemini_environments` (valeur figée dans config/entretemps.php), il reste indisponible, clé présente
 * ou non. L'ajout de PRODUCTION exige une PR revue et un nouvel accord. AiBudget refuse tout envoi au-delà des plafonds.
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

    /** Même borne pour une action qualité, en octets du corps envoyé (un jeton couvre au moins un octet). */
    public const QUALITY_BYTES_BOUND = 20_000;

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

    /** Borne haute en CHF, au tarif du modèle figé, réflexion et dépassement signalé compris, avec marge. */
    public function estimate(AiJob $job): float
    {
        $input = in_array($job->kind, QualityActions::KINDS, true) ? self::QUALITY_BYTES_BOUND : self::INPUT_TOKENS_BOUND;

        return self::ATTEMPTS_BOUND * self::bound($input, GeminiLabelRequest::MAX_OUTPUT_TOKENS);
    }

    public function unavailableReason(): ?string
    {
        if (config('entretemps.ai.gemini_unlocked') !== true) {
            return 'Moteur « API Gemini » verrouillé jusqu’à la validation de Lionel (facturation à l’usage).';
        }
        if (! in_array(app()->environment(), (array) config('entretemps.ai.gemini_environments'), true)) {
            return 'Moteur « API Gemini » autorisé sur TEST seulement.';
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
            if ($job->kind !== AiJob::IDENTIFICATION) {
                $this->quality($client, $job);

                continue;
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
            $this->close($job, $error, $cost);
        }
    }

    /** Compléter ou améliorer : champs vides seulement, estimations sans source à relire (décision 0065). */
    private function quality(GeminiClient $client, AiJob $job): void
    {
        $fields = GeminiQualityRequest::fields($job->kind, $job->bottle);
        $body = GeminiQualityRequest::body($job->bottle, $fields);
        $why = match (true) {
            $job->kind === QualityActions::VERIFY => '« Vérifier » demande des sources sur le web : recherche non activée.',
            $fields === [] => 'Aucun champ vide : une valeur existante n’est jamais remplacée sans source.',
            strlen(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)) > self::QUALITY_BYTES_BOUND => 'Fiche trop longue pour le moteur.',
            default => null,
        };
        if ($why !== null) {
            AiLedger::release($job, $why);
            $this->writer->finish($job, $why, 0.0, self::NAME);

            return;
        }
        $reply = $client->generate(GeminiLabelRequest::MODEL, $body);
        $error = $reply->stopReason === 'end_turn' && $reply->text !== null ? null : 'Réponse du moteur inexploitable.';
        if ($error === null) {
            try {
                $items = LabelResponse::parse($reply->text, GeminiQualityRequest::SOURCE, $fields)['items'];
                $items ? $this->writer->store($job, $items, self::NAME) : $error = 'Rien d’assez sûr à proposer pour cette bouteille.';
            } catch (\UnexpectedValueException $e) {
                $error = $e->getMessage();
            }
        }
        $this->close($job, $error, self::cost($reply->model, $reply->inputTokens, $reply->outputTokens));
    }

    /**
     * Coût mesuré (indicatif) : la réservation n'est relevée que s'il la dépasse ; elle n'est jamais abaissée sans
     * facture (décision 0028).
     */
    private function close(AiJob $job, ?string $error, float $cost): void
    {
        if ($cost > AiLedger::totalFor($job)) {
            AiLedger::actual($job, $cost);
        }
        $this->writer->finish($job, $error, $cost, self::NAME);
    }

    /**
     * Borne d'un appel direct, au tarif du modèle demandé : un jeton d'entrée par octet, et trois fois le plafond de
     * sortie, des dépassements de ce plafond par la réflexion ayant été signalés publiquement.
     */
    public static function bound(int $bytes, int $maxOutput): float
    {
        [$in, $out] = self::PRICES_USD[GeminiLabelRequest::MODEL];

        return ceil(round(self::chf(($bytes * $in + 3 * $maxOutput * $out) / 1_000_000) * 1000, 6)) / 1000;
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
