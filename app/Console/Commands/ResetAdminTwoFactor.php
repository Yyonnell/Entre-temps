<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class ResetAdminTwoFactor extends Command
{
    use ConfiguresTwoFactor;

    protected $signature = 'admin:reset-2fa';

    protected $description = 'Remplace le secret TOTP et les codes de secours de l\'administrateur (téléphone perdu)';

    public function handle(): int
    {
        $user = User::query()->first();
        if ($user === null) {
            $this->error('Aucun administrateur.');

            return self::FAILURE;
        }

        if (! $this->confirm('Remplacer la double authentification de '.$user->email.' ? Toutes ses sessions seront fermées.')) {
            return self::SUCCESS;
        }

        if (! $this->configureTwoFactor($user)) {
            $this->error('Code non confirmé : ancienne configuration conservée.');

            return self::FAILURE;
        }

        DB::table('sessions')->where('user_id', $user->id)->delete();
        AuditLog::record('admin.2fa_reset', $user);
        $this->info('Double authentification remplacée.');

        return self::SUCCESS;
    }
}
