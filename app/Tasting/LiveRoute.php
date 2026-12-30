<?php

namespace App\Tasting;

use App\Advice\GuestAiAdvisor;
use App\Advice\LiveAdvice;
use App\Ai\AiUsage;
use App\Ai\Live\LiveEngine;
use App\Ai\Live\LiveText;
use App\Models\Axis;
use App\Models\Bottle;
use App\Models\TastingEvent;

/**
 * Parcours composé par le moteur réel (décision 0065), parmi les seules références autorisées. Le serveur vérifie la
 * composition avec les règles du parcours local (décision 0053) : l'intensité ne redescend jamais et le fumé ferme la
 * marche. Au moindre écart, le parcours local est gardé. Les profils des invités n'influencent que le parcours local, ils ne
 * sont jamais envoyés, même en moyenne : quand ils comptent, ce parcours-là est rendu, sans appel (décision 0083). Rien n'est écrit : l'hôte applique ou non ce qu'il voit.
 */
final class LiveRoute
{
    public const SOURCE = 'Composé par IA (Gemini) parmi vos références, à vérifier';

    public function __construct(private LiveEngine $engine) {}

    /** @return array<string, mixed> */
    public function suggest(TastingEvent $event, int $count, ?string $category, ?GroupTaste $tastes): array
    {
        $local = RouteSuggester::suggest($event, $count, $category, $tastes);
        // Moins de trois bouteilles : rien à composer, donc aucun appel.
        if (count($local['steps']) < RouteSuggester::MIN) {
            return $local;
        }
        // Goûts demandés et connus : une composition qui les ignore ne remplace pas celle qui en tient compte.
        if ($tastes !== null && $tastes->used > 0) {
            $local['notes'][] = 'Parcours composé ici, sans IA : les goûts de vos invités ne lui sont jamais envoyés. Pour une composition par l’IA, décochez les profils.';

            return $local;
        }
        $keys = Axis::query()->pluck('key', 'id');
        $pool = RouteSuggester::authorised($category)
            ->with(['category:id,name', 'axisValues'])->orderBy('name')->get()
            ->map(fn (Bottle $b) => ['bottle' => $b, 'axes' => $b->axisValues->whereNotNull('value')->mapWithKeys(fn ($v) => [$keys[$v->axis_id] => (int) $v->value])->all()])
            ->filter(fn (array $r) => isset($r['axes']['intensite']))->values();
        $rows = $pool->map(fn (array $r, int $i) => array_filter([
            'ref' => 'r'.($i + 1), 'nom' => $r['bottle']->name, 'type' => $r['bottle']->category?->name, 'degre' => $r['bottle']->abv !== null ? (float) $r['bottle']->abv : null, 'intensites_sur_5' => $r['axes'],
        ], fn ($v) => $v !== null))->all();
        $reply = $this->engine->ask(AiUsage::ROUTE,
            "Tu composes un parcours de dégustation de spiritueux pour un hôte que tu vouvoies. Choisis exactement « nombre » références de la liste, sans répétition. Ordonne-les de la moins à la plus intense (intensite croissante ou égale) ; les références fumées (fume de 3 ou plus) viennent en dernier. Tiens compte du thème. Donne une raison courte par étape.\n".LiveText::RULES,
            array_filter(['nombre' => count($local['steps']), 'theme' => GuestAiAdvisor::sanitize((string) $event->theme), 'references' => $rows], fn ($v) => $v !== '' && $v !== []),
            LiveText::object(['steps' => ['type' => 'array', 'items' => LiveText::object(['ref' => ['type' => 'string'], 'reason' => ['type' => 'string']])]]), repeatable: true);
        $steps = [];
        $last = 0;
        $smoky = false;
        $valid = is_array($reply->data['steps'] ?? null) && count($reply->data['steps']) === count($local['steps']);
        foreach ($valid ? $reply->data['steps'] : [] as $step) {
            $r = is_array($step) && is_string($step['ref'] ?? null) && preg_match('/\Ar([1-9]\d{0,3})\z/', $step['ref'], $m) ? $pool->get((int) $m[1] - 1) : null;
            $smoke = ($r['axes']['fume'] ?? 0) >= 3;
            $reason = LiveText::clean($step['reason'] ?? null, 220);
            if ($r === null || $reason === null || isset($steps[$r['bottle']->uuid]) || $r['axes']['intensite'] < $last || ($smoky && ! $smoke)) {
                $valid = false;
                break;
            }
            [$last, $smoky] = [$r['axes']['intensite'], $smoke];
            $steps[$r['bottle']->uuid] = ['position' => count($steps) + 1, 'bottle' => $r['bottle']->uuid, 'name' => $r['bottle']->name, 'category' => $r['bottle']->category?->name, 'reason' => $reason];
        }
        if (! $valid) {
            $local['notes'][] = $reply->data === null ? LiveAdvice::message($reply).' Parcours local proposé.' : 'La composition de l’IA ne respectait pas la progression : parcours local proposé.';

            return $local;
        }

        $this->engine->remember($reply);
        $local['notes'] = array_values(array_filter([$local['short'], $tastes?->note()]));

        return ['source' => self::SOURCE.LiveAdvice::repeated($reply), 'steps' => array_values($steps)] + $local;
    }
}
