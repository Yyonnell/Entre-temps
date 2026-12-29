<?php

namespace App\Ai\Live;

use App\Ai\AiLedger;
use App\Ai\AiUsage;
use App\Ai\DispatchRefused;
use App\Ai\Gemini\GeminiClient;
use App\Ai\Gemini\GeminiLabelRequest;
use App\Ai\GeminiApiProvider;
use App\Models\AiJob;
use App\Support\WriteLock;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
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
    /** Corps envoyé au plus (octets) : évite un envoi anormal ; la borne de coût n'en dépend pas. */
    public const MAX_BODY_BYTES = 60_000;

    public const MAX_OUTPUT_TOKENS = 1500;

    public const TIMEOUT_SECONDS = 25;

    public function __construct(private Container $app, private GeminiApiProvider $gemini) {}

    /** Durée pendant laquelle une réponse validée est reprise pour des données strictement identiques. */
    public const REMEMBER_HOURS = 4;

    /** Moteur utilisable maintenant par la personne connectée, ou premier motif qui l'en empêche (décision 0070). */
    public function state(string $usage = AiUsage::SOMMELIER): LiveState
    {
        return LiveState::for($this->gemini, $usage);
    }

    /**
     * @param  string  $kind  type d'appel direct déclaré dans AiUsage
     * @param  array<string, mixed>  $payload  données minimisées, déjà passées par la liste blanche de l'usage
     * @param  array<string, mixed>  $schema
     * @param  string|list<string>|null  $jpeg  image(s) déjà réencodée(s) sans métadonnées, jointe(s) après les données
     * @param  bool  $repeatable  peut reprendre une réponse retenue (jamais pour le texte d'un invité)
     */
    public function ask(string $kind, string $system, array $payload, array $schema, bool $repeatable = false, string|array|null $jpeg = null, int $maxOutput = self::MAX_OUTPUT_TOKENS): LiveReply
    {
        $state = $this->state(AiUsage::forKind($kind));
        // Budget et nombre du jour : une réponse déjà obtenue reste consultable, un nouvel appel non.
        if (! $state->available() && ! in_array($state->status, [LiveState::BUDGET, LiveState::DAILY], true)) {
            return new LiveReply(null, $state->message);
        }
        $parts = [['text' => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]];
        foreach ((array) $jpeg as $image) {
            $parts[] = ['inlineData' => ['mimeType' => 'image/jpeg', 'data' => base64_encode($image)]];
        }
        $body = [
            'systemInstruction' => ['parts' => [['text' => $system]]],
            'contents' => [['role' => 'user', 'parts' => $parts]],
            'generationConfig' => [
                'maxOutputTokens' => $maxOutput,
                'thinkingConfig' => ['thinkingLevel' => 'minimal'],
                'responseMimeType' => 'application/json',
                'responseJsonSchema' => $schema,
            ],
        ];
        $json = json_encode($body, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
        // Consignes, données et structure entrent dans le repère, avec le modèle et le compte : le moindre changement
        // (note, fiche, profil, version des consignes) donne un autre repère, et rien ne passe d'un compte à l'autre.
        $key = $repeatable ? 'ia-reponse:'.hash('sha256', Auth::guard('web')->id().'|'.$kind.'|'.GeminiLabelRequest::MODEL.'|'.$json) : null;
        if ($key !== null && is_array($known = $this->recall($key))) {
            return new LiveReply($known, null, 0.0, $key, true);
        }
        // Image comptée à part : elle entre dans la borne de coût, qui couvre les limites absolues du modèle.
        if (GeminiApiProvider::textBytes($body) > self::MAX_BODY_BYTES) {
            return new LiveReply(null, 'Demande trop volumineuse pour le moteur.');
        }
        $bound = GeminiApiProvider::bound();
        // Jamais enregistré comme demande : seul le registre des coûts en garde la trace, sans contenu.
        $job = new AiJob(['uuid' => (string) Str::uuid7(), 'kind' => $kind, 'provider' => GeminiApiProvider::NAME]);
        if ($why = $this->reserve($job, $bound)) {
            return new LiveReply(null, $why);
        }

        try {
            $reply = $this->app->make(GeminiClient::class)->generate(GeminiLabelRequest::MODEL, $body, self::TIMEOUT_SECONDS);
        } catch (DispatchRefused $e) {
            AiLedger::release($job, AiLedger::note($job, $e->getMessage()));
            Log::warning('IA : appel refusé.', ['usage' => $kind, 'raison' => $e->getMessage()]);

            return new LiveReply(null, 'Demande refusée. '.$e->getMessage(), 0.0);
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

        AiLedger::measured($job, $cost, is_array($data) ? 'Réponse reçue.' : 'Réponse inexploitable.');

        return is_array($data) ? new LiveReply($data, null, $bound, $key) : new LiveReply(null, 'Réponse du moteur inexploitable.', $bound);
    }

    /** L'appelant a validé la réponse : elle resservira pour les mêmes données, chiffrée et pour quelques heures. */
    public function remember(LiveReply $reply): void
    {
        if ($reply->key !== null && $reply->data !== null && ! $reply->repeated) {
            Cache::put($reply->key, Crypt::encrypt($reply->data), now()->addHours(self::REMEMBER_HOURS));
        }
    }

    private function recall(string $key): mixed
    {
        try {
            return ($stored = Cache::get($key)) === null ? null : Crypt::decrypt($stored);
        } catch (DecryptException) {
            return null;
        }
    }

    /** Contrôle des plafonds et réservation d'un seul tenant, face à toute autre écriture ; motif du refus sinon. */
    private function reserve(AiJob $job, float $bound): ?string
    {
        if (! WriteLock::acquire()) {
            return 'Une restauration est en cours.';
        }
        try {
            // Relu sous le verrou : réglages, recette ou budget ont pu changer.
            $state = $this->state(AiUsage::forKind($job->kind));
            if (! $state->available()) {
                return $state->message;
            }
            AiLedger::reserve($job, $bound);

            return null;
        } finally {
            WriteLock::release();
        }
    }
}
