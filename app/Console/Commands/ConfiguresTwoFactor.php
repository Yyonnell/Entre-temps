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
    /**
     * Change le TOTP d'un compte existant. La saisie a lieu hors de toute
     * transaction : si l'hébergement ferme la connexion inactive pendant la
     * saisie, Laravel la rouvre automatiquement (impossible dans une transaction).
     */
    protected function configureTwoFactor(User $user): bool
    {
        $twoFactor = $this->promptTwoFactor($user->email);
        if ($twoFactor === null) {
            return false;
        }

        $this->saveTwoFactor($user, $twoFactor);
        $this->showRecoveryCodes($twoFactor);

        return true;
    }

    /**
     * Affiche le secret et attend un code valide. Aucun accès à la base.
     *
     * @return array{secret: string, codes: Collection<int, string>}|null
     */
    protected function promptTwoFactor(string $email): ?array
    {
        $provider = app(TwoFactorAuthenticationProvider::class);
        $secret = $provider->generateSecretKey();

        $this->newLine();
        $this->line('Ajoutez ce compte dans votre application d\'authentification :');
        $this->line('  Clé secrète : <info>'.$secret.'</info>');
        $this->line('  URI : '.$provider->qrCodeUrl((string) config('app.name'), $email, $secret));
        $this->newLine();

        for ($attempt = 1; $attempt <= 3; $attempt++) {
            $code = preg_replace('/\D/', '', (string) $this->ask('Code à 6 chiffres affiché par l\'application'));
            if ($code !== '' && $provider->verify($secret, $code)) {
                return ['secret' => $secret, 'codes' => Collection::times(8, fn () => RecoveryCode::generate())];
            }
            $this->error('Code incorrect.');
        }

        return null;
    }

    /** @param array{secret: string, codes: Collection<int, string>} $twoFactor */
    protected function saveTwoFactor(User $user, array $twoFactor): void
    {
        $user->forceFill([
            'two_factor_secret' => encrypt($twoFactor['secret']),
            'two_factor_recovery_codes' => encrypt(json_encode($twoFactor['codes']->all())),
            'two_factor_confirmed_at' => now(),
        ])->save();
    }

    /** @param array{secret: string, codes: Collection<int, string>} $twoFactor */
    protected function showRecoveryCodes(array $twoFactor): void
    {
        $this->newLine();
        $this->warn('Codes de secours (à imprimer et conserver hors ligne, usage unique) :');
        $twoFactor['codes']->each(fn ($c) => $this->line('  '.$c));
    }
}
