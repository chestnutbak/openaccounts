<?php

declare(strict_types=1);

namespace OpenAccounts\Infrastructure;

use PDO;

final class Database
{
    public static function connect(string $dsn, string $user, string $password): PDO
    {
        if (!str_starts_with($dsn, 'mysql:') || !str_contains($dsn, 'charset=utf8mb4')) {
            throw new \RuntimeException('Configure a MySQL DSN with charset=utf8mb4.');
        }
        $db = new PDO($dsn, $user, $password, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        ]);
        $version = (string) $db->query('SELECT VERSION()')->fetchColumn();
        $maria = str_contains($version, 'MariaDB');
        preg_match('/(\d+\.\d+\.\d+)/', $version, $matches);
        if (!isset($matches[1]) || version_compare($matches[1], $maria ? '10.11.0' : '8.0.16', '<')) {
            throw new \RuntimeException('MySQL 8.0.16+ or MariaDB 10.11+ is required.');
        }
        $db->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,ERROR_FOR_DIVISION_BY_ZERO,NO_ENGINE_SUBSTITUTION'");
        $db->exec("SET time_zone = '+00:00'");
        return $db;
    }

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    public static function transaction(PDO $db, callable $operation): mixed
    {
        if ($db->inTransaction()) {
            static $nextSavepoint = 0;
            $savepoint = 'oa_nested_'.++$nextSavepoint;
            $db->exec('SAVEPOINT '.$savepoint);
            try {
                $result = $operation();
                $db->exec('RELEASE SAVEPOINT '.$savepoint);
                return $result;
            } catch (\Throwable $e) {
                $db->exec('ROLLBACK TO SAVEPOINT '.$savepoint);
                $db->exec('RELEASE SAVEPOINT '.$savepoint);
                throw $e;
            }
        }
        return self::newTransaction($db, $operation);
    }

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    private static function newTransaction(PDO $db, callable $operation): mixed
    {
        $db->beginTransaction();
        try {
            $result = $operation();
            $db->commit();
            return $result;
        } catch (\Throwable $e) {
            if ($db->inTransaction()) {
                $db->rollBack();
            }
            throw $e;
        }
    }

    /** @param array<string, mixed> $details */
    public static function audit(PDO $db, int $actor, string $action, array $details): void
    {
        $statement = $db->prepare('INSERT INTO audit_events (actor_id, action, details) VALUES (?, ?, ?)');
        $statement->execute([$actor, $action, json_encode($details, JSON_THROW_ON_ERROR)]);
    }
}
