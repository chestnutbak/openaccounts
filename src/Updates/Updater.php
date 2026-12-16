<?php

declare(strict_types=1);

namespace OpenAccounts\Updates;

use OpenAccounts\Infrastructure\Database;
use PDO;

final class Updater
{
    private const PATHS = [
        'src', 'templates', 'translations', 'database', 'vendor', 'bin', 'docs',
        'public/index.php', 'public/router.php', 'public/style.css',
        'config/local.example.php', 'composer.json', 'composer.lock', 'README.md', 'LICENSE', 'VERSION',
    ];

    /**
     * The request must already hold the shared maintenance lock and release
     * its session lock before entering this method.
     *
     * @param resource $lock
     */
    public static function downloadAndInstall(PDO $source, PDO $restore, string $root, string $storage, string $documentRoot, string $tag, string $token, int $actor, $lock): void
    {
        self::validateDeployment($root, $storage, $documentRoot, $tag);
        $updates = $storage.'/updates';
        if (!is_dir($updates) && !mkdir($updates, 0700)) {
            throw new \RuntimeException('Cannot create private update workspace.');
        }
        $workspace = $updates.'/'.bin2hex(random_bytes(16));
        if (!mkdir($workspace, 0700) || !mkdir($workspace.'/downloads', 0700)) {
            throw new \RuntimeException('Cannot create private update workspace.');
        }
        (new GitHubRelease($token))->download($tag, $workspace.'/downloads');
        ReleaseArchives::stage($workspace.'/downloads/source.zip', $workspace.'/downloads/release-dependencies.zip', $workspace.'/downloads/SHA256SUMS', $workspace.'/stage');
        self::installPrepared($source, $restore, $root, $storage, $documentRoot, $tag, $workspace.'/stage', $actor, $lock);
    }

    /**
     * @param resource $lock
     */
    public static function installPrepared(PDO $source, PDO $restore, string $root, string $storage, string $documentRoot, string $tag, string $stage, int $actor, $lock): void
    {
        self::validateDeployment($root, $storage, $documentRoot, $tag);
        $resolvedStage = realpath($stage);
        $resolvedStorage = realpath($storage);
        $relative = $resolvedStage !== false && $resolvedStorage !== false && str_starts_with($resolvedStage, $resolvedStorage.DIRECTORY_SEPARATOR)
            ? substr($resolvedStage, strlen($resolvedStorage) + 1) : '';
        if (!preg_match('#^updates[\\\\/][a-f0-9]{32}[\\\\/]stage$#D', $relative)) {
            throw new \RuntimeException('Release staging must be inside private update storage.');
        }
        foreach (self::PATHS as $path) {
            if (!file_exists($stage.'/'.$path) || !file_exists($root.'/'.$path) || is_link($stage.'/'.$path) || is_link($root.'/'.$path)) {
                throw new \RuntimeException('Release or installation is missing a supported deployment path: '.$path);
            }
        }
        self::validateLayout($stage);
        self::validatePlatform($root, $stage);
        if (file_put_contents($stage.'/VERSION', $tag."\n") === false) {
            throw new \RuntimeException('Cannot set the staged release version.');
        }
        self::makeReadable($stage);
        if (!flock($lock, LOCK_EX | LOCK_NB)) {
            if (!flock($lock, LOCK_SH)) {
                throw new \RuntimeException('Cannot reacquire the application maintenance lock.');
            }
            throw new \RuntimeException('Another request is active. Retry the update when the application is idle.');
        }
        $marker = $storage.'/maintenance.json';
        $started = false;
        $ownMarker = false;
        $deployment = null;
        try {
            if (file_exists($marker)) {
                throw new \RuntimeException('An earlier update requires administrator recovery.');
            }
            self::validateDeployment($root, $storage, $documentRoot, $tag);
            $statement = $source->prepare('SELECT role FROM users WHERE id = ?');
            $statement->execute([$actor]);
            if ($statement->fetchColumn() !== 'admin') {
                throw new \RuntimeException('Administrator permission is required to install updates.');
            }
            $ownMarker = true;
            self::marker($marker, ['state' => 'backup', 'release' => $tag]);
            $backup = VerifiedBackup::create($source, $restore, $root, $storage, $stage.'/database');
            $deployment = $root.'/.openaccounts-release-'.bin2hex(random_bytes(16));
            if (!mkdir($deployment, 0700)) {
                throw new \RuntimeException('Cannot create private deployment workspace.');
            }
            foreach (self::PATHS as $path) {
                $target = $deployment.'/'.$path;
                $parent = dirname($target);
                if (!is_dir($parent) && !mkdir($parent, 0700, true)) {
                    throw new \RuntimeException('Cannot create private deployment directory.');
                }
                self::copyPath($stage.'/'.$path, $target);
            }
            self::makeReadable($deployment);
            self::marker($marker, ['state' => 'migrating', 'release' => $tag, 'backup' => $backup]);
            $started = true;
            Migrations::run($source, $stage.'/database');
            $rollback = $root.'/.openaccounts-update-'.bin2hex(random_bytes(16));
            if (!mkdir($rollback, 0700)) {
                throw new \RuntimeException('Cannot create private previous-release directory.');
            }
            self::marker($marker, ['state' => 'deploying', 'release' => $tag, 'backup' => $backup, 'previous_files' => $rollback]);
            foreach (self::PATHS as $path) {
                $old = $rollback.'/'.$path;
                if (!is_dir(dirname($old)) && !mkdir(dirname($old), 0700, true)) {
                    throw new \RuntimeException('Cannot prepare previous-release directory.');
                }
                if (!rename($root.'/'.$path, $old) || !rename($deployment.'/'.$path, $root.'/'.$path)) {
                    throw new \RuntimeException('Cannot replace application path: '.$path);
                }
            }
            if (function_exists('opcache_get_status') && opcache_get_status(false) !== false && !opcache_reset()) {
                throw new \RuntimeException('Cannot invalidate PHP opcode cache.');
            }
            Database::audit($source, $actor, 'application.updated', ['release' => $tag]);
            self::removeTree($rollback);
            self::removeTree($deployment);
            self::removeTree(dirname($stage));
            if (!unlink($marker)) {
                throw new \RuntimeException('Cannot end maintenance mode.');
            }
        } catch (\Throwable $e) {
            if ($ownMarker && !$started) {
                if ($deployment !== null && is_dir($deployment)) {
                    self::removeTree($deployment);
                }
                if (is_file($marker) && !unlink($marker)) {
                    throw new \RuntimeException('Update failed and maintenance mode could not be cleared.', 0, $e);
                }
            }
            if ($started) {
                throw new \RuntimeException('Update failed after live changes began. Maintenance remains active; restore the verified backup using the recovery instructions.', 0, $e);
            }
            throw $e;
        }
    }

    private static function copyPath(string $source, string $target): void
    {
        if (is_link($source)) {
            throw new \RuntimeException('Release contains an unsupported symbolic link.');
        }
        if (is_dir($source)) {
            if (!mkdir($target, 0700)) {
                throw new \RuntimeException('Cannot create private deployment directory.');
            }
            $entries = scandir($source);
            if ($entries === false) {
                throw new \RuntimeException('Cannot inspect staged deployment directory.');
            }
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..') {
                    self::copyPath($source.'/'.$entry, $target.'/'.$entry);
                }
            }
            return;
        }
        if (!is_file($source) || !copy($source, $target)) {
            throw new \RuntimeException('Cannot copy staged deployment file.');
        }
    }

    private static function validateDeployment(string $root, string $storage, string $documentRoot, string $tag): void
    {
        $public = realpath($root.'/public');
        $document = realpath($documentRoot);
        $installed = file_get_contents($root.'/VERSION');
        if ($public === false || $document === false || $public !== $document) {
            throw new \RuntimeException('UI updates require the application public directory as the direct document root.');
        }

        if (!is_dir($storage) || !is_writable($storage) || !is_writable($root)) {
            throw new \RuntimeException('Application root and private storage must be writable for updates.');
        }
        if ($installed === false || ReleaseChecker::version(trim($installed)) === null || ReleaseChecker::version($tag) === null || ReleaseChecker::compare($tag, trim($installed)) <= 0) {
            throw new \RuntimeException('A newer dated release and a known installed release version are required.');
        }
    }

    private static function validateLayout(string $stage): void
    {
        $allowed = [
            '' => ['.env.example', '.github', '.gitignore', '.php-cs-fixer.dist.php', 'bin', 'composer.json', 'composer.lock', 'config', 'database', 'docs', 'LICENSE', 'phpstan.neon', 'phpunit.xml', 'public', 'README.md', 'src', 'templates', 'tests', 'translations', 'vendor', 'VERSION'],
            '/public' => ['.htaccess', 'index.php', 'router.php', 'style.css'],
            '/config' => ['local.example.php'],
        ];
        foreach ($allowed as $directory => $names) {
            $entries = scandir($stage.$directory);
            if ($entries === false) {
                throw new \RuntimeException('Cannot inspect release layout.');
            }
            foreach ($entries as $entry) {
                if ($entry !== '.' && $entry !== '..' && !in_array($entry, $names, true)) {
                    throw new \RuntimeException('Release has an unsupported deployment path: '.$directory.'/'.$entry);
                }
            }
        }
    }

    private static function validatePlatform(string $root, string $stage): void
    {
        $currentFile = file_get_contents($root.'/composer.json');
        $candidateFile = file_get_contents($stage.'/composer.json');
        if ($currentFile === false || $candidateFile === false) {
            throw new \RuntimeException('Cannot read release platform requirements.');
        }
        $current = json_decode($currentFile, true, 512, JSON_THROW_ON_ERROR);
        $candidate = json_decode($candidateFile, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($current) || !is_array($candidate) || !isset($current['require']['php'], $candidate['require']['php'])
            || !is_string($current['require']['php']) || !is_string($candidate['require']['php'])
            || $current['require']['php'] !== $candidate['require']['php']) {
            throw new \RuntimeException('Release PHP version requirements changed; use a manual deployment after verifying the host.');
        }
        foreach ($candidate['require'] as $name => $constraint) {
            if (is_string($name) && str_starts_with($name, 'ext-') && !extension_loaded(substr($name, 4))) {
                throw new \RuntimeException('Release requires a missing PHP extension: '.$name);
            }
        }
    }

    /** @param array<string, string> $state */
    private static function marker(string $path, array $state): void
    {
        $contents = json_encode($state, JSON_THROW_ON_ERROR);
        if (file_put_contents($path, $contents, LOCK_EX) !== strlen($contents) || !chmod($path, 0600)) {
            throw new \RuntimeException('Cannot persist update maintenance state.');
        }
    }

    private static function makeReadable(string $root): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isLink() || (!$entry->isDir() && !$entry->isFile()) || !chmod($entry->getPathname(), $entry->isDir() ? 0755 : 0644)) {
                throw new \RuntimeException('Cannot prepare release file permissions.');
            }
        }
    }

    private static function removeTree(string $path): void
    {
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            if ($entry->isLink() || ($entry->isDir() ? !rmdir($entry->getPathname()) : !$entry->isFile() || !unlink($entry->getPathname()))) {
                throw new \RuntimeException('Cannot remove private update workspace.');
            }
        }
        if (!rmdir($path)) {
            throw new \RuntimeException('Cannot remove private update workspace.');
        }
    }
}
