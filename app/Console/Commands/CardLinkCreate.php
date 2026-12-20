<?php

namespace App\Console\Commands;

use App\Services\CardAccess;
use Illuminate\Console\Command;

/** Secours en console : créer un lien de carte (l'interface « Accès et QR » fait de même). */
class CardLinkCreate extends Command
{
    protected $signature = 'card:link {label : Nom du lien, ex. « QR du bar »}';

    protected $description = 'Crée un lien d\'accès à la carte et affiche son URL';

    public function handle(CardAccess $access): int
    {
        [, $token] = $access->createLink((string) $this->argument('label'));
        $this->line($access->urlFor($token));

        return self::SUCCESS;
    }
}
