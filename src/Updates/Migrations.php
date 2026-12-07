<?php

declare(strict_types=1);

namespace OpenAccounts\Updates;

use PDO;

final class Migrations
{
    public static function target(string $directory): int
    {
        $contents = file_get_contents($directory.'/schema-version');
        if ($contents === false || !preg_match('/^[1-9]\d{0,5}$/D', trim($contents))) {
            throw new \RuntimeException('Release has an invalid schema version.');
        }
        return (int) trim($contents);
    }

    /**
     * Migrations are trusted release code and run without a surrounding
     * transaction because MySQL DDL may commit implicitly.
     */
    public static function run(PDO $db, string $directory): void
    {
        $target = self::target($directory);
        $current = $db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($current === false || (int) $current < 1 || (int) $current > $target) {
            throw new \RuntimeException('Installed schema is missing or newer than this release.');
        }
        $files = glob($directory.'/migrations/*.php');
        if ($files === false) {
            throw new \RuntimeException('Cannot read release migrations.');
        }
        $steps = [];
        foreach ($files as $file) {
            $name = basename($file);
            if (!preg_match('/^([0-9]{3,6})_[a-z0-9_]+\.php$/D', $name, $match)) {
                throw new \RuntimeException('Invalid migration filename: '.$name);
            }
            $number = (int) $match[1];
            if ($number < 2 || isset($steps[$number])) {
                throw new \RuntimeException('Duplicate or invalid migration version.');
            }
            $steps[$number] = $file;
        }
        for ($version = (int) $current + 1; $version <= $target; ++$version) {
            if (!isset($steps[$version])) {
                throw new \RuntimeException('Release is missing migration '.$version.'.');
            }
        }
        foreach ($steps as $version => $file) {
            if ($version > $target) {
                throw new \RuntimeException('Release contains a migration newer than its schema version.');
            }
        }
        for ($version = (int) $current + 1; $version <= $target; ++$version) {
            $migration = require $steps[$version];
            if (!is_callable($migration)) {
                throw new \RuntimeException('Migration '.$version.' must return a callable.');
            }
            $migration($db);
            if ($db->inTransaction()) {
                throw new \RuntimeException('Migration '.$version.' left a transaction open.');
            }
            $statement = $db->prepare('UPDATE installation SET schema_version = ? WHERE id = 1 AND schema_version = ?');
            $statement->execute([$version, $version - 1]);
            if ($statement->rowCount() !== 1) {
                throw new \RuntimeException('Schema version changed while migrating.');
            }
        }
    }
}
