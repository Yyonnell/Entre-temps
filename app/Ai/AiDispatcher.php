<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\AuditLog;
use App\Models\Bottle;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * File des demandes IA : création sans doublon, envoi groupé lancé à la main, plafonds
 * (demandes par jour, coûts), réessais plafonnés. Aucun envoi automatique ni bascule vers un
 * autre moteur : si le moteur choisi échoue, les demandes attendent.
 */
final class AiDispatcher
{
    public function __construct(private Container $app) {}

    public function provider(): AiProvider
    {
        return match (AiSettings::all()['provider']) {
            'tache_claude' => $this->app->make(ClaudeTaskProvider::class),
            default => $this->app->make(SimulatedProvider::class),
        };
    }

    /** Une seule demande ouverte par bouteille et par type : la demande existante est renvoyée. */
    public function request(Bottle $bottle, string $kind): AiJob
    {
        if (! AiSettings::all()['enabled']) {
            throw new RuntimeException('La saisie assistée est désactivée (Plus › IA).');
        }
        $open = AiJob::query()->where('bottle_id', $bottle->id)->where('kind', $kind)->whereIn('status', AiJob::OPEN)->first();
        if ($open) {
            return $open;
        }
        $provider = $this->provider();
        $job = new AiJob(['uuid' => (string) Str::uuid7(), 'bottle_id' => $bottle->id, 'kind' => $kind, 'provider' => $provider->name()]);
        $job->estimated_cost_chf = $provider->estimate($job);
        $job->save();

        return $job;
    }

    /**
     * Envoie les demandes en attente, dans la limite du jour et d'un envoi groupé.
     *
     * @return array{sent: int, failed: int, left: int, message: ?string}
     */
    public function launch(): array
    {
        $s = AiSettings::all();
        if (! $s['enabled']) {
            throw new RuntimeException('La saisie assistée est désactivée (Plus › IA).');
        }
        $provider = $this->provider();
        if ($reason = $provider->unavailableReason()) {
            throw new RuntimeException($reason);
        }
        $room = max(0, $s['daily_jobs'] - AiBudget::jobsToday());
        $pending = AiJob::query()->where('status', AiJob::PENDING)->orderBy('id');
        if ($room === 0) {
            return ['sent' => 0, 'failed' => 0, 'left' => (clone $pending)->count(), 'message' => 'Limite du jour atteinte ('.$s['daily_jobs'].' demandes).'];
        }
        $jobs = [];
        $message = null;
        foreach ((clone $pending)->with('bottle.category')->limit(min($room, $s['batch_size']))->get() as $job) {
            // Le moteur peut avoir changé depuis la création de la demande : nouvelle estimation.
            $job->provider = $provider->name();
            $job->estimated_cost_chf = $provider->estimate($job);
            if ($refusal = AiBudget::refusal($provider, $job->estimated_cost_chf)) {
                $message = $refusal;
                break;
            }
            $job->forceFill(['status' => AiJob::SENT, 'dispatched_at' => now(), 'attempts' => $job->attempts + 1, 'error' => null])->save();
            $jobs[] = $job;
        }
        $failed = 0;
        $sent = 0;
        if ($jobs) {
            try {
                $provider->dispatch($jobs);
                $sent = count($jobs);
                AuditLog::record('ai.dispatched', null, ['provider' => $provider->name(), 'jobs' => $sent]);
            } catch (\Throwable $e) {
                $message = mb_substr($e->getMessage(), 0, 300);
                foreach ($jobs as $job) {
                    $job->refresh();
                    if ($job->status !== AiJob::SENT) {
                        continue;
                    }
                    $exhausted = $job->attempts >= $s['max_attempts'];
                    $failed += $exhausted ? 1 : 0;
                    // Un envoi refusé ne compte ni dans le jour ni dans les coûts engagés.
                    $job->forceFill([
                        'status' => $exhausted ? AiJob::FAILED : AiJob::PENDING,
                        'dispatched_at' => null,
                        'error' => $message,
                        'finished_at' => $exhausted ? now() : null,
                    ])->save();
                }
                AuditLog::record('ai.dispatch_failed', null, ['provider' => $provider->name(), 'error' => $message]);
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'left' => (clone $pending)->count(), 'message' => $message];
    }
}
