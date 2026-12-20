<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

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
                'password' => ['required', 'confirmed', Password::min(14)->letters()->numbers()],
            ],
        );

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        try {
            DB::transaction(function () use ($email, $password) {
                $user = User::query()->create(['name' => 'Administrateur', 'email' => $email, 'password' => $password]);

                if (! $this->configureTwoFactor($user)) {
                    throw new \RuntimeException('Double authentification non confirmée : compte non créé.');
                }

                AuditLog::record('admin.created', $user);
            });
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info('Administrateur créé. Connexion : '.url('/gestion/login'));

        return self::SUCCESS;
    }
}
