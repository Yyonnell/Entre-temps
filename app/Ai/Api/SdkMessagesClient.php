<?php

namespace App\Ai\Api;

use Anthropic\Client;
use Anthropic\Core\Exceptions\APIStatusException;
use App\Ai\DispatchRefused;
use GuzzleHttp\Client as GuzzleClient;
use RuntimeException;

/**
 * Client du SDK PHP officiel d'Anthropic (anthropic-ai/sdk). La clé est passée explicitement
 * (jamais lue de ANTHROPIC_API_KEY ni d'un profil local), aucun réessai automatique (un
 * réessai après une issue incertaine pourrait être facturé deux fois), délai borné.
 */
final class SdkMessagesClient implements MessagesClient
{
    public const TIMEOUT_SECONDS = 90.0;

    public function __construct(#[\SensitiveParameter] private string $apiKey) {}

    public function create(array $params): ApiReply
    {
        if ($this->apiKey === '') {
            throw new DispatchRefused('Clé de l’API Anthropic absente.');
        }
        $client = new Client(apiKey: $this->apiKey, requestOptions: [
            'transporter' => new GuzzleClient(['timeout' => self::TIMEOUT_SECONDS]),
            'maxRetries' => 0,
        ]);
        try {
            $message = $client->beta->messages->create(...$params);
        } catch (APIStatusException $e) {
            $status = (int) $e->status;
            // 4xx (sauf 408) : requête refusée avant traitement, non facturée. Le reste est incertain.
            if ($status >= 400 && $status < 500 && $status !== 408) {
                throw new DispatchRefused('API Anthropic : refus HTTP '.$status.($e->getType() ? ' ('.$e->getType().')' : '').'.');
            }
            throw new RuntimeException('API Anthropic : réponse HTTP '.$status.', prise en compte inconnue.');
        }
        $text = null;
        foreach ($message->content as $block) {
            if ($block->type === 'text') {
                $text = $block->text;
                break;
            }
        }

        return new ApiReply($message->stopReason, $text, $message->model, $message->usage->inputTokens, $message->usage->outputTokens);
    }
}
