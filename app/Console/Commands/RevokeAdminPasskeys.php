<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Support\AdminSessions;
use Illuminate\Console\Command;

/**
 * Révocation d'urgence (appareil perdu ou volé, doute sur une clé) :
 * supprime toutes les clés d'accès et ferme toutes les sessions.
 * La connexion reste possible par mot de passe + TOTP (ou code de secours).
 */
class RevokeAdminPasskeys extends Command
{
    use SelectsAdmin;

    protected $signature = 'admin:passkeys:revoke-all {--force : Ne pas demander de confirmation} {--email= : Compte visé, obligatoire s\'il y en a plusieurs (lot 8b)}';

    protected $description = 'Supprime toutes les clés d\'accès de l\'administrateur et ferme toutes ses sessions';

    public function handle(): int
    {
        $user = $this->admin();
        if ($user === null) {
            return self::FAILURE;
        }

        $count = $user->passkeys()->count();

        if (! $this->option('force') && ! $this->confirm("Supprimer les {$count} clé(s) d’accès de {$user->email} ? Toutes ses sessions seront fermées.")) {
            return self::SUCCESS;
        }

        $user->passkeys()->delete();
        $closed = AdminSessions::invalidateAll($user);

        AuditLog::record('admin.passkeys_revoked', $user, ['passkeys' => $count, 'sessions_closed' => $closed]);
        $this->info("{$count} clé(s) supprimée(s) ; {$closed} session(s) fermée(s). Connexion possible par mot de passe + code.");

        return self::SUCCESS;
    }
}
