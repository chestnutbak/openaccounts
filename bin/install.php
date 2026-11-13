<?php

declare(strict_types=1);

use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;

require dirname(__DIR__).'/vendor/autoload.php';

try {
    $root = dirname(__DIR__);
    if (!is_file($root.'/config/local.php')) {
        throw new RuntimeException('Create private config/local.php first.');
    }
    $config = new Config(require $root.'/config/local.php', $root);
    $db = Database::connect($config->string('dsn'), $config->string('db_user'), $config->string('db_password'));
    if (($argv[1] ?? '') !== '--stdin') {
        throw new RuntimeException('Usage: php bin/install.php --stdin. Supply installation fields as JSON on standard input, not command-line arguments.');
    }
    $json = stream_get_contents(STDIN);
    if ($json === false) {
        throw new RuntimeException('Cannot read installation input.');
    }
    $input = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
    if (!is_array($input)) {
        throw new RuntimeException('Installation input must be a JSON object.');
    }
    $values = [];
    foreach ($input as $key => $value) {
        if (!is_string($key) || !is_string($value)) {
            throw new RuntimeException('Installation fields must be strings.');
        }
        $values[$key] = $value;
    }
    (new Installer($db, $root.'/database/migrations/001_initial.sql', $config->string('setup_token')))->install($values);
    fwrite(STDOUT, "Installation completed. Browser setup is now disabled.\n");
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n");
    exit(1);
}
