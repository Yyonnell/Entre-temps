<?php

namespace Tests\Feature;

use App\Import\ImportSafety;
use RuntimeException;

/** Sauvegarde simulée : comptée, ou en échec pour vérifier que rien n'est écrit. */
class FakeImportSafety extends ImportSafety
{
    /** @var list<string> */
    public array $backups = [];

    public bool $failBackup = false;

    protected function backup(string $reason): string
    {
        if ($this->failBackup) {
            throw new RuntimeException('Sauvegarde de la base impossible : rien n’a été modifié.');
        }
        $this->backups[] = $reason;

        return 'fictive';
    }
}
