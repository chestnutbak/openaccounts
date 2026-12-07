<?php

declare(strict_types=1);

namespace OpenAccounts\Updates;

use ZipArchive;

final class ReleaseArchives
{
    private const MAX_ENTRIES = 20000;
    private const MAX_UNCOMPRESSED = 500_000_000;

    /**
     * Verify the release's source and dependency checksums, then extract into
     * a new private staging directory. Never extract into the live application.
     */
    public static function stage(string $source, string $dependencies, string $checksums, string $target): void
    {
        if (!class_exists(ZipArchive::class)) {
            throw new \RuntimeException('Release staging requires the PHP zip extension.');
        }
        $expected = self::checksums($checksums);
        foreach (['source.zip' => $source, 'release-dependencies.zip' => $dependencies] as $name => $path) {
            $actual = hash_file('sha256', $path);
            if ($actual === false || !hash_equals($expected[$name], $actual)) {
                throw new \RuntimeException('Release checksum verification failed for '.$name.'.');
            }
        }
        if (file_exists($target) || !mkdir($target, 0700)) {
            throw new \RuntimeException('Release staging directory must not already exist.');
        }
        $seen = [];
        $total = 0;
        $count = 0;
        self::extract($source, $target, true, $seen, $total, $count);
        self::extract($dependencies, $target, false, $seen, $total, $count);
        foreach (['public/index.php', 'database/schema-version', 'composer.lock', 'vendor/autoload.php', 'VERSION'] as $required) {
            if (!is_file($target.'/'.$required)) {
                throw new \RuntimeException('Release is missing required file: '.$required);
            }
        }
        Migrations::target($target.'/database');
    }

    /** @return array{'source.zip': string, 'release-dependencies.zip': string} */
    private static function checksums(string $path): array
    {
        $data = file_get_contents($path);
        if ($data === false || strlen($data) > 4096) {
            throw new \RuntimeException('Cannot read release checksums.');
        }
        $values = [];
        foreach (preg_split('/\r?\n/', trim($data)) ?: [] as $line) {
            if (!preg_match('/^([a-f0-9]{64}) [ *](source\.zip|release-dependencies\.zip)$/D', $line, $match) || isset($values[$match[2]])) {
                throw new \RuntimeException('Invalid or duplicate release checksum.');
            }
            $values[$match[2]] = $match[1];
        }
        if (!isset($values['source.zip'], $values['release-dependencies.zip'])) {
            throw new \RuntimeException('Release checksums must cover source and dependencies.');
        }
        return ['source.zip' => $values['source.zip'], 'release-dependencies.zip' => $values['release-dependencies.zip']];
    }

    /** @param array<string, bool> $seen */
    private static function extract(string $archive, string $target, bool $source, array &$seen, int &$total, int &$count): void
    {
        $zip = new ZipArchive();
        if ($zip->open($archive, ZipArchive::CHECKCONS) !== true) {
            throw new \RuntimeException('Cannot open release archive.');
        }
        try {
            $prefix = null;
            for ($i = 0; $i < $zip->numFiles; ++$i) {
                if (++$count > self::MAX_ENTRIES) {
                    throw new \RuntimeException('Release contains too many archive entries.');
                }
                $stat = $zip->statIndex($i);
                if ($stat === false || $stat['size'] < 0) {
                    throw new \RuntimeException('Release archive entry is invalid.');
                }
                $name = $stat['name'];
                if ($source) {
                    $parts = explode('/', $name, 2);
                    if (count($parts) !== 2 || !preg_match('/^[A-Za-z0-9_-]+$/D', $parts[0]) || ($prefix !== null && $parts[0] !== $prefix)) {
                        throw new \RuntimeException('Source archive must have exactly one top-level directory.');
                    }
                    $prefix = $parts[0];
                    $name = $parts[1];
                    if ($name === '') {
                        continue;
                    }
                    if (preg_match('#^(?:vendor|storage|dist|\.git)(?:/|$)#i', $name) || strtolower($name) === 'config/local.php') {
                        throw new \RuntimeException('Source archive contains a protected path.');
                    }
                } elseif (!str_starts_with($name, 'vendor/')) {
                    throw new \RuntimeException('Dependency archive may contain only the vendor directory.');
                }
                self::validateName($name);
                $type = 0;
                $attributes = 0;
                if (!$zip->getExternalAttributesIndex($i, $type, $attributes)) {
                    throw new \RuntimeException('Cannot inspect release archive attributes.');
                }
                if ($type === ZipArchive::OPSYS_UNIX && (($attributes >> 16) & 0170000) === 0120000) {
                    throw new \RuntimeException('Release archives must not contain symbolic links.');
                }
                $directory = str_ends_with($name, '/');
                $key = strtolower(rtrim($name, '/'));
                if (isset($seen[$key])) {
                    throw new \RuntimeException('Release archives contain duplicate or case-colliding paths.');
                }
                $seen[$key] = true;
                $total += $stat['size'];
                if ($total > self::MAX_UNCOMPRESSED) {
                    throw new \RuntimeException('Release archive exceeds the extraction size limit.');
                }
                $destination = $target.'/'.rtrim($name, '/');
                if ($directory) {
                    if (!is_dir($destination) && !mkdir($destination, 0700, true)) {
                        throw new \RuntimeException('Cannot create a release staging directory.');
                    }
                    continue;
                }
                if (!is_dir(dirname($destination)) && !mkdir(dirname($destination), 0700, true)) {
                    throw new \RuntimeException('Cannot create a release staging directory.');
                }
                $input = $zip->getStream($stat['name']);
                $output = fopen($destination, 'xb');
                if ($input === false || $output === false) {
                    if (is_resource($input)) {
                        fclose($input);
                    }
                    if (is_resource($output)) {
                        fclose($output);
                    }
                    throw new \RuntimeException('Cannot extract a release file.');
                }
                try {
                    if (stream_copy_to_stream($input, $output, $stat['size'] + 1) !== $stat['size']) {
                        throw new \RuntimeException('Release file was truncated or exceeded its declared size.');
                    }
                } finally {
                    fclose($input);
                    fclose($output);
                }
            }
        } finally {
            $zip->close();
        }
    }

    private static function validateName(string $name): void
    {
        if (!preg_match('#^[A-Za-z0-9._@+\\[\\]/-]+$#D', $name) || str_starts_with($name, '/') || str_contains($name, '//')) {
            throw new \RuntimeException('Release archive contains an unsafe path.');
        }
        foreach (explode('/', rtrim($name, '/')) as $part) {
            if ($part === '' || $part === '.' || $part === '..' || str_ends_with($part, '.') || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i', $part)) {
                throw new \RuntimeException('Release archive contains an unsafe path component.');
            }
        }
    }
}
