<?php

namespace App\Ai;

use App\Models\AiJob;
use App\Models\AiProposal;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Seule écriture permise à un moteur : des propositions sur la fiche de la demande, jamais la
 * fiche elle-même. Validation stricte, idempotente (une proposition par champ et par demande).
 */
final class ProposalWriter
{
    /**
     * État revérifié dans la transaction, ligne verrouillée : une annulation, une fin ou une
     * restauration concurrente ne laisse passer aucune proposition tardive.
     *
     * @param  list<array<string, mixed>>  $items
     */
    public function store(AiJob $job, array $items, ?string $provider = null): int
    {
        $rows = [];
        foreach (array_values($items) as $i => $item) {
            $rows[] = $this->validated($item, $i);
        }

        return DB::transaction(function () use ($job, $rows, $provider) {
            $job = $this->lockOpen($job, $provider, 'proposals', 'Cette demande n’accepte plus de propositions.');
            foreach ($rows as $row) {
                AiProposal::query()->updateOrCreate(
                    ['ai_job_id' => $job->id, 'field' => $row['field']],
                    $row + ['bottle_id' => $job->bottle_id, 'status' => 'proposee'],
                );
            }
            if ($job->status === AiJob::SENT) {
                $job->forceFill(['status' => AiJob::RUNNING])->save();
            }

            return count($rows);
        });
    }

    public function finish(AiJob $job, ?string $error, ?float $actualCost = null, ?string $provider = null): void
    {
        DB::transaction(function () use ($job, $error, $actualCost, $provider) {
            $job = $this->lockOpen($job, $provider, 'status', 'Cette demande est déjà close.');
            $job->forceFill([
                'status' => $error === null ? AiJob::DONE : AiJob::FAILED,
                'error' => $error === null ? null : mb_substr($error, 0, 500),
                'actual_cost_chf' => $actualCost,
                'finished_at' => now(),
            ])->save();
        });
    }

    private function lockOpen(AiJob $job, ?string $provider, string $key, string $message): AiJob
    {
        $fresh = AiJob::query()->whereKey($job->id)->lockForUpdate()->first();
        if (! $fresh || ! in_array($fresh->status, [AiJob::SENT, AiJob::RUNNING], true) || ($provider !== null && $fresh->provider !== $provider)) {
            throw ValidationException::withMessages([$key => $message]);
        }
        $job->setRawAttributes($fresh->getAttributes(), true);

        return $job;
    }

    /**
     * @param  mixed  $item
     * @return array{field: string, value: mixed, source_label: string, source_url: ?string, confidence: float, is_estimate: bool}
     */
    private function validated($item, int $i): array
    {
        $fail = fn (string $m) => throw ValidationException::withMessages(["proposals.$i" => $m]);
        if (! is_array($item)) {
            $fail('Proposition invalide.');
        }
        $unknown = array_diff(array_keys($item), ['field', 'value', 'source_label', 'source_url', 'confidence', 'estimate']);
        if ($unknown) {
            $fail('Clé inconnue : '.implode(', ', $unknown).'.');
        }
        $field = $item['field'] ?? null;
        if (! is_string($field) || ! array_key_exists($field, AiPayload::PROPOSABLE)) {
            $fail('Champ non proposable.');
        }
        $rule = AiPayload::PROPOSABLE[$field];
        $value = $item['value'] ?? null;
        $ok = match ($rule) {
            'number' => (is_int($value) || is_float($value)) && $value >= 0 && $value <= 100,
            'integer' => is_int($value) && $value >= 0 && $value <= 100000,
            default => is_string($value) && trim($value) !== '' && mb_strlen($value) <= $rule && ! preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $value),
        };
        if (! $ok) {
            $fail("Valeur invalide pour {$field}.");
        }
        $label = $item['source_label'] ?? null;
        if (! is_string($label) || trim($label) === '' || mb_strlen($label) > 200) {
            $fail('Source obligatoire (200 caractères au plus).');
        }
        $url = $item['source_url'] ?? null;
        if ($url !== null && (! is_string($url) || mb_strlen($url) > 500 || ! preg_match('#^https://[^\s/?\#]+[^\s]*$#', $url))) {
            $fail('Adresse de la source invalide (https uniquement).');
        }
        $confidence = $item['confidence'] ?? null;
        if (! (is_int($confidence) || is_float($confidence)) || $confidence < 0 || $confidence > 1) {
            $fail('Confiance entre 0 et 1.');
        }
        $estimate = $item['estimate'] ?? true;
        if (! is_bool($estimate)) {
            $fail('« estimate » doit être vrai ou faux.');
        }
        // Une valeur sans adresse de source reste une estimation, quoi qu'en dise le moteur.
        if ($url === null) {
            $estimate = true;
        }

        return [
            'field' => $field,
            'value' => is_string($value) ? trim($value) : $value,
            'source_label' => trim($label),
            'source_url' => $url,
            'confidence' => round((float) $confidence, 2),
            'is_estimate' => $estimate,
        ];
    }
}
