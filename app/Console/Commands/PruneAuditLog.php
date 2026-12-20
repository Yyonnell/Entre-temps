<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use Illuminate\Console\Command;

class PruneAuditLog extends Command
{
    protected $signature = 'audit:prune';

    protected $description = 'Supprime les entrées du journal de sécurité plus anciennes que la durée de conservation';

    public function handle(): int
    {
        $deleted = (new AuditLog)->pruneAll();
        $days = (int) config('entretemps.audit_retention_days');
        $this->info("{$deleted} entrée(s) de plus de {$days} jours supprimée(s).");

        return self::SUCCESS;
    }
}
