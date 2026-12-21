<?php

namespace App\Console\Commands;

use App\Backup\Restorer;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;

/**
 * Restauration d'un export dans une installation neuve (base migrée, sans bouteilles).
 *
 * - --into=<base> : essai dans une base distincte (déjà migrée), fichiers dans --files-dir.
 * - Sans --into : base courante, uniquement si elle ne contient encore aucune donnée.
 */
class ExportRestore extends Command
{
    protected $signature = 'app:restore-export
        {file : Archive d’export (.zip)}
        {--into= : Base d’essai distincte, déjà migrée}
        {--files-dir= : Dossier où restaurer les fichiers (par défaut storage/app/private)}
        {--password-file= : Fichier contenant le mot de passe (droits 0600)}';

    protected $description = 'Restaure un export chiffré dans une installation neuve, avec contrôle des empreintes';

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        $into = (string) $this->option('into');
        $default = DB::getDefaultConnection();
        $connection = $default;

        if ($into !== '') {
            if (! preg_match('/^[A-Za-z0-9_]+$/', $into) || $into === (string) config("database.connections.{$default}.database")) {
                $this->error('La base d’essai doit être une base distincte de la base courante.');

                return self::FAILURE;
            }
            Config::set('database.connections.restauration', ['database' => $into] + (array) config("database.connections.{$default}"));
            DB::purge('restauration');
            $connection = 'restauration';
        }
        $filesDir = (string) $this->option('files-dir');
        if ($into !== '' && $filesDir === '') {
            $this->error('Un essai dans une autre base demande aussi --files-dir (dossier vide, hors du stockage de l’application).');

            return self::FAILURE;
        }
        if ($filesDir !== '') {
            try {
                Restorer::checkTrialDirectory($filesDir);
            } catch (\RuntimeException $e) {
                $this->error($e->getMessage());

                return self::FAILURE;
            }
        }

        $passwordFile = (string) $this->option('password-file');
        clearstatcache();
        if ($passwordFile !== '' && (! is_file($passwordFile) || (fileperms($passwordFile) & 0077) !== 0)) {
            $this->error('Fichier de mot de passe absent ou lisible par d’autres (droits 0600 attendus).');

            return self::FAILURE;
        }
        $password = $passwordFile !== '' ? rtrim((string) file_get_contents($passwordFile), "\r\n") : (string) $this->secret('Mot de passe de l’export');

        try {
            $r = (new Restorer(DB::connection($connection), $filesDir ?: null))->restore($file, $password);
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->table(['Table', 'Lignes', 'Empreinte'], array_map(fn ($t) => [$t['table'], $t['rows'], $t['ok'] ? 'identique' : 'DIFFÉRENTE'], $r['tables']));
        if (! $r['complete']) {
            $this->warn('EXPORT INCOMPLET : '.count($r['missing']).' fichier(s) manquaient dès l’export ; la restauration ne peut pas être complète.');
        }
        $this->info("✔ Export du {$r['created_at']} restauré : tables et empreintes identiques, {$r['files']} fichier(s) copiés, {$r['skipped']} déjà présents.");
        foreach ($r['missing'] as $missing) {
            $this->warn("Fichier absent dès l’export : {$missing}");
        }
        $this->line('Ensuite : compte administrateur (admin:create <email>), passkeys et liens invités sont à recréer.');

        return self::SUCCESS;
    }
}
