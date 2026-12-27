<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Support\AdminSessions;
use Illuminate\Console\Command;

class ResetAdminTwoFactor extends Command
{
    use ConfiguresTwoFactor;
    use SelectsAdmin;

    protected $signature = 'admin:reset-2fa {--email= : Compte visé, obligatoire s\'il y en a plusieurs (lot 8b)}';

    protected $description = 'Remplace le secret TOTP et les codes de secours de l\'administrateur (téléphone perdu)';

    public function handle(): int
    {
        $user = $this->admin();
        if ($user === null) {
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
