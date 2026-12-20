<?php

namespace App\Console\Commands;

use App\Import\ImportAnalyzer;
use App\Import\ImportApplier;
use App\Import\ImportReverter;
use App\Import\PackageReader;
use App\Models\ImportBatch;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Artisan;
use RuntimeException;

/**
 * Import ETIF en console (TEST), en attendant les écrans du lot 1c-2.
 *   import:check   dossier ou .zip → contrôles et correspondances, rien n'est écrit ;
 *   import:analyse dossier ou .zip → lot enregistré en zone d'attente ;
 *   import:apply   lot → sauvegarde de la base, puis application des fiches validables ;
 *   import:revert  lot → annulation (90 jours), --preview pour voir sans rien faire.
 */
class ImportCommands extends Command
{
    protected $signature = 'import:run
        {action : check | analyse | apply | revert}
        {target : dossier ETIF, archive .zip, ou uuid du lot}
        {--records=* : (apply) record_id à appliquer, toutes les fiches validables sinon}
        {--decide=* : (apply) record_id=create|update|skip pour un doublon}
        {--approve-media=* : (apply) record_id:m3 visuel génératif validé à l\'œil}
        {--validate-story=* : (apply) record_id dont l\'histoire est validée}
        {--accept-external=* : (apply) record_id dont les avis externes sont acceptés}
        {--no-publish : (apply) ne rien publier sur la carte}
        {--preview : (revert) afficher sans annuler}
        {--json : sortie JSON}';

    protected $description = 'Import groupé ETIF : contrôle, analyse, application, annulation';

    public function handle(ImportAnalyzer $analyzer, ImportApplier $applier, ImportReverter $reverter): int
    {
        try {
            return match ($this->argument('action')) {
                'check' => $this->check($analyzer),
                'analyse' => $this->analyse($analyzer),
                'apply' => $this->applyBatch($applier),
                'revert' => $this->revertBatch($reverter),
                default => throw new RuntimeException('Action inconnue : check, analyse, apply ou revert.'),
            };
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function check(ImportAnalyzer $analyzer): int
    {
        $result = $analyzer->inspect(PackageReader::open((string) $this->argument('target')));
        $summary = $this->summary($result['validation']['errors'], $result['validation']['warnings'], $result['items']);
        if ($this->option('json')) {
            $this->line((string) json_encode($summary, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        } else {
            $this->render($summary);
        }

        return $result['validation']['errors'] || $summary['blocked'] ? self::FAILURE : self::SUCCESS;
    }

    private function analyse(ImportAnalyzer $analyzer): int
    {
        $target = (string) $this->argument('target');
        $batch = $analyzer->analyze(PackageReader::open($target), is_file($target) ? hash_file('sha256', $target) : null);
        $items = $batch->items()->get()->mapWithKeys(fn ($i) => [$i->record_id => $i->only(['status', 'decision', 'checks', 'matches', 'diff'])])->all();
        $this->render($this->summary($batch->report['errors'] ?? [], $batch->report['warnings'] ?? [], $items));
        $this->info("Lot {$batch->uuid} : {$batch->status}.");

        return $batch->status === 'rejected' ? self::FAILURE : self::SUCCESS;
    }

    private function applyBatch(ImportApplier $applier): int
    {
        $batch = ImportBatch::query()->where('uuid', $this->argument('target'))->firstOrFail();
        $backup = storage_path('app/private/backups/avant-import-'.now()->format('Ymd-His').'.sql.gz');
        if (Artisan::call('app:backup-db', ['output' => $backup]) !== 0) {
            throw new RuntimeException('Sauvegarde impossible : import non appliqué.');
        }
        $this->line("Sauvegarde : {$backup}");

        $pairs = fn (string $opt, string $sep) => collect($this->option($opt))->map(fn ($v) => explode($sep, (string) $v, 2))
            ->filter(fn ($p) => count($p) === 2);
        $options = [
            'decisions' => $pairs('decide', '=')->mapWithKeys(fn ($p) => [$p[0] => $p[1]])->all(),
            'approve_media' => $pairs('approve-media', ':')->groupBy(0)->map(fn ($g) => $g->pluck(1)->all())->all(),
            'validate_story' => $this->option('validate-story'),
            'accept_external_ratings' => $this->option('accept-external'),
            'publish' => ! $this->option('no-publish'),
        ];
        $out = $applier->apply($batch, $this->option('records') ?: null, $options);
        $this->info(count($out['applied']).' appliquée(s), '.count($out['skipped']).' ignorée(s), '.count($out['refused']).' refusée(s).');
        foreach ($out['refused'] as $id => $why) {
            $this->warn("  {$id} : {$why}");
        }

        return self::SUCCESS;
    }

    private function revertBatch(ImportReverter $reverter): int
    {
        $batch = ImportBatch::query()->where('uuid', $this->argument('target'))->firstOrFail();
        $plan = $this->option('preview') ? $reverter->preview($batch) : $reverter->revert($batch);
        $this->line((string) json_encode($plan, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
        $this->info($this->option('preview') ? 'Aperçu seulement : rien n’a été annulé.' : 'Import annulé.');

        return self::SUCCESS;
    }

    /** @param  array<string, array<string, mixed>>  $items */
    private function summary(array $errors, array $warnings, array $items): array
    {
        $counts = array_count_values(array_map(fn ($i) => $i['status'], $items));

        return [
            'errors' => $errors, 'warnings' => $warnings,
            'blocked' => $counts['blocked'] ?? 0, 'draft' => $counts['draft'] ?? 0, 'pending' => $counts['pending'] ?? 0,
            'items' => array_map(fn ($i) => [
                'status' => $i['status'], 'decision' => $i['decision'],
                'errors' => $i['checks']['errors'] ?? [], 'warnings' => $i['checks']['warnings'] ?? [], 'info' => $i['checks']['info'] ?? [],
                'matches' => array_map(fn ($l) => array_column($l, 'name'), $i['matches'] ?? []),
                'diff' => array_map(fn ($d) => "{$d['field']} ({$d['action']})", $i['diff'] ?? []),
            ], $items),
        ];
    }

    private function render(array $s): void
    {
        foreach ($s['errors'] as $e) {
            $this->error("DOSSIER  {$e}");
        }
        foreach ($s['items'] as $id => $i) {
            $icon = ['blocked' => '✖', 'draft' => '◌', 'pending' => $i['warnings'] ? '⚠' : '✔'][$i['status']] ?? '·';
            $this->line("{$icon} {$id} — {$i['status']}".($i['decision'] ? " → {$i['decision']}" : ' → décision requise'));
            foreach ($i['errors'] as $m) {
                $this->line("    ERREUR  {$m}");
            }
            foreach ($i['warnings'] as $m) {
                $this->line("    avert.  {$m}");
            }
            foreach ($i['info'] as $m) {
                $this->line("    info    {$m}");
            }
            foreach ($i['matches'] as $kind => $names) {
                if ($names) {
                    $this->line("    {$kind} : ".implode(', ', $names));
                }
            }
            if ($i['diff']) {
                $this->line('    différences : '.implode(', ', $i['diff']));
            }
        }
        $this->line("\n{$s['pending']} validable(s), {$s['draft']} brouillon(s), {$s['blocked']} bloquée(s).");
    }
}
