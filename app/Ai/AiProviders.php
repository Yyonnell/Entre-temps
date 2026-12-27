<?php

namespace App\Ai;

use Illuminate\Contracts\Container\Container;

/**
 * Registre des moteurs (décision 0030) : un seul endroit pour les déclarer, les choisir et les
 * décrire dans Plus › IA. Ajouter un moteur = une classe AiProvider + une ligne ici, sans
 * toucher à la file, aux plafonds ni aux écrans. Le moteur par défaut reste le simulé.
 */
final class AiProviders
{
    public const DEFAULT = SimulatedProvider::NAME;

    /** @var array<string, array{class: class-string<AiProvider>, label: string}> */
    public const ALL = [
        SimulatedProvider::NAME => ['class' => SimulatedProvider::class, 'label' => 'Simulé (aucune IA, aucun coût)'],
        ClaudeTaskProvider::NAME => ['class' => ClaudeTaskProvider::class, 'label' => 'Tâche Claude Code (abonnement)'],
        GeminiApiProvider::NAME => ['class' => GeminiApiProvider::class, 'label' => 'API Gemini (Google, clé facturée à l’usage)'],
        AnthropicApiProvider::NAME => ['class' => AnthropicApiProvider::class, 'label' => 'API Anthropic (clé de la Console, facturée à l’usage)'],
    ];

    public function __construct(private Container $app) {}

    /** @return list<string> */
    public static function names(): array
    {
        return array_keys(self::ALL);
    }

    public function make(string $name): AiProvider
    {
        return $this->app->make((self::ALL[$name] ?? self::ALL[self::DEFAULT])['class']);
    }

    /** @return list<array{name: string, label: string, billable: bool, unavailable: ?string}> */
    public function describe(): array
    {
        $out = [];
        foreach (self::ALL as $name => $def) {
            $p = $this->make($name);
            $out[] = ['name' => $name, 'label' => $def['label'], 'billable' => $p->billable(), 'unavailable' => $p->unavailableReason()];
        }

        return $out;
    }
}
