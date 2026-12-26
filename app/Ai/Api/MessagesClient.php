<?php

namespace App\Ai\Api;

/**
 * Accès à l'API Messages d'Anthropic (décision 0030). Interface séparée pour que les tests
 * n'appellent jamais le réseau : seule SdkMessagesClient parle à l'API, et seulement si le
 * moteur est déverrouillé (AnthropicApiProvider).
 *
 * Erreurs : DispatchRefused = refus certain (rien n'a été traité ni facturé) ; toute autre
 * exception = issue incertaine (la réservation de coût reste engagée).
 */
interface MessagesClient
{
    /** @param  array<string, mixed>  $params  paramètres nommés de messages->create (SDK PHP officiel) */
    public function create(array $params): ApiReply;
}
