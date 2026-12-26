<?php

namespace App\Console\Commands;

use App\Backup\RestoreDrill;
use App\Models\AuditLog;
use Illuminate\Console\Command;

/**
 * Essai complet de restauration à blanc (décision 0031) : export chiffré, restauration dans une
 * base d'essai distincte, comparaison avec la base courante, nettoyage. Aucun mot de passe à
 * saisir ni à conserver ; la base courante n'est jamais écrite.
 */
class RestoreDrillCommand extends Command
{
    protected $signature = 'app:restore-drill
        {--into= : Base d’essai distincte (nom finissant par _essai ou _restauration)}
        {--work-dir= : Dossier temporaire hors de l’application (par défaut le dossier temporaire du système)}
        {--reset : Vider la base d’essai si un essai précédent l’a remplie}
        {--status : Afficher le dernier essai sans en lancer un nouveau}';

    protected $description = 'Essai de restauration à blanc : export, restauration dans une base d’essai, comparaison';

    public function handle(RestoreDrill $drill): int
    {
        if ($this->option('status')) {
            $last = RestoreDrill::last();
            if (! $last) {
                $this->warn('Aucun essai de restauration enregistré.');

                return self::FAILURE;
            }
            $this->line(($last['ok'] ? '✔ Réussi' : '✘ Échec').' le '.$last['at'].' ('.$last['database'].')'.($last['error'] ? ' : '.$last['error'] : ''));

            return $last['ok'] ? self::SUCCESS : self::FAILURE;
        }
        $into = (string) $this->option('into');
        if ($into === '') {
            $this->error('Préciser la base d’essai : --into=<nom>_essai');

            return self::FAILURE;
        }
        $this->line('Essai en cours : les modifications dans l’administration attendent jusqu’à la fin.');
        try {
            $r = $drill->run($into, $this->option('work-dir') ?: null, (bool) $this->option('reset'));
        } catch (\RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
        AuditLog::record('backup.restore_drill', null, ['ok' => $r['ok'], 'tables' => count($r['tables']), 'rows' => $r['rows'], 'files' => $r['files'], 'seconds' => $r['seconds']]);

        if ($r['tables']) {
            $this->table(['Table', 'Lignes', 'Copie'], array_map(fn ($t) => [$t['table'], $t['rows'], $t['identical'] ? 'identique' : 'DIFFÉRENTE'], $r['tables']));
        }
        if (! $r['ok']) {
            $this->error('✘ Essai de restauration en échec : '.$r['error']);

            return self::FAILURE;
        }
        $this->info("✔ Essai réussi en {$r['seconds']} s : ".count($r['tables'])." tables et {$r['rows']} lignes identiques, {$r['files']} fichier(s) vérifiés. Export et fichiers d’essai supprimés.");

        return self::SUCCESS;
    }
}
