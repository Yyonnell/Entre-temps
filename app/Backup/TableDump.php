<?php

namespace App\Backup;

use Illuminate\Database\Connection;

/**
 * Lecture déterministe d'une table : lignes triées par clé primaire, sérialisées en JSON
 * stable. La même fonction sert à l'export et au contrôle après restauration, si bien que
 * deux bases identiques donnent exactement les mêmes empreintes.
 */
final class TableDump
{
    public function __construct(private Connection $db, private string $privateRoot) {}

    /** @return list<string> tables de la base, triées */
    public function tables(): array
    {
        return array_values(array_map(
            fn ($r) => (string) $r->t,
            $this->db->select('select table_name as t from information_schema.tables where table_schema = database() and table_type = ? order by table_name', ['BASE TABLE']),
        ));
    }

    /**
     * Tables de la liste blanche, présentes dans la base. Une table de la liste qui manque
     * signale un schéma inattendu : l'export s'arrête plutôt que d'être partiel.
     *
     * @return list<string>
     */
    public function exportedTables(): array
    {
        $existing = $this->tables();
        $absent = array_diff(ExportFormat::TABLES, $existing);
        if ($absent) {
            throw new \RuntimeException('Table attendue absente de la base : '.implode(', ', $absent).'. Exécuter les migrations.');
        }

        return array_values(array_filter($existing, fn (string $t) => in_array($t, ExportFormat::TABLES, true)));
    }

    /** @return list<string> colonnes de tri : clé primaire, sinon toutes les colonnes */
    public function orderColumns(string $table): array
    {
        $pk = array_map(fn ($r) => (string) $r->c, $this->db->select(
            'select column_name as c from information_schema.key_column_usage where table_schema = database() and table_name = ? and constraint_name = ? order by ordinal_position',
            [$table, 'PRIMARY'],
        ));

        return $pk ?: $this->columns($table);
    }

    /** @return list<string> */
    public function columns(string $table): array
    {
        return array_map(fn ($r) => (string) $r->c, $this->db->select(
            'select column_name as c from information_schema.columns where table_schema = database() and table_name = ? order by ordinal_position',
            [$table],
        ));
    }

    /** @return list<array<string, mixed>> lignes normalisées (chemins absolus rendus neutres) */
    public function rows(string $table): array
    {
        $query = $this->db->table($table);
        foreach ($this->orderColumns($table) as $column) {
            $query->orderBy($column);
        }

        return array_map(fn ($row) => $this->neutral($table, (array) $row), $query->get()->all());
    }

    public function json(string $table): string
    {
        return self::encode($this->rows($table));
    }

    /** @param  list<array<string, mixed>>  $rows */
    public static function encode(array $rows): string
    {
        return json_encode($rows, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR)."\n";
    }

    /**
     * Les lots d'import gardent le chemin absolu de leur dossier : il devient relatif au
     * disque privé, pour être valable sur un autre hébergement.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function neutral(string $table, array $row): array
    {
        // Lot 8b : les comptes (secrets) ne sont jamais exportés, donc le lien hôte → compte non plus. Après une
        // restauration, le propriétaire historique se rattache au plus ancien compte ; un second hôte est relié
        // de nouveau par la commande admin:add-host.
        if ($table === 'hosts' && array_key_exists('user_id', $row)) {
            $row['user_id'] = null;
        }
        if ($table === 'import_batches' && is_string($row['storage_path'] ?? null)) {
            $root = rtrim($this->privateRoot, '/').'/';
            if (str_starts_with($row['storage_path'], $root)) {
                $row['storage_path'] = ExportFormat::PRIVATE_ROOT.substr($row['storage_path'], strlen($root));
            }
        }

        return $row;
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function local(string $table, array $row): array
    {
        // Lot 8b : un lien de compte venu d'une archive n'est jamais repris (les comptes ne sont pas restaurés).
        if ($table === 'hosts' && array_key_exists('user_id', $row)) {
            $row['user_id'] = null;
        }
        if ($table === 'import_batches' && is_string($row['storage_path'] ?? null) && str_starts_with($row['storage_path'], ExportFormat::PRIVATE_ROOT)) {
            $row['storage_path'] = rtrim($this->privateRoot, '/').'/'.substr($row['storage_path'], strlen(ExportFormat::PRIVATE_ROOT));
        }

        return $row;
    }
}
