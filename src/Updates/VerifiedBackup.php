<?php

declare(strict_types=1);

namespace OpenAccounts\Updates;

use PDO;
use ZipArchive;

final class VerifiedBackup
{
    private const MAX_MANIFEST_BYTES = 16_000_000;

    /**
     * The restore database must be dedicated and empty; the caller must prevent
     * application writes for the whole operation.
     */
    public static function create(PDO $source, PDO $restore, string $root, string $storage, ?string $migrationDirectory = null): string
    {
        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('Verified backups require the PHP zip extension.');
        }

        $sourceName = (string) $source->query('SELECT DATABASE()')->fetchColumn();
        $restoreName = (string) $restore->query('SELECT DATABASE()')->fetchColumn();
        if ($sourceName === '' || $restoreName === '' || $sourceName === $restoreName) {
            throw new \RuntimeException('Configure a separate, empty restore-test database with a different name.');
        }
        if (self::objects($restore) !== []) {
            throw new \RuntimeException('The restore-test database must be empty; existing objects will not be removed.');
        }
        $tables = self::tables($source);
        if ($tables === []) {
            throw new \RuntimeException('The application database contains no tables to back up.');
        }
        $backupDir = $storage.'/backups';
        if (!is_dir($backupDir) && !mkdir($backupDir, 0700, true)) {
            throw new \RuntimeException('Cannot create private backup directory.');
        }
        $id = gmdate('Ymd-His').'-'.bin2hex(random_bytes(12));
        $snapshot = $backupDir.'/'.$id.'.database.tmp';
        $archive = $backupDir.'/'.$id.'.zip';
        $stream = fopen($snapshot, 'xb');
        if ($stream === false) {
            throw new \RuntimeException('Cannot create private database snapshot.');
        }
        try {
            if (!chmod($snapshot, 0600)) {
                throw new \RuntimeException('Cannot restrict access to database snapshot.');
            }
            self::dump($source, $tables, $stream);
            fclose($stream);
            $stream = null;
            $manifest = self::archive($root, $storage, $snapshot, $archive);
            self::verifyFiles($archive, $manifest);
            self::verifyDatabase($archive, $restore, $migrationDirectory);
            return $archive;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
            if (is_file($snapshot) && !unlink($snapshot)) {
                throw new \RuntimeException('Cannot remove private temporary database snapshot.');
            }
        }
    }

    public static function restore(string $archive, PDO $destination): void
    {
        if (self::objects($destination) !== []) {
            throw new \RuntimeException('The restore destination must be empty; existing objects will not be removed.');
        }
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException('Cannot open backup archive.');
        }
        try {
            $data = $zip->getFromName('manifest.json', self::MAX_MANIFEST_BYTES + 1);
            if ($data === false || strlen($data) > self::MAX_MANIFEST_BYTES) {
                throw new \RuntimeException('Cannot read backup manifest.');
            }
            $manifest = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($manifest) || !isset($manifest['database.jsonl'])) {
                throw new \RuntimeException('Invalid backup manifest.');
            }
            foreach ($manifest as $name => $hash) {
                if (!is_string($name) || !is_string($hash) || !preg_match('/^[a-f0-9]{64}$/D', $hash)
                    || ($name !== 'database.jsonl' && (!str_starts_with($name, 'files/') || str_contains($name, '\\')
                        || preg_match('#(?:^|/)(?:\.{1,2}|)(?:/|$)#D', $name)))) {
                    throw new \RuntimeException('Invalid backup manifest entry.');
                }
            }
        } finally {
            $zip->close();
        }
        self::verifyFiles($archive, $manifest);
        self::verifyDatabase($archive, $destination, null, true);
    }

    /** @return list<array<string, mixed>> */
    private static function objects(PDO $db): array
    {
        $objects = $db->query("SELECT TABLE_NAME AS name, TABLE_TYPE AS type, ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME")->fetchAll();
        foreach (['TRIGGERS', 'ROUTINES', 'EVENTS'] as $type) {
            $column = match ($type) {
                'TRIGGERS' => 'TRIGGER_SCHEMA',
                'ROUTINES' => 'ROUTINE_SCHEMA',
                'EVENTS' => 'EVENT_SCHEMA',
            };
            $count = (int) $db->query('SELECT COUNT(*) FROM information_schema.'.$type.' WHERE '.$column.' = DATABASE()')->fetchColumn();
            if ($count !== 0) {
                throw new \RuntimeException('Database triggers, routines, or events are not supported by verified backups.');
            }
        }
        return $objects;
    }

    /** @return list<string> */
    private static function tables(PDO $db): array
    {
        $tables = [];
        foreach (self::objects($db) as $object) {
            $name = $object['name'];
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9_]{1,64}$/D', $name) || $object['type'] !== 'BASE TABLE' || strtoupper((string) $object['engine']) !== 'INNODB') {
                throw new \RuntimeException('Verified backups require ordinary InnoDB tables with simple names and no views.');
            }
            $tables[] = $name;
        }
        return $tables;
    }

    private static function identifier(string $value): string
    {
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/D', $value)) {
            throw new \RuntimeException('Unsupported database identifier.');
        }
        return '`'.$value.'`';
    }

    /** @param resource $stream
     * @param array<string, mixed> $record
     */
    private static function write($stream, array $record): void
    {
        $line = json_encode($record, JSON_THROW_ON_ERROR)."\n";
        if (fwrite($stream, $line) !== strlen($line)) {
            throw new \RuntimeException('Cannot write the complete database snapshot.');
        }
    }

    /** @param list<string> $tables
     * @param resource $stream
     */
    private static function dump(PDO $db, array $tables, $stream): void
    {
        $db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $db->exec('START TRANSACTION WITH CONSISTENT SNAPSHOT');
        try {
            foreach ($tables as $table) {
                $quoted = self::identifier($table);
                $ddl = $db->query('SHOW CREATE TABLE '.$quoted)->fetch(PDO::FETCH_NUM);
                if (!$ddl || !isset($ddl[1]) || !is_string($ddl[1])) {
                    throw new \RuntimeException('Cannot read table definition: '.$table);
                }
                $columns = [];
                foreach ($db->query('SHOW FULL COLUMNS FROM '.$quoted)->fetchAll() as $column) {
                    if (preg_match('/\b(?:VIRTUAL|STORED|PERSISTENT) GENERATED\b/', strtoupper((string) $column['Extra']))) {
                        throw new \RuntimeException('Generated columns are not supported by verified backups.');
                    }
                    $columns[] = (string) $column['Field'];
                    self::identifier((string) $column['Field']);
                }
                $primary = [];
                $expectedDdl = null;
                $indexes = $db->query('SHOW INDEX FROM '.$quoted." WHERE Key_name = 'PRIMARY'")->fetchAll();
                usort($indexes, static fn (array $a, array $b): int => (int) $a['Seq_in_index'] <=> (int) $b['Seq_in_index']);
                foreach ($indexes as $index) {
                    $primary[] = (string) $index['Column_name'];
                }
                if ($columns === [] || $primary === []) {
                    throw new \RuntimeException('Each backed-up table must have columns and a primary key.');
                }
                self::write($stream, ['type' => 'table', 'name' => $table, 'ddl' => base64_encode($ddl[1]), 'columns' => $columns, 'primary' => $primary]);
                $order = implode(', ', array_map(self::identifier(...), $primary));
                $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, false);
                $rows = $db->query('SELECT * FROM '.$quoted.' ORDER BY '.$order);
                try {
                    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                        self::write($stream, ['type' => 'row', 'values' => array_map(static fn ($value): ?string => $value === null ? null : base64_encode((string) $value), $row)]);
                    }
                } finally {
                    $rows->closeCursor();
                    $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
                }
                self::write($stream, ['type' => 'end']);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        } finally {
            $db->setAttribute(PDO::MYSQL_ATTR_USE_BUFFERED_QUERY, true);
        }
    }

    /** @return array<string, string> */
    private static function archive(string $root, string $storage, string $snapshot, string $target): array
    {
        $reservation = fopen($target, 'xb');
        if ($reservation === false) {
            throw new \RuntimeException('Cannot create private backup archive.');
        }
        fclose($reservation);
        if (!chmod($target, 0600)) {
            throw new \RuntimeException('Cannot restrict access to backup archive.');
        }
        $zip = new ZipArchive();
        if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new \RuntimeException('Cannot open private backup archive.');
        }
        $rootPath = realpath($root);
        $storagePath = realpath($storage);
        if ($rootPath === false || $storagePath === false) {
            throw new \RuntimeException('Cannot resolve backup paths.');
        }
        $manifest = [];
        try {
            $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($rootPath, \FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                $path = $file->getPathname();
                $relative = str_replace('\\', '/', substr($path, strlen($rootPath) + 1));
                $resolved = realpath($path);
                if ($resolved === false) {
                    throw new \RuntimeException('Cannot resolve an application file for backup.');
                }
                if ($resolved === $storagePath || str_starts_with($resolved, $storagePath.DIRECTORY_SEPARATOR)
                    || preg_match('#^(?:\.git|dist|\.phpunit\.cache)(?:/|$)#D', $relative)) {
                    continue;
                }
                if ($file->isLink() || !$file->isFile()) {
                    throw new \RuntimeException('Backups do not support symbolic links or special files.');
                }
                $name = 'files/'.$relative;
                $hash = hash_file('sha256', $path);
                if ($hash === false || !$zip->addFile($path, $name)) {
                    throw new \RuntimeException('Cannot add an application file to backup.');
                }
                $manifest[$name] = $hash;
            }
            $hash = hash_file('sha256', $snapshot);
            if ($hash === false || !$zip->addFile($snapshot, 'database.jsonl')) {
                throw new \RuntimeException('Cannot add database snapshot to backup.');
            }
            $manifest['database.jsonl'] = $hash;
            $manifestJson = json_encode($manifest, JSON_THROW_ON_ERROR);
            if (strlen($manifestJson) > self::MAX_MANIFEST_BYTES) {
                throw new \RuntimeException('Backup manifest exceeds the supported size.');
            }
            if (!$zip->addFromString('manifest.json', $manifestJson)) {
                throw new \RuntimeException('Cannot record the backup manifest.');
            }
        } finally {
            if (!$zip->close()) {
                throw new \RuntimeException('Cannot finalize backup archive.');
            }
        }
        return $manifest;
    }

    /** @param array<string, string> $manifest */
    private static function verifyFiles(string $archive, array $manifest): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CHECKCONS) !== true || $zip->numFiles !== count($manifest) + 1) {
            throw new \RuntimeException('Cannot verify the backup archive.');
        }
        try {
            if ($zip->getFromName('manifest.json') !== json_encode($manifest, JSON_THROW_ON_ERROR)) {
                throw new \RuntimeException('Backup manifest verification failed.');
            }
            foreach ($manifest as $name => $expected) {
                $stream = $zip->getStream($name);
                if ($stream === false) {
                    throw new \RuntimeException('Backup is missing a file.');
                }
                $hash = hash_init('sha256');
                hash_update_stream($hash, $stream);
                fclose($stream);
                if (!hash_equals($expected, hash_final($hash))) {
                    throw new \RuntimeException('Backup file verification failed.');
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function verifyDatabase(string $archive, PDO $restore, ?string $migrationDirectory, bool $keep = false): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException('Cannot open database backup for restore testing.');
        }
        $stream = $zip->getStream('database.jsonl');
        if ($stream === false) {
            $zip->close();
            throw new \RuntimeException('Backup database snapshot is missing.');
        }
        $created = [];
        $table = null;
        $columns = [];
        $primary = [];
        $expectedHash = null;
        $insert = null;
        $restore->exec('SET FOREIGN_KEY_CHECKS = 0');
        try {
            while (($line = fgets($stream)) !== false) {
                $record = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($record) || !isset($record['type'])) {
                    throw new \RuntimeException('Invalid database backup record.');
                }
                if ($record['type'] === 'table' && $table === null) {
                    $table = $record['name'];
                    if (!is_string($table) || !isset($record['ddl'], $record['columns'], $record['primary']) || !is_string($record['ddl']) || !is_array($record['columns']) || !is_array($record['primary'])) {
                        throw new \RuntimeException('Invalid table definition in database backup.');
                    }
                    $quoted = self::identifier($table);
                    $ddl = base64_decode($record['ddl'], true);
                    if ($ddl === false) {
                        throw new \RuntimeException('Invalid table definition encoding.');
                    }
                    $expectedDdl = $ddl;
                    $restore->exec($ddl);
                    $created[] = $table;
                    $columns = $record['columns'];
                    $primary = $record['primary'];
                    $columnSql = implode(', ', array_map(self::identifier(...), $columns));
                    $insert = $restore->prepare('INSERT INTO '.$quoted.' ('.$columnSql.') VALUES ('.implode(', ', array_fill(0, count($columns), '?')).')');
                    $expectedHash = hash_init('sha256');
                } elseif ($record['type'] === 'row' && $table !== null && $insert !== null && $expectedHash !== null) {
                    if (!isset($record['values']) || !is_array($record['values']) || count($record['values']) !== count($columns)) {
                        throw new \RuntimeException('Invalid row in database backup.');
                    }
                    $values = [];
                    foreach ($record['values'] as $value) {
                        if ($value !== null && (!is_string($value) || base64_decode($value, true) === false)) {
                            throw new \RuntimeException('Invalid value in database backup.');
                        }
                        $values[] = $value === null ? null : base64_decode($value, true);
                    }
                    $insert->execute($values);
                    hash_update($expectedHash, $line);
                } elseif ($record['type'] === 'end' && $table !== null && $expectedHash !== null && $expectedDdl !== null) {
                    $actualHash = hash_init('sha256');
                    $order = implode(', ', array_map(self::identifier(...), $primary));
                    $rows = $restore->query('SELECT * FROM '.self::identifier($table).' ORDER BY '.$order);
                    while (($row = $rows->fetch(PDO::FETCH_NUM)) !== false) {
                        $values = array_map(static fn ($value): ?string => $value === null ? null : base64_encode((string) $value), $row);
                        hash_update($actualHash, json_encode(['type' => 'row', 'values' => $values], JSON_THROW_ON_ERROR)."\n");
                    }
                    if (!hash_equals(hash_final($expectedHash), hash_final($actualHash))) {
                        throw new \RuntimeException('Restored database content does not match the backup.');
                    }
                    $actualDdl = $restore->query('SHOW CREATE TABLE '.self::identifier($table))->fetch(PDO::FETCH_NUM);
                    if (!$actualDdl || !isset($actualDdl[1]) || $actualDdl[1] !== $expectedDdl) {
                        throw new \RuntimeException('Restored table definition does not match the backup.');
                    }
                    $table = null;
                    $insert = null;
                    $expectedHash = null;
                    $expectedDdl = null;
                } else {
                    throw new \RuntimeException('Unexpected database backup record.');
                }
            }
            if (!feof($stream) || $table !== null || $created === []) {
                throw new \RuntimeException('Database restore test did not finish.');
            }
            if ($migrationDirectory !== null) {
                Migrations::run($restore, $migrationDirectory);
            }
            if (!$keep) {
                foreach (array_reverse(self::tables($restore)) as $name) {
                    $restore->exec('DROP TABLE '.self::identifier($name));
                }
            }
        } finally {
            $restore->exec('SET FOREIGN_KEY_CHECKS = 1');
            fclose($stream);
            $zip->close();
        }
    }
}
