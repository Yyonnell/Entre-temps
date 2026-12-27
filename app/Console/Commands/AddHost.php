<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Models\Host;
use App\Models\User;
use App\Support\AdminPassword;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Lot 8b : second hôte de la collection. Un compte INDIVIDUEL (adresse, mot de passe, TOTP propres ; sa
 * propre passkey s'inscrit ensuite depuis la gestion), jamais un partage d'identifiants. Uniquement en
 * console (accès SSH), comme admin:create, et seulement si HOSTS_SECOND_ENABLED est activé.
 *
 * Après une restauration (les comptes ne sont pas exportés), la même commande relie un compte existant
 * sans hôte à l'hôte non relié de l'archive, sans recréer ses données.
 */
class AddHost extends Command
{
    use ConfiguresTwoFactor;

    protected $signature = 'admin:add-host {email : Adresse de connexion du second hôte} {--name= : Nom affiché (modifiable ensuite par l\'hôte)}';

    protected $description = 'Crée ou relie le compte de gestion du second hôte (désactivé par défaut)';

    public function handle(): int
    {
        if (! config('entretemps.hosts.second_enabled')) {
            $this->error('Second hôte désactivé (HOSTS_SECOND_ENABLED=false) : son activation est une décision distincte.');

            return self::FAILURE;
        }
        if (! User::query()->exists()) {
            $this->error('Créez d\'abord le compte principal avec admin:create.');

            return self::FAILURE;
        }
        $email = (string) $this->argument('email');
        $name = $this->option('name');
        $validator = Validator::make(['email' => $email, 'name' => $name], ['email' => ['required', 'email'], 'name' => ['nullable', 'string', 'max:60']]);
        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        // Revue ChatGPT de la PR 65 : le compte principal est réservé. Tant que l'hôte principal n'est relié à
        // aucun compte (après une restauration), aucune liaison n'est faite : elle pourrait viser ce compte-là.
        $owner = Host::owner();
        if ($owner->user_id === null) {
            $this->error('Hôte principal non relié : connectez-vous d\'abord avec le compte principal, puis relancez la commande.');

            return self::FAILURE;
        }
        $existing = User::query()->where('email', $email)->first();
        if ($existing && Host::query()->where('user_id', $existing->id)->exists()) {
            $this->error('Ce compte est déjà relié à un hôte.');

            return self::FAILURE;
        }
        // Hôte non relié (restauration) à reprendre, sinon nouvel hôte dans la limite fixée.
        $free = Host::query()->where('is_owner', false)->whereNull('user_id')->orderBy('id')->first();
        if (! $free && Host::query()->count() >= (int) config('entretemps.hosts.max')) {
            $this->error('Nombre maximal d\'hôtes atteint.');

            return self::FAILURE;
        }

        if ($existing) {
            if (! $this->confirm("Relier le compte existant {$email} au second hôte ?")) {
                return self::SUCCESS;
            }
            DB::transaction(function () use ($existing, $free, $name) {
                $host = $free ?? Host::query()->create(['is_owner' => false]);
                $host->update(array_filter(['user_id' => $existing->id, 'display_name' => $name]));
                AuditLog::record('host.linked', $existing);
            });
            $this->info('Compte relié au second hôte.');

            return self::SUCCESS;
        }

        $password = (string) $this->secret('Mot de passe (14 caractères minimum)');
        $confirm = (string) $this->secret('Confirmez le mot de passe');
        $check = Validator::make(['password' => $password, 'password_confirmation' => $confirm], ['password' => AdminPassword::rules()]);
        if ($check->fails()) {
            foreach ($check->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }
        // TOTP saisi avant toute écriture (comme admin:create).
        $twoFactor = $this->promptTwoFactor($email);
        if ($twoFactor === null) {
            $this->error('Double authentification non confirmée : compte non créé.');

            return self::FAILURE;
        }
        DB::transaction(function () use ($email, $password, $twoFactor, $free, $name) {
            $user = User::query()->create(['name' => 'Hôte', 'email' => $email, 'password' => $password]);
            $this->saveTwoFactor($user, $twoFactor);
            $host = $free ?? Host::query()->create(['is_owner' => false]);
            $host->update(array_filter(['user_id' => $user->id, 'display_name' => $name]));
            AuditLog::record('host.created', $user);
        });
        $this->showRecoveryCodes($twoFactor);
        $this->info('Second hôte créé. Connexion : '.url('/gestion/login').' ; inscrire ensuite sa propre clé d\'accès.');

        return self::SUCCESS;
    }
}
