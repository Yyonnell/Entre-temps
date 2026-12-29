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
        return $this->app->make(AiProviders::class)->make(AiSettings::all()['provider']);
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
     * Envoie les demandes en attente, dans la limite du jour et d'un envoi groupé. Un geste qui crée ses demandes les nomme :
     * lui seul part, jamais ce qui attendait déjà ailleurs.
     *
     * @param  ?Bottle  $only  demandes de cette fiche seulement
     * @param  ?list<string>  $uuids  ces demandes seulement ; une liste vide n'envoie rien
     * @return array{sent: int, failed: int, left: int, message: ?string}
     */
    public function launch(?Bottle $only = null, ?array $uuids = null): array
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
        $pending = AiJob::query()->where('status', AiJob::PENDING)->when($only, fn ($q) => $q->where('bottle_id', $only->id))
            ->when($uuids !== null, fn ($q) => $q->whereIn('uuid', $uuids))->orderBy('id');
        if ($room === 0) {
            return ['sent' => 0, 'failed' => 0, 'left' => (clone $pending)->count(), 'message' => 'Limite du jour atteinte ('.$s['daily_jobs'].' demandes).'];
        }
        // Appelé sous le verrou des écritures (middleware serialize.writes) : contrôle du plafond
        // et réservation de la borne de coût sont atomiques vis-à-vis des autres écritures.
        $jobs = [];
        $message = null;
        foreach ((clone $pending)->with('bottle.category')->limit(min($room, $s['batch_size']))->get() as $job) {
            // Le moteur peut avoir changé depuis la création de la demande : nouvelle borne de coût.
            $job->provider = $provider->name();
            $job->estimated_cost_chf = $provider->estimate($job);
            if ($refusal = AiBudget::refusal($provider, $job->estimated_cost_chf, AiUsage::forKind($job->kind))) {
                $message = $refusal;
                break;
            }
            AiLedger::reserve($job, $job->estimated_cost_chf);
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
            } catch (DispatchRefused $e) {
                // Refus certain : réservation libérée, la demande retourne en file (ou en échec).
                $message = mb_substr($e->getMessage(), 0, 300);
                foreach ($jobs as $job) {
                    $job->refresh();
                    if ($job->status !== AiJob::SENT) {
                        continue;
                    }
                    AiLedger::release($job, $message);
                    $exhausted = $job->attempts >= $s['max_attempts'];
                    $failed += $exhausted ? 1 : 0;
                    $job->forceFill([
                        'status' => $exhausted ? AiJob::FAILED : AiJob::PENDING,
                        'dispatched_at' => null,
                        'error' => $message,
                        'finished_at' => $exhausted ? now() : null,
                    ])->save();
                }
                AuditLog::record('ai.dispatch_failed', null, ['provider' => $provider->name(), 'error' => $message]);
            } catch (\Throwable $e) {
                // Incertain (délai dépassé, connexion coupée) : l'appel a pu être pris en compte.
                // La réservation reste engagée et la demande reste « envoyée » : pas de nouvel essai
                // automatique, qui risquerait un double appel. Lionel peut l'annuler.
                $message = 'Envoi incertain : '.mb_substr($e->getMessage(), 0, 250).' La réservation de coût est maintenue ; annulez la demande si la tâche ne répond pas.';
                foreach ($jobs as $job) {
                    // Une demande déjà close par le moteur (traitement synchrone) garde son issue.
                    if ($job->refresh()->status === AiJob::SENT || $job->status === AiJob::RUNNING) {
                        $job->forceFill(['error' => $message])->save();
                    }
                }
                AuditLog::record('ai.dispatch_uncertain', null, ['provider' => $provider->name(), 'error' => mb_substr($e->getMessage(), 0, 300)]);
            }
        }

        return ['sent' => $sent, 'failed' => $failed, 'left' => (clone $pending)->count(), 'message' => $message];
    }
}
