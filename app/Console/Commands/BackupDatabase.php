<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Sauvegarde de la base avant migration ou retour arrière.
 *
 * - Les identifiants passent par un fichier d'options temporaire (droits 0600),
 *   jamais par la ligne de commande ni par une variable d'environnement.
 * - Fichier compressé, droits 0600, dossier 0700, empreinte SHA-256.
 * - Contrôle d'intégrité (gzip valide, fin de dump présente) : en cas d'échec,
 *   la commande échoue et le déploiement s'arrête.
 */
class BackupDatabase extends Command
{
    protected $signature = 'app:backup-db {output : Fichier .sql.gz à créer (le dossier est créé en 0700)}';

    protected $description = 'Sauvegarde vérifiée de la base de données (avant migration ou retour arrière)';

    public function handle(): int
    {
        $output = (string) $this->argument('output');
        if (! str_ends_with($output, '.sql.gz') || file_exists($output)) {
            $this->error('Le fichier doit se terminer par .sql.gz et ne pas exister.');

            return self::FAILURE;
        }

        $dir = dirname($output);
        if (! is_dir($dir)) {
            // Créé ici, donc privé ; un dossier existant n'est jamais modifié (droits de /tmp, etc.).
            if (! mkdir($dir, 0700, true)) {
                $this->error('Dossier de sauvegarde impossible à créer.');

                return self::FAILURE;
            }
            chmod($dir, 0700);
        }

        $config = (array) config('database.connections.'.DB::getDefaultConnection());
        $previousUmask = umask(0077);
        $defaults = tempnam(sys_get_temp_dir(), 'et-db-');

        try {
            file_put_contents($defaults, sprintf(
                "[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n",
                $this->escape((string) $config['username']),
                $this->escape((string) $config['password']),
                $this->escape((string) $config['host']),
                (string) $config['port'],
            ));
            chmod($defaults, 0600);

            $dump = (new ExecutableFinder)->find('mariadb-dump') ?? 'mysqldump';
            $process = new Process([
                'bash', '-c',
                'set -o pipefail; "$1" --defaults-extra-file="$2" --single-transaction --quick --routines --triggers --hex-blob --no-tablespaces "$3" | gzip -9 > "$4"',
                'backup', $dump, $defaults, (string) $config['database'], $output,
            ]);
            $process->setTimeout(600)->run();

            if (! $process->isSuccessful() || ! $this->verify($output)) {
                @unlink($output);
                $this->error('Sauvegarde échouée ou incomplète : opération annulée.');

                return self::FAILURE;
            }
        } finally {
            @unlink($defaults);
            umask($previousUmask);
        }

        chmod($output, 0600);
        file_put_contents($output.'.sha256', hash_file('sha256', $output).'  '.basename($output)."\n");
        chmod($output.'.sha256', 0600);

        $this->info('Sauvegarde vérifiée : '.$output.' ('.number_format(filesize($output) / 1024, 0, '.', "'").' Kio)');

        return self::SUCCESS;
    }

    private function verify(string $file): bool
    {
        if (! is_file($file) || filesize($file) < 100) {
            return false;
        }
        $test = new Process(['gzip', '-t', $file]);
        $test->run();
        if (! $test->isSuccessful()) {
            return false;
        }
        $tail = new Process(['bash', '-c', 'gzip -dc "$1" | tail -n 1', 'verify', $file]);
        $tail->run();

        return str_contains($tail->getOutput(), 'Dump completed');
    }

    private function escape(string $value): string
    {
        return '"'.addcslashes($value, '\\"').'"';
    }
}
