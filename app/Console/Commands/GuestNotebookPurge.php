<?php

namespace App\Console\Commands;

use App\Services\GuestIdentity;
use Illuminate\Console\Command;

class GuestNotebookPurge extends Command
{
    protected $signature = 'carnet:purge';

    protected $description = 'Supprime les liens Mon carnet expirés et les sessions invitées échues';

    public function handle(GuestIdentity $identity): int
    {
        $this->info($identity->purge().' élément(s) expiré(s) supprimé(s).');

        return self::SUCCESS;
    }
}
