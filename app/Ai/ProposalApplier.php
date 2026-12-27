<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\AiProposal;
use App\Models\AuditLog;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use App\Models\Source;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Décision explicite de Lionel, champ par champ (décision 0017, 2b) : une proposition acceptée
 * est écrite dans la fiche avec sa source et sa certitude (estimée ou sourcée) ; une
 * proposition refusée est seulement marquée. Un champ vérifié par Lionel n'est jamais remplacé.
 * Rien n'est publié : la publication reste un geste séparé.
 */
final class ProposalApplier
{
    private const TASTING = ['character', 'description', 'nose', 'palate', 'finish'];

    /**
     * @param  list<string>  $accept
     * @param  list<string>  $refuse
     * @param  array<string, string>  $replace  jeton de la valeur actuelle vue par l'hôte, par champ remplacé (lot 9F)
     * @return array{applied: list<string>, refused: list<string>}
     */
    public function decide(AiJob $job, array $accept, array $refuse, array $replace = []): array
    {
        if (array_intersect($accept, $refuse)) {
            throw ValidationException::withMessages(['accept' => 'Un champ ne peut pas être à la fois accepté et refusé.']);
        }

        return DB::transaction(function () use ($job, $accept, $refuse, $replace) {
            $job = AiJob::query()->whereKey($job->id)->lockForUpdate()->firstOrFail();
            if ($job->status !== AiJob::DONE) {
                throw ValidationException::withMessages(['accept' => 'La demande n’est pas terminée : ses propositions ne peuvent pas encore être appliquées.']);
            }
            $bottle = $job->bottle()->lockForUpdate()->firstOrFail();
            $simulated = $job->provider === SimulatedProvider::NAME;
            $rules = $job->provider === AuditRules::NAME;
            if ($simulated && $accept) {
                self::assertSimulationTarget($bottle);
            }
            $pending = $job->proposals()->where('status', 'proposee')->get()->keyBy('field');
            foreach ([...$accept, ...$refuse] as $field) {
                if (! $pending->has($field)) {
                    throw ValidationException::withMessages(['accept' => "Aucune proposition en attente pour « {$field} »."]);
                }
            }
            $verified = FieldProvenance::query()->where('bottle_id', $bottle->id)->where('certainty', 'verified_by_owner')
                ->pluck('field')->all();
            $applied = [];
            foreach ($accept as $field) {
                /** @var AiProposal $p */
                $p = $pending[$field];
                $key = $this->provenanceKey($field);
                if (in_array($key, $verified, true)) {
                    throw ValidationException::withMessages(['accept' => "« {$field} » est vérifié par vous : il n’est pas remplacé."]);
                }
                if ($rules) {
                    if ($bottle->draft_source === Bottle::DRAFT_SIMULATION) {
                        throw ValidationException::withMessages(['accept' => 'Brouillon simulé : l’audit ne s’y applique pas.']);
                    }
                    // Correction mécanique : refusée si la fiche a changé depuis l'audit ; la
                    // provenance du champ (sourcé, vérifié…) reste celle de la donnée d'origine.
                    if (! AuditRules::stillValid($bottle, $field, $p->value)) {
                        throw ValidationException::withMessages(['accept' => "« {$field} » a changé depuis l’audit : relancez l’audit."]);
                    }
                    $bottle->setAttribute($field, $p->value);
                    $p->forceFill(['status' => 'acceptee', 'decided_at' => now()])->save();
                    $applied[] = $field;

                    continue;
                }
                // Lot 9F (décision 0053) : corriger une valeur existante exige une source vérifiable et la
                // confirmation explicite de la valeur remplacée, telle que l'hôte l'a vue ; jamais d'écrasement automatique.
                if (! $simulated && self::replaces($bottle->getAttribute($field), $p->value)) {
                    if (! $p->source_url || $p->is_estimate) {
                        throw ValidationException::withMessages(['accept' => "« {$field} » a déjà une valeur : une correction non sourcée ne la remplace pas."]);
                    }
                    if (($replace[$field] ?? null) !== self::token($bottle->getAttribute($field))) {
                        throw ValidationException::withMessages(['accept' => "« {$field} » a déjà une valeur ou a changé : confirmez le remplacement de la valeur affichée."]);
                    }
                }
                $bottle->setAttribute($field, $p->value);
                $source = $simulated ? $this->simulationSource($bottle->id) : $this->source($bottle->id, $p);
                $fp = FieldProvenance::query()->firstOrNew(['bottle_id' => $bottle->id, 'field' => $key]);
                $fp->fill($simulated
                    // Une donnée simulée n'est jamais « sourcée », quelle que soit la proposition.
                    ? ['certainty' => 'estimated', 'confidence' => 'low', 'note' => self::SIMULATION_NOTE]
                    : [
                        'certainty' => $p->is_estimate ? 'estimated' : 'sourced',
                        'confidence' => $p->confidence >= 0.8 ? 'high' : ($p->confidence >= 0.5 ? 'medium' : 'low'),
                        'note' => 'Proposition IA acceptée ('.$job->provider.')',
                    ])->save();
                $fp->sources()->sync([$source->id]);
                $p->forceFill(['status' => 'acceptee', 'decided_at' => now()])->save();
                $applied[] = $field;
            }
            if ($applied) {
                if ($simulated) {
                    $bottle->draft_source = Bottle::DRAFT_SIMULATION;
                }
                $bottle->save();
            }
            foreach ($refuse as $field) {
                $pending[$field]->forceFill(['status' => 'refusee', 'decided_at' => now()])->save();
            }
            AuditLog::record('ai.proposals_decided', $bottle, ['job' => $job->uuid, 'applied' => $applied, 'refused' => array_values($refuse)]);

            return ['applied' => $applied, 'refused' => array_values($refuse)];
        });
    }

    /** Une proposition remplace une valeur existante, non vide et différente. */
    public static function replaces(mixed $current, mixed $proposed): bool
    {
        return $current !== null && $current !== '' && (string) $current !== (string) (is_array($proposed) ? json_encode($proposed) : $proposed);
    }

    /** Jeton de la valeur actuelle, montré à l'hôte puis renvoyé pour confirmer le remplacement. */
    public static function token(mixed $current): string
    {
        return hash('sha256', json_encode($current));
    }

    public const SIMULATION_NOTE = 'Donnée SIMULÉE (moteur simulé) : à remplacer avant publication';

    public const SIMULATION_SOURCE = 'SIMULATION — donnée fictive, aucune source réelle';

    /**
     * Le moteur simulé ne touche qu'un brouillon photo non publié : jamais une fiche réelle,
     * publiée ou de démonstration. La fiche devient un brouillon « simulation », non publiable.
     */
    public static function assertSimulationTarget(Bottle $bottle): void
    {
        if ($bottle->published_at !== null || ! in_array($bottle->draft_source, [Bottle::DRAFT_PHOTO, Bottle::DRAFT_SIMULATION], true)) {
            throw ValidationException::withMessages(['accept' => 'Données simulées : applicables seulement à un brouillon créé par photo et non publié.']);
        }
    }

    private function simulationSource(int $bottleId): Source
    {
        return Source::query()->firstOrCreate(
            ['bottle_id' => $bottleId, 'title' => self::SIMULATION_SOURCE, 'url' => null],
            ['type' => 'other', 'notes' => 'Moteur simulé de la saisie assistée'],
        );
    }

    private function provenanceKey(string $field): string
    {
        return (in_array($field, self::TASTING, true) ? 'tasting.' : 'identity.').$field;
    }

    /** Source réutilisée si la fiche la connaît déjà (même adresse, ou même titre sans adresse). */
    private function source(int $bottleId, AiProposal $p): Source
    {
        $existing = Source::query()->where('bottle_id', $bottleId)
            ->when($p->source_url, fn ($q) => $q->where('url', $p->source_url), fn ($q) => $q->whereNull('url')->where('title', $p->source_label))
            ->first();

        return $existing ?? Source::query()->create([
            'bottle_id' => $bottleId, 'type' => 'other', 'title' => mb_substr($p->source_label, 0, 200),
            'url' => $p->source_url, 'notes' => 'Proposée par la saisie assistée',
        ]);
    }
}
