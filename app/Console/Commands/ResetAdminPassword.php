<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Support\AdminPassword;
use App\Support\AdminSessions;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Récupération du mot de passe administrateur.
 *
 * Il n'existe volontairement aucune réinitialisation par e-mail ni par le
 * navigateur : la récupération exige un accès SSH au serveur (lui-même
 * protégé), ce qui ne contourne pas le second facteur. Le TOTP n'est pas
 * modifié ; toutes les sessions et le cookie de connexion persistant sont
 * invalidés.
 */
class ResetAdminPassword extends Command
{
    use SelectsAdmin;

    protected $signature = 'admin:password {--email= : Compte visé, obligatoire s\'il y en a plusieurs (lot 8b)}';

    protected $description = 'Remplace le mot de passe de l\'administrateur (mot de passe oublié) et ferme toutes ses sessions';

    public function handle(): int
    {
        $user = $this->admin();
        if ($user === null) {
            return self::FAILURE;
        }

        if (! $this->confirm('Remplacer le mot de passe de '.$user->email.' ? Toutes ses sessions seront fermées.')) {
            return self::SUCCESS;
        }

        $password = (string) $this->secret('Nouveau mot de passe (14 caractères minimum, lettres et chiffres)');
        $confirm = (string) $this->secret('Confirmez le mot de passe');

        $validator = Validator::make(
            ['password' => $password, 'password_confirmation' => $confirm],
            ['password' => AdminPassword::rules()],
        );
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $user->forceFill(['password' => $password])->save();
        $closed = AdminSessions::invalidateAll($user);
        AuditLog::record('admin.password_reset', $user, ['sessions_closed' => $closed]);

        $this->info("Mot de passe remplacé ; {$closed} session(s) fermée(s).");

        return self::SUCCESS;
    }
}
