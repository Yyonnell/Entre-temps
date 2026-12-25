<?php

namespace App\Console\Commands;

use App\Services\GuestIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Validator;

/**
 * Lien Mon carnet créé par Lionel sans envoi d'e-mail (invité sans accès à sa messagerie,
 * envoi indisponible). Le lien s'affiche une fois ; il est à usage unique et à durée limitée.
 */
class GuestNotebookLink extends Command
{
    protected $signature = 'carnet:lien {email : adresse de l’invité}';

    protected $description = 'Crée un lien personnel Mon carnet (usage unique) sans l’envoyer par e-mail';

    public function handle(GuestIdentity $identity): int
    {
        $email = (string) $this->argument('email');
        if (Validator::make(['email' => $email], ['email' => 'required|email:strict|max:254'])->fails()) {
            $this->error('Adresse e-mail invalide.');

            return self::FAILURE;
        }

        $this->line($identity->issueLink($email));
        $this->comment('Valable '.config('entretemps.guest.link_minutes').' minutes, une seule fois. À transmettre uniquement à cet invité.');

        return self::SUCCESS;
    }
}
