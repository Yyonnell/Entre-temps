<?php

namespace App\Ai\Gemini;

use App\Ai\Api\ApiReply;
use App\Ai\DispatchRefused;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Client REST de l'API Gemini (generateContent). La clé passe dans l'en-tête `x-goog-api-key`
 * (jamais dans l'adresse, qui peut finir dans des journaux), aucun réessai automatique (un
 * réessai après une issue incertaine pourrait être facturé deux fois), délai borné.
 */
final class HttpGeminiClient implements GeminiClient
{
    public const ENDPOINT = 'https://generativelanguage.googleapis.com/v1beta/models/';

    public const TIMEOUT_SECONDS = 90;

    public function __construct(#[\SensitiveParameter] private string $apiKey) {}

    public function generate(string $model, array $body, int $timeout = self::TIMEOUT_SECONDS): ApiReply
    {
        if ($this->apiKey === '') {
            throw new DispatchRefused('Clé de l’API Gemini absente.');
        }
        if (! preg_match('/^[a-z0-9.\-]+$/', $model)) {
            throw new DispatchRefused('Modèle Gemini invalide.');
        }
        try {
            $response = Http::withHeaders(['x-goog-api-key' => $this->apiKey])
                ->acceptJson()->timeout($timeout)
                ->post(self::ENDPOINT.$model.':generateContent', $body);
        } catch (ConnectionException) {
            throw new RuntimeException('API Gemini : délai ou connexion interrompue, prise en compte inconnue.');
        }
        $status = $response->status();
        // 4xx (sauf 408) : requête refusée avant traitement, non facturée. Le reste est incertain.
        if ($status >= 400 && $status < 500 && $status !== 408) {
            $reason = $response->json('error.status');
            throw new DispatchRefused('API Gemini : refus HTTP '.$status.(in_array($reason, self::STATUSES, true) ? " ({$reason})" : '').'.', $status, self::motive($response->json('error.message')));
        }
        if (! $response->successful()) {
            throw new RuntimeException('API Gemini : réponse HTTP '.$status.', prise en compte inconnue.');
        }

        return self::reply($model, (array) $response->json());
    }

    /** Codes d'état publiés par le fournisseur ; tout autre texte est ignoré. */
    private const STATUSES = ['INVALID_ARGUMENT', 'FAILED_PRECONDITION', 'PERMISSION_DENIED', 'UNAUTHENTICATED', 'NOT_FOUND', 'RESOURCE_EXHAUSTED', 'OUT_OF_RANGE', 'CANCELLED'];

    /** Motifs prédéfinis, reconnus dans l'explication du fournisseur. Celle-ci peut reprendre la demande : elle n'est jamais gardée. */
    private const MOTIVES = ['cle' => '/api.?key/i', 'structure' => '/schema|too many states|response_?json/i', 'taille' => '/token count|too large|exceeds/i', 'image' => '/image|inline_?data|mime/i'];

    private static function motive(mixed $message): string
    {
        foreach (is_string($message) ? self::MOTIVES : [] as $motive => $pattern) {
            if (preg_match($pattern, $message) === 1) {
                return $motive;
            }
        }

        return 'autre';
    }

    /**
     * Réponse réduite à ce que l'application lit. Un blocage (invite ou réponse) devient le motif
     * « refusal » ; une réponse coupée, « max_tokens ». Les jetons de réflexion sont facturés comme
     * des jetons de sortie. Le relevé n'est complet que si le total annoncé est exactement la somme lue ; un écart est
     * compté en sortie, au tarif le plus haut, et la réservation reste entière.
     *
     * @param  array<string, mixed>  $json
     */
    public static function reply(string $model, array $json): ApiReply
    {
        $usage = is_array($json['usageMetadata'] ?? null) ? $json['usageMetadata'] : [];
        $in = (int) ($usage['promptTokenCount'] ?? 0);
        $out = (int) ($usage['candidatesTokenCount'] ?? 0) + (int) ($usage['thoughtsTokenCount'] ?? 0);
        $total = is_int($usage['totalTokenCount'] ?? null) ? $usage['totalTokenCount'] : 0;
        $complete = $in > 0 && $out > 0 && $total === $in + $out;
        $out = max($out, $total - $in);
        $served = is_string($json['modelVersion'] ?? null) ? $json['modelVersion'] : $model;
        if (isset($json['promptFeedback']['blockReason'])) {
            return new ApiReply('refusal', null, $served, $in, $out, $complete);
        }
        $candidate = is_array($json['candidates'][0] ?? null) ? $json['candidates'][0] : [];
        $finish = (string) ($candidate['finishReason'] ?? '');
        $text = null;
        foreach ((array) ($candidate['content']['parts'] ?? []) as $part) {
            if (is_array($part) && is_string($part['text'] ?? null) && ! ($part['thought'] ?? false)) {
                $text = ($text ?? '').$part['text'];
            }
        }
        $stop = match ($finish) {
            'STOP' => 'end_turn',
            'MAX_TOKENS' => 'max_tokens',
            'SAFETY', 'RECITATION', 'BLOCKLIST', 'PROHIBITED_CONTENT', 'SPII', 'IMAGE_SAFETY' => 'refusal',
            default => $finish === '' ? null : 'other',
        };

        return new ApiReply($stop, $text, $served, $in, $out, $complete);
    }
}
