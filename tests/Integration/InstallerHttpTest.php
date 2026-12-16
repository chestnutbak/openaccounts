<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use OpenAccounts\Http\Application;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\Database;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class InstallerHttpTest extends TestCase
{
    private PDO $db;
    private string $storage;
    /** @var list<string> */
    private const TABLES = ['category_merges', 'equity_classifications', 'data_entry_dashboard_preferences', 'cash_flow_classifications', 'user_fund_access', 'user_dashboard_preferences', 'correction_requests', 'expense_receipts', 'money_batches', 'money_conversions', 'journal_account_funds', 'fund_transfers', 'money_drafts', 'journal_funds', 'funds', 'money_accounts', 'invoice_lines', 'invoices', 'audit_events', 'journal_lines', 'journals', 'exchange_rates', 'periods', 'accounts', 'company', 'users', 'installation'];

    protected function setUp(): void
    {
        $dsn = getenv('OA_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('Set OA_TEST_DSN to a dedicated disposable database.');
        }
        $this->db = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        if (!preg_match('/^oa_test_[a-z0-9_]+$/D', (string) $this->db->query('SELECT DATABASE()')->fetchColumn())) {
            self::fail('Installer tests require a dedicated oa_test_ database.');
        }
        $this->clearTables();
        $this->storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-install-'.bin2hex(random_bytes(12));
        if (!mkdir($this->storage, 0700)) {
            self::fail('Cannot create installer fixture storage.');
        }
        $_SESSION = ['csrf' => str_repeat('b', 64)];
    }

    private function clearTables(): void
    {
        $tables = $this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
        if (array_diff($tables, self::TABLES) !== []) {
            self::fail('Installer test database contains unexpected tables.');
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (self::TABLES as $table) {
            $this->db->exec('DROP TABLE IF EXISTS `'.$table.'`');
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    protected function tearDown(): void
    {
        if (!isset($this->storage)) {
            return;
        }
        $this->clearTables();
        rmdir($this->storage);
    }

    public function testBrowserInstallerInitializesOnceAndRejectsInvalidRequests(): void
    {
        $root = dirname(__DIR__, 2);
        $config = new Config([
            'dsn' => getenv('OA_TEST_DSN'), 'db_user' => getenv('OA_TEST_USER') ?: 'root',
            'db_password' => getenv('OA_TEST_PASSWORD') ?: '', 'setup_token' => str_repeat('a', 64),
            'storage' => $this->storage, 'base_path' => '', 'production' => false, 'rewrite' => true,
            'updates_enabled' => false,
        ], $root);
        $app = new Application($this->db, $config);
        $factory = new ServerRequestFactory();
        $get = $factory->createServerRequest('GET', 'http://localhost/install');
        $response = $app->handle($get, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('name="token"', (string) $response->getBody());
        self::assertStringContainsString('64-character hexadecimal token', (string) $response->getBody());
        self::assertStringContainsString('12 to 72 bytes', (string) $response->getBody());
        $input = [
            'csrf' => $_SESSION['csrf'], 'token' => str_repeat('a', 64), 'company' => 'Fresh installer',
            'currency' => 'USD', 'email' => 'admin@example.test', 'password' => 'fixture-password-only',
            'locale' => 'en', 'timezone' => 'UTC', 'fiscal_start' => '01-01',
        ];
        $post = $factory->createServerRequest('POST', 'http://localhost/install');
        $invalid = $input;
        $invalid['token'] = str_repeat('c', 64);
        $response = $app->handle($post->withParsedBody($invalid), new Response());
        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('Installation token is invalid', (string) $response->getBody());
        self::assertStringContainsString('href="/install"', (string) $response->getBody());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn());
        $response = $app->handle($post->withParsedBody($input), new Response());
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('Location'));
        $login = $app->handle($factory->createServerRequest('GET', 'http://localhost/login'), new Response());
        self::assertSame(200, $login->getStatusCode());
        self::assertStringContainsString('name="email"', (string) $login->getBody());
        self::assertStringNotContainsString('record-menu', (string) $login->getBody());
        self::assertSame('Fresh installer', $this->db->query('SELECT name FROM company WHERE id=1')->fetchColumn());
        self::assertSame(22, (int) $this->db->query('SELECT schema_version FROM installation WHERE id=1')->fetchColumn());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM users WHERE role = "admin"')->fetchColumn());
        self::assertSame(403, $app->handle($get, new Response())->getStatusCode());
        self::assertSame(403, $app->handle($post->withParsedBody($input), new Response())->getStatusCode());
    }
}
