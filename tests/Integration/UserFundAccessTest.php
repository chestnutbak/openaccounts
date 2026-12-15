<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\ExpenseReceipts;
use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Http\Application;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Infrastructure\FundAssignments;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\Migrations;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class UserFundAccessTest extends TestCase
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
            self::fail('User fund access tests require a dedicated oa_test_ database.');
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn(), 'Use an empty test database.');
        $this->ownsDatabase = true;
        $this->installer()->install(['token' => str_repeat('a', 64), 'company' => 'Fixture', 'currency' => 'USD', 'email' => 'admin@example.test', 'password' => 'fixture-password-only']);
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

    public function testUpgradeAndAssignmentConstraints(): void
    {
        self::assertSame(20, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM user_fund_access')->fetchColumn());
        $this->db->exec('DROP TABLE user_fund_access');
        RoleSchema::legacy($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 15 WHERE id = 1');
        self::assertTrue($this->installer()->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertTrue($this->installer()->installed());
        $this->db->exec('INSERT INTO user_fund_access (user_id, fund_id) VALUES (1, 1)');
        self::assertSame(0, (int) $this->db->query('SELECT can_create_expense FROM user_fund_access WHERE user_id = 1 AND fund_id = 1')->fetchColumn());
        try {
            $this->db->exec('INSERT INTO user_fund_access (user_id, fund_id) VALUES (1, 1)');
            self::fail('Duplicate assignment was accepted.');
        } catch (PDOException $e) {
            self::assertSame('23000', $e->getCode());
        }
        try {
            $this->db->exec('INSERT INTO user_fund_access (user_id, fund_id) VALUES (999999, 1)');
            self::fail('Missing user was accepted.');
        } catch (PDOException $e) {
            self::assertSame('23000', $e->getCode());
        }
        $this->db->exec('UPDATE installation SET schema_version = 15 WHERE id = 1');
        $this->expectExceptionMessage('user fund access migration is incomplete');
        $this->installer()->installed();
    }

    public function testFundLeadCannotBeCreatedThroughLedger(): void
    {
        foreach (['fund_lead', 'board_viewer'] as $role) {
            try {
                (new Ledger($this->db))->addUser(1, 'New user', 'new@example.test', 'fixture-password-only', $role);
                self::fail('An inactive role was accepted.');
            } catch (AccountingError) {
                self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM users')->fetchColumn());
            }
        }
    }

    public function testStagedAssignmentsRemainInactiveAndRequireCurrentAdmin(): void
    {
        $ledger = new Ledger($this->db);
        $reader = $ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-password-only', 'reader');
        $bank = $ledger->addMoneyAccount(1, 'Bank', bin2hex(random_bytes(32)));
        $fund = $ledger->addFund(1, 'Designated', bin2hex(random_bytes(32)), $bank);
        $general = (int) $this->db->query('SELECT id FROM funds WHERE is_default = 1 AND account_id = '.$bank)->fetchColumn();
        $assignments = new FundAssignments($this->db);
        foreach ([[$reader, $reader, [$fund]], [1, $reader, [$general]], [1, $reader, [999999]], [1, 999999, [$fund]]] as [$actor, $target, $ids]) {
            try {
                $assignments->replace($actor, $target, $ids);
                self::fail('Invalid assignment was accepted.');
            } catch (AccountingError) {
                self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM user_fund_access')->fetchColumn());
            }
        }
        $assignments->replace(1, $reader, [$fund]);
        $row = $this->db->query('SELECT fund_id, can_create_expense FROM user_fund_access WHERE user_id = '.$reader)->fetch();
        self::assertSame($fund, (int) $row['fund_id']);
        self::assertSame(0, (int) $row['can_create_expense']);
        self::assertSame('reader', $this->db->query('SELECT role FROM users WHERE id = '.$reader)->fetchColumn());
        try {
            $assignments->replace(1, $reader, [$fund, $general]);
            self::fail('General Fund assignment was accepted.');
        } catch (AccountingError) {
            self::assertSame($fund, (int) $this->db->query('SELECT fund_id FROM user_fund_access WHERE user_id = '.$reader)->fetchColumn());
        }
        $this->db->exec('UPDATE user_fund_access SET can_create_expense = 1 WHERE user_id = '.$reader);
        $assignments->replace(1, $reader, [$fund]);
        self::assertSame(0, (int) $this->db->query('SELECT can_create_expense FROM user_fund_access WHERE user_id = '.$reader)->fetchColumn());
        $assignments->replace(1, $reader, []);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM user_fund_access')->fetchColumn());
        self::assertSame(3, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'user.fund_assignments'")->fetchColumn());
    }

    public function testStagingUsesCurrentRoleInsideExistingSnapshot(): void
    {
        $ledger = new Ledger($this->db);
        $admin = $ledger->addUser(1, 'Second admin', 'admin2@example.test', 'fixture-password-only', 'admin');
        $bank = $ledger->addMoneyAccount(1, 'Bank', bin2hex(random_bytes(32)));
        $fund = $ledger->addFund(1, 'Designated', bin2hex(random_bytes(32)), $bank);
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try {
            self::assertSame('admin', $this->db->query('SELECT role FROM users WHERE id = '.$admin)->fetchColumn());
            $other = Database::connect(getenv('OA_TEST_DSN'), getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
            (new Ledger($other))->changeUserRole(1, $admin, 'reader');
            try {
                (new FundAssignments($this->db))->replace($admin, $admin, [$fund]);
                self::fail('Demoted administrator staged assignments.');
            } catch (AccountingError) {
                self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM user_fund_access')->fetchColumn());
            }
        } finally {
            $this->db->rollBack();
        }
    }

    public function testStagingRouteRejectsNonAdminCsrfAndForgedGrants(): void
    {
        $ledger = new Ledger($this->db);
        $reader = $ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-password-only', 'reader');
        $bank = $ledger->addMoneyAccount(1, 'Bank', bin2hex(random_bytes(32)));
        $fund = $ledger->addFund(1, 'Designated', bin2hex(random_bytes(32)), $bank);
        $config = new Config([
            'dsn' => getenv('OA_TEST_DSN'), 'db_user' => getenv('OA_TEST_USER') ?: 'root',
            'db_password' => getenv('OA_TEST_PASSWORD') ?: '', 'setup_token' => str_repeat('a', 64),
            'storage' => dirname(__DIR__, 2).'/storage/test', 'base_path' => '', 'production' => false,
            'rewrite' => true, 'updates_enabled' => false,
        ], dirname(__DIR__, 2));
        $app = new Application($this->db, $config);
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('POST', 'http://localhost/users');
        $get = $factory->createServerRequest('GET', 'http://localhost/users');
        $_SESSION = ['csrf' => str_repeat('b', 64), 'user' => $reader];
        $input = ['csrf' => $_SESSION['csrf'], 'action' => 'stage_funds', 'id' => (string) $reader, 'funds' => [(string) $fund], 'complete' => '1'];
        self::assertSame(403, $app->handle($request->withParsedBody($input), new Response())->getStatusCode());
        self::assertSame(403, $app->handle($get, new Response())->getStatusCode());
        $_SESSION['user'] = 1;
        foreach ([
            array_replace($input, ['csrf' => 'wrong']),
            array_replace($input, ['can_create_expense' => '1']),
            array_replace($input, ['complete' => '']),
            array_replace($input, ['funds' => [(string) $fund, (string) $fund]]),
        ] as $invalid) {
            self::assertSame(400, $app->handle($request->withParsedBody($invalid), new Response())->getStatusCode());
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM user_fund_access')->fetchColumn());
        self::assertSame(303, $app->handle($request->withParsedBody($input), new Response())->getStatusCode());
        self::assertSame(0, (int) $this->db->query('SELECT can_create_expense FROM user_fund_access')->fetchColumn());
        $page = $app->handle($get, new Response());
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('name="funds[]" value="'.$fund.'" checked', (string) $page->getBody());
    }

    public function testRoleChangesRequireAdminAndKeepAnAdministrator(): void
    {
        $ledger = new Ledger($this->db);
        $reader = $ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-password-only', 'reader');
        foreach ([
            [$reader, $reader, 'admin'],
            [1, $reader, 'fund_lead'],
            [1, 999999, 'admin'],
            [1, 1, 'reader'],
        ] as [$actor, $target, $role]) {
            try {
                $ledger->changeUserRole($actor, $target, $role);
                self::fail('Unauthorized or invalid role change was accepted.');
            } catch (AccountingError) {
                self::assertSame('admin', $this->db->query('SELECT role FROM users WHERE id = 1')->fetchColumn());
                self::assertSame('reader', $this->db->query('SELECT role FROM users WHERE id = '.$reader)->fetchColumn());
            }
        }
        $ledger->changeUserRole(1, $reader, 'admin');
        $ledger->changeUserRole(1, 1, 'reader');
        self::assertSame('reader', $this->db->query('SELECT role FROM users WHERE id = 1')->fetchColumn());
        self::assertSame('admin', $this->db->query('SELECT role FROM users WHERE id = '.$reader)->fetchColumn());
        self::assertSame(2, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'user.role_changed'")->fetchColumn());
        try {
            $ledger->changeUserRole(1, $reader, 'reader');
            self::fail('Demoted administrator changed a role.');
        } catch (AccountingError) {
            self::assertSame('admin', $this->db->query('SELECT role FROM users WHERE id = '.$reader)->fetchColumn());
        }
    }

    public function testLedgerMutationUsesCurrentRoleInsideExistingSnapshot(): void
    {
        $ledger = new Ledger($this->db);
        $accountant = $ledger->addUser(1, 'Accountant', 'accountant@example.test', 'fixture-password-only', 'accountant');
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try {
            self::assertSame('accountant', $this->db->query('SELECT role FROM users WHERE id = '.$accountant)->fetchColumn());
            $other = Database::connect(getenv('OA_TEST_DSN'), getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
            (new Ledger($other))->changeUserRole(1, $accountant, 'reader');
            try {
                $ledger->saveRate($accountant, 'EUR', '2026-01-01', '1');
                self::fail('A stale transaction snapshot authorized a demoted accountant.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('permission', $e->getMessage());
                self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM exchange_rates WHERE currency = 'EUR'")->fetchColumn());
            }
            try {
                (new ExpenseReceipts($this->db))->remove($accountant, 1, 1);
                self::fail('A stale transaction snapshot authorized receipt removal.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('permission', $e->getMessage());
            }
        } finally {
            $this->db->rollBack();
        }
    }

    public function testCategoryChangeUsesCurrentAdministratorRoleInsideSnapshot(): void
    {
        $ledger = new Ledger($this->db);
        $admin = $ledger->addUser(1, 'Second admin', 'admin2@example.test', 'fixture-password-only', 'admin');
        $category = (int) $this->db->query("SELECT id FROM accounts WHERE category = 'expense' AND is_group = 0 LIMIT 1")->fetchColumn();
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try {
            self::assertSame('admin', $this->db->query('SELECT role FROM users WHERE id = '.$admin)->fetchColumn());
            $other = Database::connect(getenv('OA_TEST_DSN'), getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
            (new Ledger($other))->changeUserRole(1, $admin, 'accountant');
            try {
                $ledger->editAccount($admin, $category, 'Unauthorized category change', true);
                self::fail('A stale transaction snapshot authorized a category change.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('administrators', $e->getMessage());
            }
        } finally {
            $this->db->rollBack();
        }
    }

    public function testUserRoleChangeRouteChecksCsrfAndPermissions(): void
    {
        $ledger = new Ledger($this->db);
        $reader = $ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-password-only', 'reader');
        $accountant = $ledger->addUser(1, 'Accountant', 'accountant@example.test', 'fixture-password-only', 'accountant');
        $config = new Config([
            'dsn' => getenv('OA_TEST_DSN'), 'db_user' => getenv('OA_TEST_USER') ?: 'root',
            'db_password' => getenv('OA_TEST_PASSWORD') ?: '', 'setup_token' => str_repeat('a', 64),
            'storage' => dirname(__DIR__, 2).'/storage/test', 'base_path' => '', 'production' => false,
            'rewrite' => true, 'updates_enabled' => false,
        ], dirname(__DIR__, 2));
        $app = new Application($this->db, $config);
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('POST', 'http://localhost/users');
        $_SESSION = ['csrf' => str_repeat('b', 64), 'user' => $reader];
        $input = ['csrf' => $_SESSION['csrf'], 'action' => 'change_role', 'id' => (string) $reader, 'role' => 'admin'];
        foreach ([$reader, $accountant] as $user) {
            $_SESSION['user'] = $user;
            self::assertSame(403, $app->handle($request->withParsedBody($input), new Response())->getStatusCode());
        }
        $_SESSION['user'] = 1;
        self::assertSame(400, $app->handle($request->withParsedBody(array_replace($input, ['csrf' => 'wrong'])), new Response())->getStatusCode());
        self::assertSame(400, $app->handle($request->withParsedBody(array_replace($input, ['role' => 'fund_lead'])), new Response())->getStatusCode());
        self::assertSame(303, $app->handle($request->withParsedBody($input), new Response())->getStatusCode());
        $_SESSION['user'] = $reader;
        self::assertSame(200, $app->handle($factory->createServerRequest('GET', 'http://localhost/users'), new Response())->getStatusCode());
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'user.role_changed'")->fetchColumn());
    }

    public function testMissingMigrationIsDetected(): void
    {
        $this->db->exec('DROP TABLE user_fund_access');
        $this->expectExceptionMessage('user fund access migration is incomplete');
        $this->installer()->installed();
    }

    private function installer(): Installer
    {
        return new Installer($this->db, dirname(__DIR__, 2).'/database/migrations/001_initial.sql', str_repeat('a', 64));
    }
}
