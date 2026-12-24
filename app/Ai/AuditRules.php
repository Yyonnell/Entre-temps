<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\Bottle;
use App\Models\FieldProvenance;
use Illuminate\Support\Str;

/**
 * Audit qualité par règles (lot 2d) : gratuit, local, immédiat, sans IA ni réseau. Seules des
 * corrections mécaniques, sûres et vérifiables sont proposées (jamais une donnée nouvelle) ;
 * chacune reste une proposition à valider, jamais une modification silencieuse. Un champ
 * vérifié par Lionel n'est pas audité.
 */
final class AuditRules
{
    public const NAME = 'regles';

    public const SOURCE = 'Contrôle automatique (règle déterministe, aucune IA)';

    /** @return list<array{field: string, value: mixed, source_label: string, confidence: float, estimate: bool}> */
    public static function proposals(Bottle $bottle): array
    {
        // Un brouillon simulé n'est jamais audité : une correction mécanique ne doit pas faire
        // passer une valeur fictive pour une valeur remplacée.
        if ($bottle->draft_source === Bottle::DRAFT_SIMULATION) {
            return [];
        }
        $verified = FieldProvenance::query()->where('bottle_id', $bottle->id)->where('certainty', 'verified_by_owner')
            ->pluck('field')->map(fn (string $f) => Str::after($f, '.'))->all();
        $out = [];
        foreach (AiPayload::PROPOSABLE as $field => $rule) {
            $value = $bottle->getAttribute($field);
            if (! is_int($rule) || ! is_string($value) || in_array($field, $verified, true)) {
                continue;
            }
            $clean = self::clean($value);
            if ($clean !== '' && $clean !== $value) {
                $out[] = self::item($field, $clean, 'espaces superflus');
            }
        }
        // Mention d'âge déduite de l'âge déjà saisi (même information, autre champ).
        if ($bottle->age_years !== null && $bottle->age_years > 0 && blank($bottle->age_statement) && ! in_array('age_statement', $verified, true)) {
            $out[] = self::item('age_statement', $bottle->age_years.' ans', 'mention d’âge déduite de l’âge saisi');
        }

        return $out;
    }

    /** La proposition est-elle encore celle que donnent les règles sur la fiche actuelle ? */
    public static function stillValid(Bottle $bottle, string $field, mixed $value): bool
    {
        return collect(self::proposals($bottle))->contains(fn (array $p) => $p['field'] === $field && $p['value'] === $value);
    }

    /** Espaces en tête et en fin, espaces multiples, lignes vides en excès ; le texte est inchangé. */
    public static function clean(string $text): string
    {
        $lines = array_map(fn (string $l) => trim(preg_replace('/[ \t\x{00A0}]+/u', ' ', $l) ?? $l), preg_split('/\R/u', $text) ?: [$text]);

        return trim(preg_replace("/\n{3,}/", "\n\n", implode("\n", $lines)) ?? '');
    }

    /** @return array{field: string, value: mixed, source_label: string, confidence: float, estimate: bool} */
    private static function item(string $field, mixed $value, string $why): array
    {
        return ['field' => $field, 'value' => $value, 'source_label' => self::SOURCE.' : '.$why, 'confidence' => 1.0, 'estimate' => true];
    }

    /**
     * Audite les fiches données : une demande « audit » terminée par fiche ayant au moins une
     * proposition ; une revue d'audit encore ouverte pour la fiche est remplacée.
     *
     * @param  iterable<Bottle>  $bottles
     * @return array{audited: int, jobs: list<string>}
     */
    public static function run(iterable $bottles, ProposalWriter $writer): array
    {
        $audited = 0;
        $jobs = [];
        foreach ($bottles as $bottle) {
            $audited++;
            AiJob::query()->where('bottle_id', $bottle->id)->where('kind', 'audit')->where('provider', self::NAME)
                ->where('status', AiJob::DONE)->whereHas('proposals', fn ($q) => $q->where('status', 'proposee'))
                ->update(['status' => AiJob::CANCELLED, 'error' => 'Remplacé par un audit plus récent.']);
            $items = self::proposals($bottle);
            if (! $items) {
                continue;
            }
            $job = AiJob::query()->create([
                'uuid' => (string) Str::uuid7(), 'bottle_id' => $bottle->id, 'kind' => 'audit', 'provider' => self::NAME,
                'status' => AiJob::RUNNING, 'attempts' => 1, 'estimated_cost_chf' => 0, 'dispatched_at' => now(),
            ]);
            $writer->store($job, $items, self::NAME);
            $writer->finish($job, null, 0.0, self::NAME);
            $jobs[] = $job->uuid;
        }

        return ['audited' => $audited, 'jobs' => $jobs];
    }
}
