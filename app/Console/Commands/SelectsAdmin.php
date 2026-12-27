<?php

namespace App\Console\Commands;

use App\Models\User;

/**
 * Lot 8b : avec deux comptes de gestion, les commandes de récupération visent un compte précis
 * (option --email). Avec un seul compte, l'option reste facultative, comme avant.
 */
trait SelectsAdmin
{
    protected function admin(): ?User
    {
        $email = $this->option('email');
        if (is_string($email) && $email !== '') {
            $user = User::query()->where('email', $email)->first();
            if ($user === null) {
                $this->error('Aucun compte de gestion avec cette adresse.');
            }

            return $user;
        }
        if (User::query()->count() > 1) {
            $this->error('Plusieurs comptes de gestion : précisez lequel avec --email=<adresse>.');

            return null;
        }
        $user = User::query()->first();
        if ($user === null) {
            $this->error('Aucun administrateur.');
        }

        return $user;
    }
}
