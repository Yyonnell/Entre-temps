<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Laravel\Passkeys\Passkey;

class ListAdminPasskeys extends Command
{
    protected $signature = 'admin:passkeys:list';

    protected $description = 'Liste les clés d\'accès (passkeys) de l\'administrateur';

    public function handle(): int
    {
        $user = User::query()->first();
        if ($user === null) {
            $this->error('Aucun administrateur.');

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
