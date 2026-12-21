<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use App\Support\AdminPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class CreateAdmin extends Command
{
    use ConfiguresTwoFactor;

    protected $signature = 'admin:create {email : Adresse de connexion}';

    protected $description = 'Crée l\'unique compte administrateur, avec double authentification obligatoire';

    public function handle(): int
    {
        if (User::query()->exists()) {
            $this->error('Un administrateur existe déjà. Utilisez admin:reset-2fa ou admin:password.');

            return self::FAILURE;
        }

        $email = (string) $this->argument('email');
        $password = (string) $this->secret('Mot de passe (14 caractères minimum)');
        $confirm = (string) $this->secret('Confirmez le mot de passe');

        $validator = Validator::make(
            ['email' => $email, 'password' => $password, 'password_confirmation' => $confirm],
            [
                'email' => ['required', 'email'],
                'password' => AdminPassword::rules(),
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        // Saisie du code TOTP AVANT toute écriture : aucune transaction ni connexion
        // ne reste ouverte pendant que l'administrateur configure son téléphone.
        $twoFactor = $this->promptTwoFactor($email);
        if ($twoFactor === null) {
            $this->error('Double authentification non confirmée : compte non créé.');

            return self::FAILURE;
        }

        DB::transaction(function () use ($email, $password, $twoFactor) {
            $user = User::query()->create(['name' => 'Administrateur', 'email' => $email, 'password' => $password]);
            $this->saveTwoFactor($user, $twoFactor);
            AuditLog::record('admin.created', $user);
        });
        $this->showRecoveryCodes($twoFactor);

        $this->info('Administrateur créé. Connexion : '.url('/gestion/login'));

        return self::SUCCESS;
    }
}
