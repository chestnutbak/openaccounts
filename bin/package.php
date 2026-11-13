<?php

declare(strict_types=1);

try {
    if (!class_exists(ZipArchive::class)) {
        throw new RuntimeException('Packaging requires the local PHP zip extension.');
    }
    $root = dirname(__DIR__);
    $composer = getenv('COMPOSER_PHAR');
    if ($composer === false || !is_file($composer)) {
        throw new RuntimeException('Set COMPOSER_PHAR to your local Composer PHAR. Composer is only needed on the build machine.');
    }
    $stage = $root.'/dist/build-'.bin2hex(random_bytes(8));
    if (!mkdir($stage, 0700, true)) {
        throw new RuntimeException('Cannot create staging directory.');
    }
    $copy = static function (string $relative) use ($root, $stage): void {
        $source = $root.'/'.$relative;
        if (is_dir($source)) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source, FilesystemIterator::SKIP_DOTS));
            foreach ($files as $file) {
                if (!$file->isFile() || $file->isLink()) {
                    continue;
                }
                $suffix = substr($file->getPathname(), strlen($root) + 1);
                $target = $stage.'/'.$suffix;
                if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) {
                    throw new RuntimeException('Cannot create package directory.');
                }
                if (!copy($file->getPathname(), $target)) {
                    throw new RuntimeException('Cannot copy package file.');
                }
            }
        } else {
            $target = $stage.'/'.$relative;
            if (!is_dir(dirname($target)) && !mkdir(dirname($target), 0700, true)) {
                throw new RuntimeException('Cannot create package directory.');
            }
            if (!copy($source, $target)) {
                throw new RuntimeException('Cannot copy '.$relative);
            }
        }
    };
    foreach (['composer.json', 'composer.lock', 'LICENSE', 'README.md', 'src', 'templates', 'translations', 'database', 'config/local.example.php', 'docs', 'public', 'bin'] as $path) {
        $copy($path);
    }
    // Development-only entry points are not deployed.
    unlink($stage.'/public/router.php');
    unlink($stage.'/bin/package.php');
    $command = [PHP_BINARY, $composer, 'install', '--no-dev', '--prefer-dist', '--no-interaction', '--optimize-autoloader', '--working-dir='.$stage];
    $process = proc_open($command, [0 => STDIN, 1 => STDOUT, 2 => STDERR], $pipes);
    if (!is_resource($process) || proc_close($process) !== 0) {
        throw new RuntimeException('Production dependency installation failed. Staging files preserved for diagnosis.');
    }
    $zip = new ZipArchive();
    $target = $root.'/dist/openaccounts.zip';
    if ($zip->open($target, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        throw new RuntimeException('Cannot create deployment ZIP.');
    }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS));
    $cleanup = [];
    foreach ($files as $file) {
        if ($file->isFile()) {
            $relative = str_replace('\\', '/', substr($file->getPathname(), strlen($stage) + 1));
            if (!$zip->addFile($file->getPathname(), 'openaccounts/'.$relative)) {
                throw new RuntimeException('Cannot add package file.');
            }
            $cleanup[] = $file->getPathname();
        }
    }
    if (!$zip->close()) {
        throw new RuntimeException('Cannot finalize ZIP.');
    }
    foreach ($cleanup as $file) {
        if (!unlink($file)) {
            throw new RuntimeException('Cannot clean staging file.');
        }
    }
    $directories = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($stage, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($directories as $directory) {
        if ($directory->isDir() && !rmdir($directory->getPathname())) {
            throw new RuntimeException('Cannot clean staging directory.');
        }
    }
    rmdir($stage);
    fwrite(STDOUT, "Created dist/openaccounts.zip (no configuration secrets or development dependencies).\n");
} catch (Throwable $e) {
    fwrite(STDERR, get_class($e).': '.$e->getMessage()."\n");
    exit(1);
}
