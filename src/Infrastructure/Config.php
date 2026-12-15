<?php

declare(strict_types=1);

namespace OpenAccounts\Infrastructure;

final class Config
{
    /** @param array<string, mixed> $values */
    public function __construct(public readonly array $values, public readonly string $root)
    {
        foreach (['dsn', 'db_user', 'db_password', 'setup_token', 'storage', 'base_path'] as $key) {
            if (!isset($values[$key]) || !is_string($values[$key])) {
                throw new \RuntimeException('Missing configuration: '.$key);
            }
        }
        if (!isset($values['production'], $values['rewrite']) || !is_bool($values['production']) || !is_bool($values['rewrite'])) {
            throw new \RuntimeException('Configure production and rewrite as booleans.');
        }
        if (isset($values['recovery_notice_enabled']) && !is_bool($values['recovery_notice_enabled'])) {
            throw new \RuntimeException('Configure recovery_notice_enabled as a boolean.');
        }
        if (!preg_match('#^(?:/[A-Za-z0-9_-]+)*$#D', $values['base_path'])) {
            throw new \RuntimeException('Invalid base_path.');
        }
        foreach (['pdo_mysql', 'mbstring', 'intl', 'session'] as $extension) {
            if (!extension_loaded($extension)) {
                throw new \RuntimeException('Required PHP extension is missing: '.$extension);
            }
        }
        $storage = $values['storage'];
        if (!is_dir($storage) && !mkdir($storage, 0700, true)) {
            throw new \RuntimeException('Cannot create private storage.');
        }
        if (!is_writable($storage)) {
            throw new \RuntimeException('Private storage is not writable.');
        }
        $public = realpath($_SERVER['DOCUMENT_ROOT'] ?? '');
        if (PHP_SAPI !== 'cli' && (!$public || self::within($root, $public) || self::within($storage, $public))) {
            throw new \RuntimeException('Application and storage must be outside the public document root.');
        }
    }

    private static function within(string $path, string $parent): bool
    {
        $resolved = realpath($path);
        if ($resolved === false) {
            throw new \RuntimeException('Cannot resolve deployment path.');
        }
        $normalize = static fn (string $value): string => rtrim(str_replace('\\', '/', $value), '/');
        $path = $normalize($resolved);
        $parent = $normalize($parent);
        if (PHP_OS_FAMILY === 'Windows') {
            $path = strtolower($path);
            $parent = strtolower($parent);
        }
        return $path === $parent || str_starts_with($path, $parent.'/');
    }

    public function string(string $key): string
    {
        $value = $this->values[$key] ?? null;
        if (!is_string($value)) {
            throw new \RuntimeException('Invalid configuration key: '.$key);
        }
        return $value;
    }

    public function boolean(string $key): bool
    {
        $value = $this->values[$key] ?? null;
        if (!is_bool($value)) {
            throw new \RuntimeException('Invalid configuration key: '.$key);
        }
        return $value;
    }
}
