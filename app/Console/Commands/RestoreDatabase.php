<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Restauration d'une sauvegarde créée par app:backup-db.
 *
 * - L'empreinte SHA-256 est vérifiée avant toute écriture.
 * - Par défaut, la restauration vise une base d'ESSAI distincte (--into) :
 *   c'est l'essai de restauration demandé avant tout déploiement TEST. La base
 *   d'essai est comparée table par table (nombre de lignes) à la base courante.
 * - Restaurer sur la base courante exige --live et une confirmation explicite,
 *   précédés d'une sauvegarde de sécurité de l'état actuel.
 */
class RestoreDatabase extends Command
{
    protected $signature = 'app:restore-db
        {file : Sauvegarde .sql.gz (avec son fichier .sha256)}
        {--into= : Base d\'essai, vide ou jetable, où restaurer}
        {--live : Restaurer sur la base courante (incident réel)}
        {--compare : Après un essai, comparer le nombre de lignes avec la base courante}';

    protected $description = 'Restaure une sauvegarde vérifiée (essai sur une base distincte, ou base courante avec --live)';

    public function handle(): int
    {
        $file = (string) $this->argument('file');
        if (! $this->checksumOk($file)) {
            $this->error('Empreinte absente ou incorrecte : restauration refusée.');

            return self::FAILURE;
        }

        $config = (array) config('database.connections.'.DB::getDefaultConnection());
        $current = (string) $config['database'];
        $into = (string) $this->option('into');

        if ($this->option('live') === ($into !== '')) {
            $this->error('Choisir soit --into=<base d\'essai>, soit --live.');

            return self::FAILURE;
        }

        if ($into !== '' && $into === $current) {
            $this->error('La base d\'essai doit être différente de la base courante.');

            return self::FAILURE;
        }

        $target = $this->option('live') ? $current : $into;

        if ($this->option('live')) {
            if (! $this->confirm("Remplacer TOUTE la base « {$current} » par cette sauvegarde ? Les données plus récentes seront perdues.")) {
                return self::FAILURE;
            }
            $safety = dirname($file).'/'.date('YmdHis').'-avant-restauration.sql.gz';
            if ($this->call('app:backup-db', ['output' => $safety]) !== self::SUCCESS) {
                $this->error('Sauvegarde de sécurité impossible : restauration annulée.');

                return self::FAILURE;
            }
        }

        if (! $this->load($file, $target, $config)) {
            $this->error("Restauration dans « {$target} » échouée.");

            return self::FAILURE;
        }

        $this->info("Sauvegarde restaurée dans « {$target} ».");

        return $this->option('compare') && $into !== '' ? $this->compare($current, $into) : self::SUCCESS;
    }

    private function checksumOk(string $file): bool
    {
        if (! is_file($file) || ! is_file($file.'.sha256')) {
            return false;
        }
        $expected = strtok((string) file_get_contents($file.'.sha256'), ' ');

        return is_string($expected) && hash_equals($expected, hash_file('sha256', $file));
    }

    /** @param  array<string, mixed>  $config */
    private function load(string $file, string $target, array $config): bool
    {
        $previousUmask = umask(0077);
        $defaults = tempnam(sys_get_temp_dir(), 'et-db-');
        try {
            file_put_contents($defaults, sprintf(
                "[client]\nuser=\"%s\"\npassword=\"%s\"\nhost=\"%s\"\nport=%s\n",
                addcslashes((string) $config['username'], '\\"'),
                addcslashes((string) $config['password'], '\\"'),
                addcslashes((string) $config['host'], '\\"'),
                (string) $config['port'],
            ));
            $client = (new ExecutableFinder)->find('mariadb') ?? 'mysql';
            $process = new Process([
                'bash', '-c', 'set -o pipefail; gzip -dc "$1" | "$2" --defaults-extra-file="$3" "$4"',
                'restore', $file, $client, $defaults, $target,
            ]);
            $process->setTimeout(1200)->run();

            return $process->isSuccessful();
        } finally {
            @unlink($defaults);
            umask($previousUmask);
        }
    }

    private function compare(string $current, string $into): int
    {
        $tables = collect(DB::select('select table_name as t from information_schema.tables where table_schema = ? order by table_name', [$current]))->pluck('t');
        $rows = [];
        $differences = 0;
        foreach ($tables as $table) {
            $a = (int) DB::table("{$current}.{$table}")->count();
            $b = (int) DB::table("{$into}.{$table}")->count();
            $differences += $a === $b ? 0 : 1;
            $rows[] = [$table, $a, $b, $a === $b ? 'identique' : 'DIFFÉRENT'];
        }
        $this->table(['Table', 'Base courante', 'Restauration', 'État'], $rows);

        if ($differences > 0) {
            $this->warn("{$differences} table(s) différente(s) : normal seulement si des écritures ont eu lieu depuis la sauvegarde.");

            return self::FAILURE;
        }
        $this->info('✔ Essai de restauration conforme : toutes les tables ont le même nombre de lignes.');

        return self::SUCCESS;
    }
}
