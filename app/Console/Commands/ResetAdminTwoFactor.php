<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AdminSessions;
use Illuminate\Console\Command;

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

        // Toutes les sessions et le cookie « se souvenir de moi » deviennent invalides.
        $closed = AdminSessions::invalidateAll($user);
        AuditLog::record('admin.2fa_reset', $user, ['sessions_closed' => $closed]);
        $this->info("Double authentification remplacée ; {$closed} session(s) fermée(s).");

        return self::SUCCESS;
    }
}
