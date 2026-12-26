<?php

namespace App\Ai;

use App\Ai\Api\MessagesClient;
use App\Ai\Label\LabelRequest;
use App\Ai\Label\LabelResponse;
use App\Models\AiJob;
use App\Support\BottlePhoto;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Storage;

/**
 * API Claude d'Anthropic avec une clé de la Console (décision 0030) : la voie documentée pour
 * qu'une application appelle Claude, facturée à l'usage, indépendante de l'abonnement Claude de
 * Lionel. Lecture d'étiquette seulement (photo → propositions), par le SDK PHP officiel.
 *
 * VERROUILLÉ : indisponible quelle que soit la clé présente tant que `entretemps.ai.api_unlocked`
 * est faux (valeur figée dans config/entretemps.php, comme task_unlocked). Le lever exige une PR
 * revue et l'accord explicite de Lionel (dépense). Même déverrouillé, AiBudget refuse tout envoi
 * au-delà des plafonds, qui valent 0 CHF par défaut.
 */
final class AnthropicApiProvider implements AiProvider
{
    public const NAME = 'api_anthropic';

    /** Tarifs USD par million de jetons (entrée, sortie) ; modèle inconnu = le plus cher connu. */
    public const PRICES_USD = [LabelRequest::MODEL => [4.0, 20.0], LabelRequest::FALLBACK_MODEL => [5.0, 25.0]];

    /** Borne d'entrée d'une demande : photo (≤ 1568 px, ~3 300 jetons) + consignes + fiche. */
    public const INPUT_TOKENS_BOUND = 6000;

    /** Tentatives facturables au plus par demande (modèle demandé, puis repli). */
    public const ATTEMPTS_BOUND = 2;

    public function __construct(private ProposalWriter $writer, private Container $app) {}

    public function name(): string
    {
        return self::NAME;
    }

    public function billable(): bool
    {
        return true;
    }

    /** Borne haute en CHF : plafond de sortie, tarif le plus cher, deux tentatives, change figé. */
    public function estimate(AiJob $job): float
    {
        [$in, $out] = self::maxPrice();
        $usd = self::ATTEMPTS_BOUND * (self::INPUT_TOKENS_BOUND * $in + LabelRequest::MAX_TOKENS * $out) / 1_000_000;

        return round($usd * self::usdChf(), 2);
    }

    public function unavailableReason(): ?string
    {
        if (config('entretemps.ai.api_unlocked') !== true) {
            return 'Moteur « API Anthropic » verrouillé jusqu’à la validation de Lionel (facturation à l’usage).';
        }
        if ((string) config('entretemps.ai.api_key') === '') {
            return 'Clé de l’API Anthropic absente de l’hébergement (AI_ANTHROPIC_API_KEY).';
        }

        return null;
    }

    public function dispatch(array $jobs): void
    {
        if ($reason = $this->unavailableReason()) {
            throw new DispatchRefused($reason);
        }
        $client = $this->app->make(MessagesClient::class);
        // Une demande après l'autre : un refus certain renvoie les suivantes en file (AiDispatcher),
        // une issue incertaine les laisse « envoyées » sans nouvel essai.
        foreach ($jobs as $job) {
            if ($job->kind !== 'identification') {
                throw new DispatchRefused('Type de demande non pris en charge par l’API.');
            }
            $jpeg = self::photo($job);
            if ($jpeg === null) {
                AiLedger::release($job, 'aucune photo');
                $this->writer->finish($job, 'Aucune photo exploitable pour lire l’étiquette.', 0.0, self::NAME);

                continue;
            }
            $reply = $client->create(LabelRequest::params($job->bottle, $jpeg));
            $cost = self::cost($reply->model, $reply->inputTokens, $reply->outputTokens);
            $error = match ($reply->stopReason) {
                'refusal' => 'Lecture refusée par le modèle.',
                'max_tokens' => 'Réponse tronquée (plafond de sortie atteint).',
                default => $reply->text === null ? 'Réponse sans texte.' : null,
            };
            if ($error === null) {
                try {
                    $parsed = LabelResponse::parse($reply->text);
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
        [$in, $out] = self::PRICES_USD[$model] ?? self::maxPrice();

        return round(($input * $in + $output * $out) / 1_000_000 * self::usdChf(), 4);
    }

    /** @return array{0: float, 1: float} */
    private static function maxPrice(): array
    {
        return [max(array_column(self::PRICES_USD, 0)), max(array_column(self::PRICES_USD, 1))];
    }

    private static function usdChf(): float
    {
        return max(1.0, (float) config('entretemps.ai.api_usd_chf'));
    }

    /** Photo réduite à LabelRequest::PHOTO_SIDE, en JPEG ; décodage borné par BottlePhoto. */
    private static function photo(AiJob $job): ?string
    {
        $media = TaskPhoto::source($job);
        if (! $media) {
            return null;
        }
        $src = BottlePhoto::decode(Storage::disk('local')->path($media->path));
        $scale = min(1, LabelRequest::PHOTO_SIDE / max(imagesx($src), imagesy($src)));
        $w = max(1, (int) round(imagesx($src) * $scale));
        $h = max(1, (int) round(imagesy($src) * $scale));
        $out = imagecreatetruecolor($w, $h);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $src, 0, 0, 0, 0, $w, $h, imagesx($src), imagesy($src));
        imagedestroy($src);
        ob_start();
        imagejpeg($out, null, 85);
        imagedestroy($out);

        return (string) ob_get_clean();
    }
}
