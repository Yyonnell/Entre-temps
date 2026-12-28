<?php

namespace App\Ai\Live;

use App\Ai\AiBudget;
use App\Ai\AiLedger;
use App\Ai\AiSettings;
use App\Ai\AiUsage;
use App\Ai\DispatchRefused;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\GeminiApiProvider;
use App\Ai\TrialScope;
use App\Models\AiJob;
use App\Support\WriteLock;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Appel direct du moteur réel (décision 0065) pour les usages sans file : conseil aux invités, avis sur une offre,
 * parcours, lecture du profil. Mêmes plafonds et même registre que la file. La borne de coût est réservée sous le
 * verrou des écritures AVANT l'appel, puis le verrou est rendu : l'appel ne bloque personne. Sans moteur réel choisi
 * et disponible, ou au premier refus, l'appelant garde sa réponse locale.
 */
final class LiveEngine
{
    /** Corps envoyé au plus (octets). Un jeton couvre au moins un octet : la borne d'entrée est donc sûre. */
    public const MAX_BODY_BYTES = 60_000;

    public const MAX_OUTPUT_TOKENS = 1500;

    public const TIMEOUT_SECONDS = 25;

    public function __construct(private Container $app, private GeminiApiProvider $gemini) {}

    /** Moteur réel choisi et activé, recette ouverte, demande venant d'un hôte connecté. */
    public function active(): bool
    {
        $s = AiSettings::all();

        return $s['enabled'] && $s['provider'] === GeminiApiProvider::NAME && $this->gemini->unavailableReason() === null && TrialScope::byHost();
    }

    /**
     * @param  string  $kind  type d'appel direct déclaré dans AiUsage
     * @param  array<string, mixed>  $payload  données minimisées, déjà passées par la liste blanche de l'usage
     * @param  array<string, mixed>  $schema
     */
    public function ask(string $kind, string $system, array $payload, array $schema): LiveReply
    {
        if (! $this->active()) {
            return new LiveReply(null, 'Moteur réel non activé.');
        }
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]]]],
            'generationConfig' => [
                'maxOutputTokens' => self::MAX_OUTPUT_TOKENS,
                'thinkingConfig' => ['thinkingLevel' => 'minimal'],
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => $schema,
            ],
        ];
        $bytes = strlen(json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        if ($bytes > self::MAX_BODY_BYTES) {
            return new LiveReply(null, 'Demande trop volumineuse pour le moteur.');
        }
        $bound = GeminiApiProvider::bound($bytes);
        // Jamais enregistré comme demande : seul le registre des coûts en garde la trace, sans contenu.
        $job = new AiJob(['uuid' => (string) Str::uuid7(), 'kind' => $kind, 'provider' => GeminiApiProvider::NAME]);
        if ($why = $this->reserve($job, $bound)) {
            return new LiveReply(null, $why);
        }

        try {
            $reply = $this->app->make(GeminiClient::class)->generate(GeminiLabelRequest::MODEL, $body, self::TIMEOUT_SECONDS);
        } catch (DispatchRefused $e) {
            AiLedger::release($job, 'refus certain');
            Log::warning('IA : appel refusé.', ['usage' => $kind, 'raison' => $e->getMessage()]);

            return new LiveReply(null, 'Le moteur a refusé la demande.', 0.0);
        } catch (\Throwable $e) {
            // Prise en compte inconnue : la réservation reste engagée, aucun nouvel essai.
            Log::warning('IA : issue incertaine.', ['usage' => $kind, 'raison' => $e::class]);

            return new LiveReply(null, 'Le moteur n’a pas répondu.', $bound);
        }
        $cost = GeminiApiProvider::cost($reply->model, $reply->inputTokens, $reply->outputTokens);
        if ($cost > $bound) {
            GeminiApiProvider::overrun($job, $cost);
        }
        $data = $reply->stopReason === 'end_turn' ? json_decode((string) $reply->text, true) : null;

        return is_array($data) ? new LiveReply($data, null, $bound) : new LiveReply(null, 'Réponse du moteur inexploitable.', $bound);
    }

    /** Contrôle des plafonds et réservation d'un seul tenant, face à toute autre écriture ; motif du refus sinon. */
    private function reserve(AiJob $job, float $bound): ?string
    {
        if (! WriteLock::acquire()) {
            return 'Une restauration est en cours.';
        }
        try {
            if (AiBudget::jobsToday() >= AiSettings::all()['daily_jobs']) {
                return 'Nombre de demandes du jour atteint.';
            }
            if ($refusal = AiBudget::refusal($this->gemini, $bound, AiUsage::forKind($job->kind))) {
                return $refusal;
            }
            AiLedger::reserve($job, $bound);

            return null;
        } finally {
            WriteLock::release();
        }
    }
}
