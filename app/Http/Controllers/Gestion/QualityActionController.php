<?php

namespace App\Http\Controllers\Gestion;

use App\Ai\AiBudget;
use App\Ai\AiDispatcher;
use App\Ai\AiLedger;
use App\Ai\AiSettings;
use App\Ai\AiUsage;
use App\Http\Controllers\Controller;
use App\Models\AiJob;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Quality\QualityActions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Actions qualité (lot 6g, décision 0037) : compléter, vérifier, améliorer, pour une fiche ou un
 * groupe. L'estimation est une lecture seule, sans appel. « Lancer l'analyse » prépare puis envoie, d'un seul geste, les
 * demandes de cette estimation précise et elles seules (décision 0101) : la préparation rend leurs identifiants, l'envoi les
 * nomme. Moteur verrouillé, limites et plafonds s'appliquent à l'envoi comme pour toute demande.
 */
class QualityActionController extends Controller
{
    public const MAX_BOTTLES = 100;

    public function __construct(private AiDispatcher $dispatcher) {}

    public function estimate(Request $request): JsonResponse
    {
        [$action, $bottles] = $this->input($request);

        return response()->json($this->estimation($action, $bottles));
    }

    public function prepare(Request $request): JsonResponse
    {
        [$action, $bottles] = $this->input($request);
        $request->validate(['estimate_chf' => ['required', 'numeric', 'min:0'], 'eligible' => ['sometimes', 'array', 'max:'.self::MAX_BOTTLES], 'eligible.*' => ['uuid']]);
        $estimation = $this->estimation($action, $bottles);
        if (! $estimation['enabled']) {
            throw ValidationException::withMessages(['action' => 'La saisie assistée est désactivée (Paramètres › IA).']);
        }
        // Le coût ou les fiches concernées ont pu changer depuis l'affichage : nouvelle estimation à valider.
        $now = collect($estimation['items'])->where('eligible', true)->pluck('id')->sort()->values()->all();
        $seen = $request->has('eligible') ? collect($request->input('eligible'))->unique()->sort()->values()->all() : $now;
        if (abs((float) $request->input('estimate_chf') - $estimation['total_chf']) > 0.004 || $seen !== $now) {
            return response()->json(['message' => 'L’estimation a changé : vérifiez-la avant de valider.', 'estimation' => $estimation], 409);
        }
        $eligible = collect($estimation['items'])->where('eligible', true)->pluck('id');
        $created = DB::transaction(fn () => $bottles->whereIn('uuid', $eligible)
            ->map(fn (Bottle $b) => $this->dispatcher->request($b, $action))
            ->filter(fn (AiJob $j) => $j->wasRecentlyCreated)->pluck('uuid')->values()->all());
        AuditLog::record('ai.quality_prepared', null, ['action' => $action, 'jobs' => count($created), 'estimate_chf' => $estimation['total_chf']]);

        return response()->json(['prepared' => count($created), 'jobs' => $created, 'skipped' => count($estimation['items']) - $eligible->count(), 'estimate_chf' => $estimation['total_chf']], 201);
    }

    /** @return array{0: string, 1: Collection<int, Bottle>} */
    private function input(Request $request): array
    {
        $data = $request->validate([
            'action' => ['required', Rule::in(QualityActions::KINDS)],
            'bottles' => ['required', 'array', 'min:1', 'max:'.self::MAX_BOTTLES],
            'bottles.*' => ['uuid'],
        ], ['bottles.max' => self::MAX_BOTTLES.' fiches au plus par action groupée.']);
        // Fiches en cours seulement ; un brouillon simulé n'est jamais traité comme une vraie fiche.
        $bottles = Bottle::query()->whereIn('uuid', array_unique($data['bottles']))->whereNull('archived_at')
            ->where(fn ($w) => $w->whereNull('draft_source')->orWhere('draft_source', '<>', Bottle::DRAFT_SIMULATION))
            ->with('category')->orderBy('name')->get();
        if ($bottles->isEmpty()) {
            throw ValidationException::withMessages(['bottles' => 'Aucune fiche en cours dans la sélection.']);
        }

        return [$data['action'], $bottles];
    }

    /**
     * @param  Collection<int, Bottle>  $bottles
     * @return array<string, mixed>
     */
    private function estimation(string $action, Collection $bottles): array
    {
        $s = AiSettings::all();
        $provider = $this->dispatcher->provider();
        $open = AiJob::query()->whereIn('bottle_id', $bottles->pluck('id'))->where('kind', $action)
            ->whereIn('status', AiJob::OPEN)->pluck('bottle_id')->all();
        $items = $bottles->map(function (Bottle $b) use ($action, $provider, $open) {
            $queued = in_array($b->id, $open, true);
            $job = new AiJob(['kind' => $action, 'bottle_id' => $b->id, 'provider' => $provider->name()]);
            $job->setRelation('bottle', $b);

            return [
                'id' => $b->uuid, 'name' => $b->name, 'eligible' => ! $queued,
                'reason' => $queued ? 'Demande déjà en file pour cette action.' : null,
                'estimate_chf' => $queued ? 0.0 : round($provider->estimate($job), 2),
            ];
        })->values();
        $eligible = $items->where('eligible', true);
        $total = round((float) $eligible->sum('estimate_chf'), 2);
        $usage = AiUsage::forKind($action);
        $cap = $s[AiUsage::settingKey($usage)] ?? null;
        $monthLeft = round(max(0, AiBudget::monthlyCap() - AiBudget::monthSpent()), 2);
        $usageLeft = $cap === null ? null : round(max(0, $cap - AiLedger::monthCommitted($usage)), 2);
        $warnings = [];
        if ($reason = $provider->unavailableReason()) {
            $warnings[] = $reason;
        }
        if ($provider->billable()) {
            $max = (float) $eligible->max('estimate_chf');
            if ($max > $s['job_cap_chf']) {
                $warnings[] = sprintf('Coût maximal d’une demande (%.2f CHF) supérieur au plafond par demande (%.2f CHF) : elle sera refusée à l’envoi.', $max, $s['job_cap_chf']);
            }
            if ($total > min($monthLeft, $usageLeft ?? INF)) {
                $warnings[] = 'L’ensemble dépasse le budget restant : l’envoi s’arrêtera au plafond, le reste ne sera pas lancé.';
            }
        }
        if ($eligible->count() > $s['daily_jobs']) {
            $warnings[] = sprintf('Plus de demandes que la limite du jour (%d) : les suivantes ne seront pas lancées aujourd’hui.', $s['daily_jobs']);
        }

        return [
            'action' => $action,
            'label' => QualityActions::LABELS[$action],
            'enabled' => (bool) $s['enabled'],
            'provider' => $provider->name(),
            'billable' => $provider->billable(),
            'unavailable' => $provider->unavailableReason(),
            'today_left' => max(0, $s['daily_jobs'] - AiBudget::jobsToday()),
            'count' => $eligible->count(),
            'total_chf' => $total,
            'month_left_chf' => $monthLeft,
            'usage' => ['key' => $usage, 'label' => AiUsage::LABELS[$usage], 'left_chf' => $usageLeft],
            'warnings' => $warnings,
            'items' => $items->all(),
        ];
    }
}
