<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Updates\ReleaseArchives;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class ReleaseArchivesTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-archives-'.bin2hex(random_bytes(12));
        if (!mkdir($this->directory, 0700)) {
            self::fail('Cannot create archive fixture directory.');
        }
    }

    protected function tearDown(): void
    {
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($files as $file) {
            if ($file->isDir()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($this->directory);
    }

    /** @param array<string, string> $sourceFiles
     * @param array<string, string> $dependencyFiles
     */
    private function archives(array $sourceFiles, array $dependencyFiles): void
    {
        foreach (['source.zip' => $sourceFiles, 'release-dependencies.zip' => $dependencyFiles] as $name => $files) {
            $zip = new ZipArchive();
            if ($zip->open($this->directory.'/'.$name, ZipArchive::CREATE) !== true) {
                self::fail('Cannot create fixture archive.');
            }
            foreach ($files as $path => $content) {
                $zip->addFromString($path, $content);
            }
            $zip->close();
        }
        $sums = hash_file('sha256', $this->directory.'/source.zip').'  source.zip'."\n"
            .hash_file('sha256', $this->directory.'/release-dependencies.zip').'  release-dependencies.zip'."\n";
        file_put_contents($this->directory.'/SHA256SUMS', $sums);
    }

    /** @return array<string, string> */
    private function source(): array
    {
        return [
            'openaccounts-abcdef/public/index.php' => '<?php',
            'openaccounts-abcdef/database/schema-version' => "1\n",
            'openaccounts-abcdef/composer.lock' => '{}',
            'openaccounts-abcdef/VERSION' => 'development',
        ];
    }

    private function stage(): void
    {
        ReleaseArchives::stage($this->directory.'/source.zip', $this->directory.'/release-dependencies.zip', $this->directory.'/SHA256SUMS', $this->directory.'/stage');
    }

    public function testChecksumsAndExtractsSourceAndProductionDependencies(): void
    {
        $this->archives($this->source(), [
            'vendor/autoload.php' => '<?php',
            'vendor/icons/[name].svg.ts' => 'icon',
            'vendor/icons/icons-hero@2x.png' => 'image',
        ]);
        $this->stage();
        self::assertSame('<?php', file_get_contents($this->directory.'/stage/public/index.php'));
        self::assertSame('<?php', file_get_contents($this->directory.'/stage/vendor/autoload.php'));
        self::assertSame('icon', file_get_contents($this->directory.'/stage/vendor/icons/[name].svg.ts'));
    }

    public function testRejectsTamperedArchiveBeforeCreatingStaging(): void
    {
        $this->archives($this->source(), ['vendor/autoload.php' => '<?php']);
        file_put_contents($this->directory.'/source.zip', 'tampered', FILE_APPEND);
        try {
            $this->stage();
            self::fail('Tampered archive was accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('checksum', $e->getMessage());
            self::assertDirectoryDoesNotExist($this->directory.'/stage');
        }
    }

    public function testRejectsTraversal(): void
    {
        $this->archives(['openaccounts-abcdef/../../escape' => 'unsafe'] + $this->source(), ['vendor/autoload.php' => '<?php']);
        try {
            $this->stage();
            self::fail('Traversal was accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unsafe path', $e->getMessage());
            self::assertFileDoesNotExist($this->directory.'/escape');
        }
    }

    public function testRejectsProtectedConfiguration(): void
    {
        $this->archives(['openaccounts-abcdef/config/local.php' => 'unsafe'] + $this->source(), ['vendor/autoload.php' => '<?php']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('protected path');
        $this->stage();
    }

    public function testRejectsSymbolicLinks(): void
    {
        $this->archives($this->source() + ['openaccounts-abcdef/link' => 'public/index.php'], ['vendor/autoload.php' => '<?php']);
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->directory.'/source.zip') === true);
        self::assertTrue($zip->setExternalAttributesName('openaccounts-abcdef/link', ZipArchive::OPSYS_UNIX, 0120777 << 16));
        self::assertTrue($zip->close());
        $sums = hash_file('sha256', $this->directory.'/source.zip').'  source.zip'."\n"
            .hash_file('sha256', $this->directory.'/release-dependencies.zip').'  release-dependencies.zip'."\n";
        file_put_contents($this->directory.'/SHA256SUMS', $sums);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('symbolic links');
        $this->stage();
    }

    public function testRejectsIncompleteRelease(): void
    {
        $source = $this->source();
        unset($source['openaccounts-abcdef/public/index.php']);
        $this->archives($source, ['vendor/autoload.php' => '<?php']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('missing required file');
        $this->stage();
    }

    public function testRejectsCaseCollisionsAcrossReleaseArchives(): void
    {
        $this->archives($this->source(), ['vendor/autoload.php' => '<?php', 'vendor/A.php' => 'a', 'vendor/a.php' => 'b']);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('case-colliding');
        $this->stage();
    }
}
