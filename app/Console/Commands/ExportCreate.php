<?php

namespace App\Console\Commands;

use App\Backup\Exporter;
use App\Backup\IncompleteExport;
use App\Models\AuditLog;
use Illuminate\Console\Command;

/**
 * Export complet et chiffré depuis la console (même contenu que Plus › Sauvegarde).
 * Le mot de passe est demandé deux fois, ou lu dans un fichier privé (--password-file,
 * droits 0600) pour une tâche planifiée ; jamais sur la ligne de commande.
 */
class ExportCreate extends Command
{
    protected $signature = 'app:export
        {--dir= : Dossier de destination (par défaut storage/app/private/exports)}
        {--password-file= : Fichier contenant le mot de passe (droits 0600)}
        {--incomplet : Accepter des photos manquantes (export marqué « incomplet »)}';

    protected $description = 'Export complet chiffré : base, photos, dossiers d’import, tableur et manifeste d’empreintes';

    public function handle(): int
    {
        $password = $this->password();
        if ($password === null) {
            return self::FAILURE;
        }

        try {
            $r = (new Exporter)->create($password, $this->option('dir') ?: null, (bool) $this->option('incomplet'));
        } catch (IncompleteExport $e) {
            $this->error($e->getMessage());
            foreach ($e->missing as $missing) {
                $this->line("  absent : {$missing}");
            }
            $this->line('Rétablir ces fichiers, ou relancer avec --incomplet pour un export marqué incomplet.');

            return self::FAILURE;
        } catch (\Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        AuditLog::record('export.created', null, ['file' => basename($r['path']), 'tables' => $r['tables'], 'files' => $r['files'], 'complete' => $r['complete'], 'missing' => count($r['missing'])]);

        $r['complete'] ? $this->info("Export vérifié : {$r['path']}") : $this->warn("EXPORT INCOMPLET (marqué comme tel) : {$r['path']}");
        $this->line("{$r['tables']} tables, {$r['rows']} lignes, {$r['files']} fichiers, ".number_format($r['bytes'] / 1048576, 1, '.', "'").' Mio');
        $this->line("SHA-256 : {$r['sha256']}");
        foreach ($r['missing'] as $missing) {
            $this->warn("Absent de l’export : {$missing}");
        }

        return self::SUCCESS;
    }

    private function password(): ?string
    {
        $file = (string) $this->option('password-file');
        if ($file !== '') {
            clearstatcache();
            if (! is_file($file) || (fileperms($file) & 0077) !== 0) {
                $this->error('Fichier de mot de passe absent ou lisible par d’autres (droits 0600 attendus).');

                return null;
            }

            return rtrim((string) file_get_contents($file), "\r\n");
        }
        $password = (string) $this->secret('Mot de passe de l’export (12 caractères au moins)');
        if ($password !== (string) $this->secret('Confirmer le mot de passe')) {
            $this->error('Les deux mots de passe diffèrent.');

            return null;
        }

        return $password;
    }
}
