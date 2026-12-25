<?php

namespace App\Console\Commands;

use App\Services\GuestIdentity;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Garde-fou exécuté sur le serveur AVANT toute migration, bascule ou retour arrière :
 * vérifie que la version lit bien la configuration de l'environnement attendu.
 * Toute divergence arrête le script de déploiement.
 */
class DeployCheck extends Command
{
    protected $signature = 'app:deploy-check
        {--env= : Environnement attendu (APP_ENV), p. ex. test}
        {--url= : URL attendue (APP_URL), p. ex. https://test27.entretemps.ch}
        {--database= : Nom attendu de la base de données}
        {--path= : Dossier de déploiement attendu (parent de releases/)}';

    protected $description = 'Vérifie environnement, URL, base de données, chemin et clé avant une opération de déploiement';

    /** @var list<string> */
    private array $failures = [];

    public function handle(): int
    {
        foreach (['env', 'url', 'database', 'path'] as $option) {
            if (! is_string($this->option($option)) || $this->option($option) === '') {
                $this->error("Option --{$option} obligatoire.");

                return self::FAILURE;
            }
        }

        if (app()->configurationIsCached()) {
            $this->failures[] = 'configuration en cache : lancer la vérification avant config:cache';
        }

        $this->expect('APP_ENV', app()->environment(), $this->option('env'));
        $this->expect('APP_URL', rtrim((string) config('app.url'), '/'), rtrim((string) $this->option('url'), '/'));

        if (app()->environment('test', 'production')) {
            $this->checkIsolation();
        }

        $key = (string) config('app.key');
        $decoded = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : false;
        if ($decoded === false || strlen($decoded) !== 32) {
            $this->failures[] = 'APP_KEY absente ou invalide (voir docs/deploiement.md, « Clé APP_KEY »)';
        }

        try {
            $database = (string) DB::selectOne('select database() as db')->db;
            $this->expect('base de données', $database, $this->option('database'));
        } catch (Throwable $e) {
            $this->failures[] = 'connexion à la base impossible : '.class_basename($e);
        }

        if (! $this->isUnderReleases(base_path(), (string) $this->option('path'))) {
            $this->failures[] = 'la version ne se trouve pas sous '.$this->option('path').'/releases/';
        }

        if (! defined('PASSWORD_ARGON2ID')) {
            $this->failures[] = 'PHP sans Argon2id';
        }

        if ($this->failures !== []) {
            foreach ($this->failures as $failure) {
                $this->error('✖ '.$failure);
            }
            $this->error('Opération annulée : environnement non conforme.');

            return self::FAILURE;
        }

        $this->info('✔ Environnement vérifié : '.app()->environment().', '.config('app.url').', base '.$this->option('database').'.');

        return self::SUCCESS;
    }

    /** Chemin comparé tel quel puis résolu (liens symboliques de l'hébergement). */
    private function isUnderReleases(string $codePath, string $expected): bool
    {
        foreach ([[$codePath, $expected], [realpath($codePath), realpath($expected)]] as [$code, $base]) {
            if (is_string($code) && is_string($base) && $base !== ''
                && str_starts_with(rtrim($code, '/').'/', rtrim($base, '/').'/releases/')) {
                return true;
            }
        }

        return false;
    }

    /**
     * TEST (test27.entretemps.ch) et PRODUCTION (entretemps.ch) partagent le domaine parent :
     * cookies limités à l'hôte exact, HTTPS obligatoire, passkeys liées à l'hôte exact.
     */
    private function checkIsolation(): void
    {
        if (config('app.debug')) {
            $this->failures[] = 'APP_DEBUG doit valoir false';
        }

        $url = (string) config('app.url');
        $host = (string) parse_url($url, PHP_URL_HOST);
        if (! str_starts_with($url, 'https://') || $host === '') {
            $this->failures[] = 'APP_URL doit être en https://';
        }

        if (! in_array(config('session.domain'), [null, ''], true)) {
            $this->failures[] = 'SESSION_DOMAIN doit rester vide (cookie limité à l\'hôte, jamais partagé entre TEST et PRODUCTION)';
        }

        if (config('session.secure') !== true) {
            $this->failures[] = 'SESSION_SECURE_COOKIE doit valoir true';
        }

        // Mon carnet : le lien personnel ne doit jamais être écrit en clair dans un journal.
        if (config('entretemps.guest.notebook') && in_array(config('mail.default'), GuestIdentity::NON_DELIVERING_MAILERS, true)) {
            $this->failures[] = 'GUEST_NOTEBOOK=true exige un envoi d\'e-mail réel (MAIL_MAILER=smtp), jamais log ni array';
        }

        if (config('fortify.passkeys.relying_party_id') !== $host) {
            $this->failures[] = 'identifiant de passkey différent de l\'hôte exact de APP_URL';
        }
    }

    private function expect(string $label, string $actual, mixed $expected): void
    {
        if (! hash_equals((string) $expected, $actual)) {
            $this->failures[] = "{$label} : « {$actual} » au lieu de « {$expected} »";
        }
    }
}
