<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use OpenAccounts\Infrastructure\DashboardPreferences;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\Migrations;
use PDO;
use PHPUnit\Framework\TestCase;

final class DashboardPreferencesTest extends TestCase
{
    private PDO $db;
    private bool $ownsDatabase = false;

    protected function setUp(): void
    {
        $dsn = getenv('OA_TEST_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set OA_TEST_DSN to a dedicated disposable database.');
        }
        $this->db = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        if (!preg_match('/^oa_test_[a-z0-9_]+$/D', (string) $this->db->query('SELECT DATABASE()')->fetchColumn())) {
            self::fail('Dashboard preferences tests require a dedicated oa_test_ database.');
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn(), 'Use an empty test database.');
        $this->ownsDatabase = true;
        $installer = new Installer($this->db, dirname(__DIR__, 2).'/database/migrations/001_initial.sql', str_repeat('a', 64));
        $installer->install(['token' => str_repeat('a', 64), 'company' => 'Fixture', 'currency' => 'USD', 'email' => 'admin@example.test', 'password' => 'fixture-password-only']);
    }

    protected function tearDown(): void
    {
        if (!$this->ownsDatabase) {
            return;
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            if (!is_string($table) || !preg_match('/^[a-z_]+$/D', $table)) {
                self::fail('Unexpected test table name.');
            }
            $this->db->exec('DROP TABLE `'.$table.'`');
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    public function testMigrationStorageIsolationAndIncompleteDetection(): void
    {
        $root = dirname(__DIR__, 2);
        $installer = new Installer($this->db, $root.'/database/migrations/001_initial.sql', str_repeat('a', 64));
        self::assertSame(21, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        RoleSchema::legacy($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 14 WHERE id = 1');
        self::assertTrue($installer->installed());
        Migrations::run($this->db, $root.'/database');
        self::assertTrue($installer->installed());
        self::assertSame(21, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());

        $this->db->exec("INSERT INTO users (name, email, password_hash, role) VALUES ('Second', 'second@example.test', 'unused', 'reader')");
        $second = (int) $this->db->lastInsertId();
        $service = new DashboardPreferences($this->db);
        $firstWidgets = [
            ['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'period_income']]],
            ['type' => 'spotlight', 'filters' => ['fund_id' => 3]],
            ['type' => 'spotlight', 'filters' => ['account_id' => 12]],
            ['type' => 'recent_activity', 'filters' => ['account_id' => 12, 'limit' => 10]],
        ];
        $service->save(1, $firstWidgets);
        $service->save($second, []);
        self::assertSame($firstWidgets, $service->load(1));
        self::assertSame([], $service->load($second));
        $service->save(1, [['type' => 'categories', 'filters' => ['direction' => 'expense', 'fund_id' => 3]]]);
        self::assertSame([['type' => 'categories', 'filters' => ['direction' => 'expense', 'fund_id' => 3]]], $service->load(1));
        $service->reset(1);
        self::assertNull($service->load(1));
        self::assertSame([], $service->load($second));
        $this->db->exec('DELETE FROM users WHERE id = '.$second);
        self::assertNull($service->load($second));

        $this->db->exec('UPDATE installation SET schema_version = 14 WHERE id = 1');
        try {
            $installer->installed();
            self::fail('An unrecorded migration was accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('dashboard preferences migration is incomplete', $e->getMessage());
        }
        $this->db->exec('UPDATE installation SET schema_version = 21 WHERE id = 1');
        $this->db->exec('DROP TABLE user_dashboard_preferences');
        $this->expectExceptionMessage('dashboard preferences migration is incomplete');
        $installer->installed();
    }
}
