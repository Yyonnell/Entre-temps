<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Laravel\Passkeys\Passkey;

class ListAdminPasskeys extends Command
{
    use SelectsAdmin;

    protected $signature = 'admin:passkeys:list {--email= : Compte visé, obligatoire s\'il y en a plusieurs (lot 8b)}';

    protected $description = 'Liste les clés d\'accès (passkeys) de l\'administrateur';

    public function handle(): int
    {
        $user = $this->admin();
        if ($user === null) {
            return self::FAILURE;
        }

        $rows = $user->passkeys()->orderBy('created_at')->get()->map(fn (Passkey $p) => [
            $p->getKey(),
            $p->name,
            $p->authenticator ?? '—',
            $p->created_at?->format('d.m.Y H:i') ?? '—',
            $p->last_used_at?->format('d.m.Y H:i') ?? 'jamais',
        ])->all();

        if ($rows === []) {
            $this->info('Aucune clé d’accès inscrite.');

            return self::SUCCESS;
        }

        $this->table(['#', 'Nom', 'Gestionnaire', 'Inscrite le', 'Dernière utilisation'], $rows);

        return self::SUCCESS;
    }
}
