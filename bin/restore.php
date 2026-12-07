<?php

declare(strict_types=1);

use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Updates\VerifiedBackup;

if (PHP_SAPI !== 'cli' || ($argv[1] ?? '') !== '--stdin') {
    fwrite(STDERR, "Run this recovery tool from the command line with --stdin.\n");
    exit(1);
}

try {
    require dirname(__DIR__).'/vendor/autoload.php';
    $input = stream_get_contents(STDIN);
    if ($input === false) {
        throw new RuntimeException('Cannot read recovery input.');
    }
    $values = json_decode($input, true, 512, JSON_THROW_ON_ERROR);
    foreach (['archive', 'dsn', 'db_user', 'db_password'] as $key) {
        if (!is_array($values) || !isset($values[$key]) || !is_string($values[$key])) {
            throw new RuntimeException('Missing recovery field: '.$key);
        }
    }
    $db = Database::connect($values['dsn'], $values['db_user'], $values['db_password']);
    VerifiedBackup::restore($values['archive'], $db);
    fwrite(STDOUT, "Backup verified and restored to the empty destination database.\n");
} catch (Throwable $e) {
    fwrite(STDERR, "Recovery failed: ".$e->getMessage()."\nThe destination may contain partial data; use a new empty database before retrying.\n");
    exit(1);
}
