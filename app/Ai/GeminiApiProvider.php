<?php

namespace App\Ai;

use App\Ai\Api\ApiReply;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\Gemini\GeminiQualityRequest;
use App\Ai\Label\LabelRequest;
use App\Ai\Label\LabelResponse;
use App\Models\AiJob;
use App\Models\AuditLog;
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

    /** Texte envoyé au plus par demande en file (octets), image exclue ; vérifié avant l'appel. */
    public const TEXT_BYTES_BOUND = 20_000;

    /**
     * Entrée au plus d'un appel (décision 0080), vérifiée avant l'envoi : un jeton de texte couvre au moins un octet, donc
     * 60 000 octets font au plus 60 000 jetons ; une image réduite en compte bien moins de 10 000.
     */
    public const MAX_TEXT_BYTES = 60_000;

    public const MAX_IMAGES = 2;

    public const IMAGE_TOKENS_BOUND = 10_000;

    /** Limite absolue de sortie du modèle, en jetons, réflexion comprise : `maxOutputTokens` n'entre pas dans la borne. */
    public const MODEL_OUTPUT_LIMIT = 65_536;

    /** Après une réponse mesurée, montant gardé : le coût mesuré et une marge de moitié (accord de Lionel du 29.12). */
    public const SETTLE_MARGIN = 1.5;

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

    /** Borne haute en CHF : la même pour toute demande, voir bound(). */
    public function estimate(AiJob $job): float
    {
        return self::ATTEMPTS_BOUND * self::bound();
    }

    public function unavailableReason(): ?string
    {
        if ($reason = $this->lockedReason()) {
            return $reason;
        }
        if (! TrialScope::allows()) {
            return 'Vous n’avez pas ouvert l’IA : le moteur réel ne reçoit rien.';
        }

        return null;
    }

    /** Verrou, environnement ou clé : ce qui ne dépend pas de la recette. */
    public function lockedReason(): ?string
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
            // Une réponse a pu dépasser sa borne (IA coupée) ou la recette se refermer pendant l'envoi groupé.
            if (! AiSettings::all()['enabled'] || ! TrialScope::allows()) {
                $this->abandon($job, 'Envoi arrêté avant cette demande.');

                continue;
            }
            if ($job->kind !== AiJob::IDENTIFICATION) {
                $this->quality($client, $job);

                continue;
            }
            $jpeg = TaskPhoto::jpeg($job, LabelRequest::PHOTO_SIDE);
            if ($jpeg === null) {
                $this->abandon($job, 'Aucune photo exploitable pour lire l’étiquette.');

                continue;
            }
            $body = GeminiLabelRequest::body($job->bottle, $jpeg);
            if (self::textBytes($body) > self::TEXT_BYTES_BOUND) {
                $this->abandon($job, 'Fiche trop longue pour le moteur.');

                continue;
            }
            self::guard($body);
            $reply = $client->generate(GeminiLabelRequest::MODEL, $body);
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
            $this->close($job, $error, $cost, $reply);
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
            self::textBytes($body) > self::TEXT_BYTES_BOUND => 'Fiche trop longue pour le moteur.',
            default => null,
        };
        if ($why !== null) {
            $this->abandon($job, $why);

            return;
        }
        self::guard($body);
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
        $this->close($job, $error, self::cost($reply->model, $reply->inputTokens, $reply->outputTokens), $reply);
    }

    /** Demande close sans aucun appel : réservation libérée. */
    private function abandon(AiJob $job, string $why): void
    {
        AiLedger::release($job, $why);
        $this->writer->finish($job, $why, 0.0, self::NAME);
    }

    /**
     * Octets de texte du corps envoyé, image exclue (comptée à part).
     *
     * @param  array<string, mixed>  $body
     */
    public static function textBytes(array $body): int
    {
        foreach ($body['contents'] as &$content) {
            $content['parts'] = array_values(array_filter($content['parts'], fn (array $p) => ! isset($p['inlineData'])));
        }

        return strlen(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
    }

    /**
     * Coût mesuré : au-dessus de la borne, le registre est relevé et l'IA coupée ; sinon la réservation est ramenée au
     * coût mesuré et sa marge (décision 0080).
     */
    private function close(AiJob $job, ?string $error, float $cost, ApiReply $reply): void
    {
        self::settle($job, $reply, $cost);
        AiLedger::measured($job, $cost, $error ?? 'Réponse reçue.');
        $this->writer->finish($job, $error, $cost, self::NAME);
    }

    /**
     * Coût maximal d'un appel : l'entrée la plus grande que l'application accepte d'envoyer, et la limite absolue de
     * sortie du modèle, à son tarif, avec change et marge (décision 0080, qui remplace l'entrée absolue de 0065).
     */
    public static function bound(): float
    {
        [$in, $out] = self::PRICES_USD[GeminiLabelRequest::MODEL];

        return ceil(round(self::chf(((self::MAX_TEXT_BYTES + self::MAX_IMAGES * self::IMAGE_TOKENS_BOUND) * $in + self::MODEL_OUTPUT_LIMIT * $out) / 1_000_000) * 1000, 6)) / 1000;
    }

    /** @param  array<string, mixed>  $body  refus certain, sans appel, si l'envoi dépasse ce que couvre la borne */
    public static function guard(array $body): void
    {
        $images = 0;
        foreach ($body['contents'] as $content) {
            $images += count(array_filter($content['parts'], fn (array $p) => isset($p['inlineData'])));
        }
        if ($images > self::MAX_IMAGES || self::textBytes($body) > self::MAX_TEXT_BYTES) {
            throw new DispatchRefused('Demande trop volumineuse pour le moteur.');
        }
    }

    /**
     * Régularisation d'un appel terminé. Seulement si le fournisseur a rendu une réponse complète avec un relevé d'entrée ET
     * de sortie dont le total concorde ; sinon (interruption, blocage, relevé absent ou incohérent), toute la réservation reste engagée.
     */
    public static function settle(AiJob $job, ApiReply $reply, float $cost): void
    {
        if ($cost > self::bound()) {
            self::overrun($job, $cost);
        } elseif (in_array($reply->stopReason, ['end_turn', 'max_tokens'], true) && $reply->usageComplete && $reply->inputTokens > 0 && $reply->outputTokens > 0) {
            AiLedger::settle($job, ceil($cost * self::SETTLE_MARGIN * 10_000) / 10_000);
        }
    }

    /** Un coût mesuré au-dessus de la borne contredit le calcul du plafond : registre relevé et IA coupée aussitôt. */
    public static function overrun(AiJob $job, float $cost): void
    {
        AiLedger::actual($job, $cost);
        AiSettings::put(['enabled' => false]);
        AuditLog::record('ai.overrun_stopped', null, ['provider' => self::NAME, 'cost_chf' => $cost]);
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
