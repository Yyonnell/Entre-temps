<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Support\Collection;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Fortify\RecoveryCode;

/**
 * Configuration du TOTP en console uniquement : le secret n'est jamais
 * affiché dans le navigateur et le compte n'est utilisable qu'une fois
 * un code valide saisi.
 */
trait ConfiguresTwoFactor
{
    protected function configureTwoFactor(User $user): bool
    {
        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = $provider->generateSecretKey();

        $this->newLine();
        $this->line('Ajoutez ce compte dans votre application d\'authentification :');
        $this->line('  Clé secrète : <info>'.$secret.'</info>');
        $this->line('  URI : '.$provider->qrCodeUrl((string) config('app.name'), $user->email, $secret));
        $this->newLine();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $code = preg_replace('/\D/', '', (string) $this->ask('Code à 6 chiffres affiché par l\'application'));
            if ($code !== '' && $provider->verify($secret, $code)) {
                $codes = Collection::times(8, fn () => RecoveryCode::generate());
                $user->forceFill([
                    'two_factor_secret' => encrypt($secret),
                    'two_factor_recovery_codes' => encrypt(json_encode($codes->all())),
                    'two_factor_confirmed_at' => now(),
                ])->save();

                $this->newLine();
                $this->warn('Codes de secours (à imprimer et conserver hors ligne, usage unique) :');
                $codes->each(fn ($c) => $this->line('  '.$c));

                return true;
            }
            $this->error('Code incorrect.');
        }

        return false;
    }
}
