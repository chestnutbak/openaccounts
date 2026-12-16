<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Updates\VerifiedBackup;
use PDO;
use PHPUnit\Framework\TestCase;
use ZipArchive;

final class VerifiedBackupTest extends TestCase
{
    private PDO $source;
    private PDO $restore;
    private string $directory;
    private ?string $archive = null;

    protected function setUp(): void
    {
        $dsn = getenv('OA_TEST_DSN');
        $restoreDsn = getenv('OA_TEST_RESTORE_DSN');
        if ($dsn === false || $dsn === '' || $restoreDsn === false || $restoreDsn === '') {
            self::markTestSkipped('Set OA_TEST_DSN and OA_TEST_RESTORE_DSN to separate disposable databases.');
        }
        $this->source = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        $this->restore = Database::connect($restoreDsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        foreach ([$this->source, $this->restore] as $db) {
            if (!preg_match('/^oa_test_[a-z0-9_]+$/D', (string) $db->query('SELECT DATABASE()')->fetchColumn())) {
                self::fail('Backup tests require dedicated oa_test_ databases.');
            }
        }
        if ((int) $this->restore->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn() !== 0) {
            self::fail('The dedicated restore-test database must be empty.');
        }
        $this->source->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['category_merges', 'equity_classifications', 'data_entry_dashboard_preferences', 'cash_flow_classifications', 'user_fund_access', 'user_dashboard_preferences', 'correction_requests', 'expense_receipts', 'money_batches', 'money_conversions', 'journal_account_funds', 'fund_transfers', 'money_drafts', 'journal_funds', 'funds', 'money_accounts', 'invoice_lines', 'invoices', 'audit_events', 'journal_lines', 'journals', 'exchange_rates', 'periods', 'accounts', 'company', 'users', 'installation'] as $table) {
            $this->source->exec('DROP TABLE IF EXISTS '.$table);
        }
        $this->source->exec('SET FOREIGN_KEY_CHECKS = 1');
        $installer = new Installer($this->source, dirname(__DIR__, 2).'/database/migrations/001_initial.sql', str_repeat('a', 64));
        $installer->install(['token' => str_repeat('a', 64), 'company' => 'Backup fixture', 'currency' => 'USD', 'email' => 'admin@example.test', 'password' => 'fixture-password-only', 'locale' => 'en', 'timezone' => 'UTC', 'fiscal_start' => '01-01']);
        $this->directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-backup-'.bin2hex(random_bytes(12));
        if (!mkdir($this->directory, 0700) || !mkdir($this->directory.'/app', 0700) || !mkdir($this->directory.'/app/config', 0700) || !mkdir($this->directory.'/storage', 0700)) {
            self::fail('Cannot create backup fixture directories.');
        }
        file_put_contents($this->directory.'/app/VERSION', '2026-01-01');
        file_put_contents($this->directory.'/app/config/local.php', 'private configuration fixture');
    }

    protected function tearDown(): void
    {
        if (!isset($this->directory)) {
            return;
        }
        if ($this->archive !== null && is_file($this->archive)) {
            unlink($this->archive);
        }
        if (is_dir($this->directory.'/storage/backups')) {
            rmdir($this->directory.'/storage/backups');
        }
        unlink($this->directory.'/app/config/local.php');
        unlink($this->directory.'/app/VERSION');
        rmdir($this->directory.'/app/config');
        rmdir($this->directory.'/app');
        rmdir($this->directory.'/storage');
        rmdir($this->directory);
    }

    public function testBackupRestoresAllTablesAndPreservesPrivateFiles(): void
    {
        $ledger = new Ledger($this->source);
        $account = $ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $expense = (int) $this->source->query("SELECT id FROM accounts WHERE code = '5000'")->fetchColumn();
        $journal = $ledger->recordMoney(1, 'out', $account, $expense, '2026-01-01', 'Fixture expense', '1', bin2hex(random_bytes(32)), 1);
        $image = "\x89PNG\r\n\x1a\n\x00\xff";
        $insert = $this->source->prepare("INSERT INTO expense_receipts (journal_id, media_type, image_data, sha256, request_key, created_by) VALUES (?, 'image/png', ?, ?, ?, 1)");
        $insert->execute([$journal, $image, hash('sha256', $image), bin2hex(random_bytes(32))]);
        $this->archive = VerifiedBackup::create($this->source, $this->restore, $this->directory.'/app', $this->directory.'/storage');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->archive) === true);
        self::assertSame('private configuration fixture', $zip->getFromName('files/config/local.php'));
        self::assertNotFalse($zip->getFromName('database.jsonl'));
        $zip->close();
        self::assertSame('Backup fixture', $this->source->query('SELECT name FROM company')->fetchColumn());
        self::assertSame(0, (int) $this->restore->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn());
        try {
            VerifiedBackup::restore($this->archive, $this->restore);
            self::assertSame($image, $this->restore->query('SELECT image_data FROM expense_receipts')->fetchColumn());
        } finally {
            $this->restore->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($this->restore->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
                if (!is_string($table) || !preg_match('/^[a-z_]+$/D', $table)) {
                    self::fail('Unexpected restore-test table name.');
                }
                $this->restore->exec('DROP TABLE `'.$table.'`');
            }
            $this->restore->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    public function testOccupiedRestoreDatabaseIsNeverModified(): void
    {
        $this->restore->exec('CREATE TABLE backup_test_sentinel (id INT PRIMARY KEY) ENGINE=InnoDB');
        try {
            VerifiedBackup::create($this->source, $this->restore, $this->directory.'/app', $this->directory.'/storage');
            self::fail('Occupied restore database must be rejected.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('must be empty', $e->getMessage());
            self::assertSame(1, (int) $this->restore->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'backup_test_sentinel'")->fetchColumn());
        } finally {
            $this->restore->exec('DROP TABLE backup_test_sentinel');
        }
    }

    public function testRestoreAcceptsLargeValidManifest(): void
    {
        $this->archive = VerifiedBackup::create($this->source, $this->restore, $this->directory.'/app', $this->directory.'/storage');
        $zip = new ZipArchive();
        self::assertTrue($zip->open($this->archive) === true);
        $manifest = json_decode($zip->getFromName('manifest.json'), true, 512, JSON_THROW_ON_ERROR);
        for ($i = 0; $i < 70; ++$i) {
            $name = 'files/'.$i.str_repeat("\u{4E00}", 10000);
            self::assertTrue($zip->addFromString($name, ''));
            $manifest[$name] = hash('sha256', '');
        }
        $json = json_encode($manifest, JSON_THROW_ON_ERROR);
        self::assertGreaterThan(4_000_000, strlen($json));
        self::assertTrue($zip->addFromString('manifest.json', $json));
        self::assertTrue($zip->close());
        try {
            VerifiedBackup::restore($this->archive, $this->restore);
            self::assertSame('Backup fixture', $this->restore->query('SELECT name FROM company')->fetchColumn());
        } finally {
            $this->restore->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($this->restore->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
                if (!is_string($table) || !preg_match('/^[a-z_]+$/D', $table)) {
                    self::fail('Unexpected restore-test table name.');
                }
                $this->restore->exec('DROP TABLE `'.$table.'`');
            }
            $this->restore->exec('SET FOREIGN_KEY_CHECKS = 1');
        }
    }

    public function testCandidateMigrationsRunOnRestoredCopyBeforeProduction(): void
    {
        mkdir($this->directory.'/migration', 0700);
        mkdir($this->directory.'/migration/migrations', 0700);
        file_put_contents($this->directory.'/migration/schema-version', "23\n");
        file_put_contents($this->directory.'/migration/migrations/023_test.php', <<<'PHP'
            <?php
            return static function (PDO $db): void {
                $db->exec('CREATE TABLE migration_test (id INT PRIMARY KEY) ENGINE=InnoDB');
            };
            PHP);
        try {
            $this->archive = VerifiedBackup::create($this->source, $this->restore, $this->directory.'/app', $this->directory.'/storage', $this->directory.'/migration');
            self::assertSame(22, (int) $this->source->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
            self::assertSame(0, (int) $this->restore->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn());
        } finally {
            unlink($this->directory.'/migration/migrations/023_test.php');
            unlink($this->directory.'/migration/schema-version');
            rmdir($this->directory.'/migration/migrations');
            rmdir($this->directory.'/migration');
        }
    }

    public function testInvoiceMigrationIsRehearsedAgainstLegacyBackup(): void
    {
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
        $this->archive = VerifiedBackup::create($this->source, $this->restore, $this->directory.'/app', $this->directory.'/storage', dirname(__DIR__, 2).'/database');
        self::assertSame(1, (int) $this->source->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        self::assertSame(0, (int) $this->source->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('invoices', 'invoice_lines')")->fetchColumn());
        self::assertSame(0, (int) $this->restore->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn());
    }

    public function testSourceCannotAlsoBeTheRestoreDatabase(): void
    {
        $this->expectException(\RuntimeException::class);
        VerifiedBackup::create($this->source, $this->source, $this->directory.'/app', $this->directory.'/storage');
    }

    public function testFailedMigrationRehearsalDoesNotAlterSource(): void
    {
        mkdir($this->directory.'/migration', 0700);
        mkdir($this->directory.'/migration/migrations', 0700);
        file_put_contents($this->directory.'/migration/schema-version', "23\n");
        file_put_contents($this->directory.'/migration/migrations/023_test.php', <<<'PHP'
            <?php
            return static function (PDO $db): void {
                $db->exec('CREATE TABLE migration_test (id INT PRIMARY KEY) ENGINE=InnoDB');
                throw new RuntimeException('Fixture migration failed.');
            };
            PHP);
        try {
            VerifiedBackup::create($this->source, $this->restore, $this->directory.'/app', $this->directory.'/storage', $this->directory.'/migration');
            self::fail('Failed migration rehearsal was accepted.');
        } catch (\RuntimeException $e) {
            self::assertSame('Fixture migration failed.', $e->getMessage());
            self::assertSame(22, (int) $this->source->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
            self::assertSame('Backup fixture', $this->source->query('SELECT name FROM company')->fetchColumn());
            self::assertSame(1, (int) $this->restore->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'migration_test'")->fetchColumn());
        } finally {
            $this->restore->exec('SET FOREIGN_KEY_CHECKS = 0');
            foreach ($this->restore->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
                if (!is_string($table) || !preg_match('/^[a-z_]+$/D', $table)) {
                    self::fail('Unexpected restore-test table name.');
                }
                $this->restore->exec('DROP TABLE `'.$table.'`');
            }
            $this->restore->exec('SET FOREIGN_KEY_CHECKS = 1');
            foreach (glob($this->directory.'/storage/backups/*.zip') ?: [] as $backup) {
                unlink($backup);
            }
            unlink($this->directory.'/migration/migrations/023_test.php');
            unlink($this->directory.'/migration/schema-version');
            rmdir($this->directory.'/migration/migrations');
            rmdir($this->directory.'/migration');
        }
    }
}
