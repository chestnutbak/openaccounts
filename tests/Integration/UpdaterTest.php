<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\ReleaseArchives;
use OpenAccounts\Updates\Updater;
use OpenAccounts\Updates\VerifiedBackup;
use PDO;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class UpdaterTest extends TestCase
{
    private PDO $source;
    private PDO $restore;
    private string $directory;
    private string $root;
    private string $storage;
    private string $stage;
    /** @var resource|null */
    private $lock = null;

    protected function setUp(): void
    {
        $dsn = getenv('OA_TEST_DSN');
        $restoreDsn = getenv('OA_TEST_RESTORE_DSN');
        if (!$dsn || !$restoreDsn) {
            self::markTestSkipped('Two disposable databases are required.');
        }
        $this->source = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        $this->restore = Database::connect($restoreDsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        foreach ([$this->source, $this->restore] as $db) {
            if (!preg_match('/^oa_test_[a-z0-9_]+$/D', (string) $db->query('SELECT DATABASE()')->fetchColumn())) {
                self::fail('Updater tests require dedicated oa_test_ databases.');
            }
        }
        self::assertSame(0, (int) $this->restore->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn());
        $this->dropTables($this->source);
        $installer = new Installer($this->source, dirname(__DIR__, 2).'/database/migrations/001_initial.sql', str_repeat('a', 64));
        $installer->install(['token' => str_repeat('a', 64), 'company' => 'Update fixture', 'currency' => 'USD', 'email' => 'admin@example.test', 'password' => 'fixture-password-only', 'locale' => 'en', 'timezone' => 'UTC', 'fiscal_start' => '01-01']);
        RoleSchema::legacy($this->source);
        $this->source->exec('DROP TABLE user_fund_access, user_dashboard_preferences, correction_requests, expense_receipts, money_batches, money_conversions');
        $this->source->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->source->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->source->exec('DROP TABLE journal_account_funds');
        $this->source->exec('DROP TABLE fund_transfers');
        $this->source->exec('DROP TABLE money_drafts');
        $this->source->exec('DROP TABLE journal_funds');
        $this->source->exec('DROP TABLE funds');
        $this->source->exec('DROP TABLE money_accounts');
        $this->source->exec('DROP TABLE invoice_lines');
        $this->source->exec('DROP TABLE invoices');
        $this->source->exec('ALTER TABLE company DROP COLUMN experience_mode, DROP COLUMN foreign_currency_enabled');
        $this->source->exec('ALTER TABLE company DROP COLUMN sales_enabled');
        $this->source->exec('UPDATE installation SET schema_version = 1 WHERE id = 1');
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-update-test-'.bin2hex(random_bytes(12));
        $this->root = $this->directory.'/app';
        $this->storage = $this->directory.'/storage';
        $workspace = $this->storage.'/updates/'.str_repeat('a', 32);
        $candidate = $this->directory.'/candidate';
        mkdir($this->root, 0700, true);
        mkdir($workspace.'/downloads', 0700, true);
        mkdir($candidate, 0700, true);
        $this->populate($this->root, 'old');
        $this->populate($candidate, 'new');
        file_put_contents($this->root.'/VERSION', "2026-01-01\n");
        file_put_contents($this->root.'/config/local.php', 'private configuration');
        file_put_contents($this->root.'/public/.htaccess', 'custom rewrite rules');
        file_put_contents($candidate.'/database/schema-version', "2\n");
        file_put_contents($candidate.'/database/migrations/002_test.php', <<<'PHP'
            <?php
            return static function (PDO $db): void {
                $db->exec('CREATE TABLE update_fixture (id INT PRIMARY KEY) ENGINE=InnoDB');
            };
            PHP);
        $this->makeArchives($candidate, $workspace.'/downloads');
        $this->stage = $workspace.'/stage';
        ReleaseArchives::stage($workspace.'/downloads/source.zip', $workspace.'/downloads/release-dependencies.zip', $workspace.'/downloads/SHA256SUMS', $this->stage);
        $lock = fopen($this->storage.'/maintenance.lock', 'c');
        self::assertIsResource($lock);
        self::assertTrue(flock($lock, LOCK_SH));
        $this->lock = $lock;
    }

    private function populate(string $root, string $value): void
    {
        foreach (['src', 'templates', 'translations', 'database/migrations', 'vendor', 'bin', 'docs', 'public', 'config'] as $directory) {
            mkdir($root.'/'.$directory, 0700, true);
            if ($directory !== 'public' && $directory !== 'config') {
                file_put_contents($root.'/'.$directory.'/fixture.txt', $value);
            }
        }
        foreach (['public/index.php', 'public/router.php', 'public/style.css', 'config/local.example.php', 'composer.json', 'composer.lock', 'README.md', 'LICENSE', 'VERSION', 'vendor/autoload.php'] as $file) {
            file_put_contents($root.'/'.$file, $value);
        }
        file_put_contents($root.'/composer.json', '{"require":{"php":"~8.3.0","ext-pdo":"*"}}');
        file_put_contents($root.'/database/schema-version', "1\n");
    }

    private function makeArchives(string $candidate, string $downloads): void
    {
        $source = new ZipArchive();
        $vendor = new ZipArchive();
        self::assertTrue($source->open($downloads.'/source.zip', ZipArchive::CREATE) === true);
        self::assertTrue($vendor->open($downloads.'/release-dependencies.zip', ZipArchive::CREATE) === true);
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($candidate, \FilesystemIterator::SKIP_DOTS));
        foreach ($entries as $entry) {
            $path = str_replace('\\', '/', substr($entry->getPathname(), strlen($candidate) + 1));
            self::assertTrue(str_starts_with($path, 'vendor/') ? $vendor->addFile($entry->getPathname(), $path) : $source->addFile($entry->getPathname(), 'fixture/'.$path));
        }
        self::assertTrue($source->close());
        self::assertTrue($vendor->close());
        file_put_contents($downloads.'/SHA256SUMS', hash_file('sha256', $downloads.'/source.zip').'  source.zip'."\n".hash_file('sha256', $downloads.'/release-dependencies.zip').'  release-dependencies.zip'."\n");
    }

    private function dropTables(PDO $db): void
    {
        $db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (!is_string($table) || !preg_match('/^[a-z_]+$/D', $table)) {
                self::fail('Unexpected test table name.');
            }
            $db->exec('DROP TABLE `'.$table.'`');
        }
        $db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function tearDown(): void
    {
        if ($this->lock === null) {
            return;
        }
        flock($this->lock, LOCK_UN);
        fclose($this->lock);
        $this->dropTables($this->restore);
        $this->dropTables($this->source);
        $entries = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($entries as $entry) {
            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }
        rmdir($this->directory);
    }

    public function testSyntheticReleaseIsBackedUpMigratedAndDeployed(): void
    {
        Updater::installPrepared($this->source, $this->restore, $this->root, $this->storage, $this->root.'/public', '2026-01-02', $this->stage, 1, $this->lock);
        self::assertSame('2026-01-02', trim((string) file_get_contents($this->root.'/VERSION')));
        self::assertSame('new', file_get_contents($this->root.'/src/fixture.txt'));
        self::assertSame('new', file_get_contents($this->root.'/public/index.php'));
        self::assertSame('custom rewrite rules', file_get_contents($this->root.'/public/.htaccess'));
        self::assertSame('private configuration', file_get_contents($this->root.'/config/local.php'));
        self::assertSame(2, (int) $this->source->query('SELECT schema_version FROM installation WHERE id=1')->fetchColumn());
        self::assertSame(1, (int) $this->source->query("SELECT COUNT(*) FROM audit_events WHERE action='application.updated'")->fetchColumn());
        self::assertFileDoesNotExist($this->storage.'/maintenance.json');
        $backups = glob($this->storage.'/backups/*.zip');
        self::assertIsArray($backups);
        self::assertCount(1, $backups);
        $process = proc_open([PHP_BINARY, dirname(__DIR__, 2).'/bin/restore.php', '--stdin'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        self::assertIsResource($process);
        fwrite($pipes[0], json_encode([
            'archive' => $backups[0], 'dsn' => getenv('OA_TEST_RESTORE_DSN'),
            'db_user' => getenv('OA_TEST_USER') ?: 'root', 'db_password' => getenv('OA_TEST_PASSWORD') ?: '',
        ], JSON_THROW_ON_ERROR));
        fclose($pipes[0]);
        $stdout = stream_get_contents($pipes[1]);
        $stderr = stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        self::assertSame(0, proc_close($process), (string) $stderr);
        self::assertStringContainsString('Backup verified and restored', (string) $stdout);
        self::assertSame(1, (int) $this->restore->query('SELECT schema_version FROM installation WHERE id=1')->fetchColumn());
        self::assertSame('Update fixture', $this->restore->query('SELECT name FROM company')->fetchColumn());
    }

    public function testAnotherRequestPreventsLiveUpdate(): void
    {
        $other = fopen($this->storage.'/maintenance.lock', 'c');
        self::assertIsResource($other);
        self::assertTrue(flock($other, LOCK_SH));
        try {
            Updater::installPrepared($this->source, $this->restore, $this->root, $this->storage, $this->root.'/public', '2026-01-02', $this->stage, 1, $this->lock);
            self::fail('Update ran while another request held the lock.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Another request is active', $e->getMessage());
            self::assertFileDoesNotExist($this->storage.'/maintenance.json');
            self::assertSame(1, (int) $this->source->query('SELECT schema_version FROM installation WHERE id=1')->fetchColumn());
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
        }
    }

    public function testUnsupportedNewPublicFilesFailBeforeLiveChanges(): void
    {
        file_put_contents($this->stage.'/public/new-script.js', 'script');
        try {
            Updater::installPrepared($this->source, $this->restore, $this->root, $this->storage, $this->root.'/public', '2026-01-02', $this->stage, 1, $this->lock);
            self::fail('Unsupported deployment layout was accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('unsupported deployment path', $e->getMessage());
            self::assertFileDoesNotExist($this->storage.'/maintenance.json');
            self::assertSame(1, (int) $this->source->query('SELECT schema_version FROM installation WHERE id=1')->fetchColumn());
        }
    }

    public function testRevokedAdministratorCannotInstall(): void
    {
        $this->source->exec("UPDATE users SET role='reader' WHERE id=1");
        try {
            Updater::installPrepared($this->source, $this->restore, $this->root, $this->storage, $this->root.'/public', '2026-01-02', $this->stage, 1, $this->lock);
            self::fail('Revoked administrator was allowed to install.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Administrator permission', $e->getMessage());
            self::assertFileDoesNotExist($this->storage.'/maintenance.json');
        }
    }

    public function testExistingMaintenanceMarkerIsNotRemoved(): void
    {
        file_put_contents($this->storage.'/maintenance.json', '{"state":"prior failure"}');
        try {
            Updater::installPrepared($this->source, $this->restore, $this->root, $this->storage, $this->root.'/public', '2026-01-02', $this->stage, 1, $this->lock);
            self::fail('Existing maintenance was ignored.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('earlier update', $e->getMessage());
            self::assertSame('{"state":"prior failure"}', file_get_contents($this->storage.'/maintenance.json'));
        }
    }

    public function testFailedLiveMigrationKeepsMaintenanceAndBackup(): void
    {
        $sourceName = (string) $this->source->query('SELECT DATABASE()')->fetchColumn();
        file_put_contents($this->stage.'/database/migrations/002_test.php', '<?php return static function (PDO $db): void { $db->exec("CREATE TABLE update_fixture (id INT PRIMARY KEY) ENGINE=InnoDB"); if ($db->query("SELECT DATABASE()")->fetchColumn() === '.var_export($sourceName, true).') { throw new RuntimeException("Live migration failed"); } };');
        try {
            Updater::installPrepared($this->source, $this->restore, $this->root, $this->storage, $this->root.'/public', '2026-01-02', $this->stage, 1, $this->lock);
            self::fail('Failed live migration was accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Maintenance remains active', $e->getMessage());
            self::assertFileExists($this->storage.'/maintenance.json');
            self::assertSame('2026-01-01', trim((string) file_get_contents($this->root.'/VERSION')));
            $backups = glob($this->storage.'/backups/*.zip');
            self::assertIsArray($backups);
            self::assertCount(1, $backups);
            VerifiedBackup::restore($backups[0], $this->restore);
            self::assertSame(1, (int) $this->restore->query('SELECT schema_version FROM installation WHERE id=1')->fetchColumn());
        }
    }
}
