<?php

namespace App\Console\Commands;

use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CronProbeReport extends Command
{
    protected $signature = 'cron:report {--limit=50}';

    protected $description = 'Affiche les exécutions du prototype WebCron et les intervalles observés';

    public function handle(): int
    {
        $runs = DB::table('cron_probe_runs')->orderByDesc('id')->limit((int) $this->option('limit'))->get()->reverse()->values();

        $rows = [];
        $previous = null;
        foreach ($runs as $run) {
            $at = Carbon::parse($run->started_at);
            $rows[] = [
                $at->format('Y-m-d H:i:s'),
                $previous ? round($previous->diffInSeconds($at) / 60, 1).' min' : '—',
                $run->duration_ms.' ms',
                $run->max_execution_time,
                $run->memory_limit,
                $run->php_version,
            ];
            $previous = $at;
        }

        $this->table(['Exécution', 'Intervalle', 'Durée', 'max_execution_time', 'memory_limit', 'PHP'], $rows);

        return self::SUCCESS;
    }
}
