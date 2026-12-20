<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/** Échoue si des données de démonstration existent. À lancer après chaque déploiement en PRODUCTION. */
class AssertNoDemoData extends Command
{
    protected $signature = 'app:assert-no-demo';

    protected $description = 'Vérifie qu\'aucune donnée de démonstration n\'est présente';

    public function handle(): int
    {
        $count = 0;
        foreach (['bottles', 'media', 'acquisitions', 'owner_ratings'] as $table) {
            $count += DB::table($table)->where('is_demo', true)->count();
        }

        if ($count > 0) {
            $this->error("{$count} enregistrement(s) de démonstration présents.");

            return self::FAILURE;
        }

        $this->info('Aucune donnée de démonstration.');

        return self::SUCCESS;
    }
}
