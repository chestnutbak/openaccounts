<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\ExpenseReceipts;
use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Http\Application;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\DashboardPreferences;
use OpenAccounts\Infrastructure\DataEntryPreferences;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\Migrations;
use PDO;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\Stream;
use Slim\Psr7\UploadedFile;

final class DataEntryHttpTest extends TestCase
{
    private PDO $db;
    private Ledger $ledger;
    private Application $app;
    private bool $ownsDatabase = false;
    private int $actor;
    private int $other;
    private int $account;
    private int $fund;
    /** @var array<int|string, int> */
    private array $categories;

    protected function setUp(): void
    {
        $dsn = getenv('OA_TEST_DSN');
        if (!$dsn) {
            self::markTestSkipped('Set OA_TEST_DSN to an empty dedicated disposable database.');
        }
        $this->db = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        self::assertMatchesRegularExpression('/^oa_test_[a-z0-9_]+$/D', (string) $this->db->query('SELECT DATABASE()')->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchColumn());
        $this->ownsDatabase = true;
        $root = dirname(__DIR__, 2);
        (new Installer($this->db, $root.'/database/migrations/001_initial.sql', str_repeat('a', 64)))->install([
            'token' => str_repeat('a', 64), 'company' => 'Fixture', 'currency' => 'USD', 'email' => 'admin@example.test',
            'password' => 'fixture-password-only', 'locale' => 'en', 'timezone' => 'UTC', 'fiscal_start' => '01-01',
        ]);
        $this->ledger = new Ledger($this->db);
        $this->actor = $this->ledger->addUser(1, 'Entry one', 'entry1@example.test', 'fixture-password-only', 'data_entry');
        $this->other = $this->ledger->addUser(1, 'Entry two', 'entry2@example.test', 'fixture-password-only', 'data_entry');
        $this->account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->db->prepare('SELECT id FROM funds WHERE account_id = ? AND is_default = 1');
        $fund->execute([$this->account]);
        $this->fund = (int) $fund->fetchColumn();
        $this->categories = array_column($this->ledger->accounts(), 'id', 'code');
        $this->app = new Application($this->db, new Config([
            'dsn' => $dsn, 'db_user' => getenv('OA_TEST_USER') ?: 'root', 'db_password' => getenv('OA_TEST_PASSWORD') ?: '',
            'base_path' => '', 'production' => false, 'rewrite' => true, 'setup_token' => str_repeat('a', 64),
            'storage' => $root.'/storage', 'updates_enabled' => false,
        ], $root));
        $_SESSION = ['user' => $this->actor, 'csrf' => str_repeat('b', 64)];
    }

    protected function tearDown(): void
    {
        if (!$this->ownsDatabase) {
            return;
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach ($this->db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN) as $table) {
            self::assertMatchesRegularExpression('/^[a-z_]+$/D', $table);
            $this->db->exec('DROP TABLE `'.$table.'`');
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    private function upload(string $bytes = "%PDF-1.4\n%%EOF"): UploadedFile
    {
        $resource = fopen('php://memory', 'r+');
        self::assertIsResource($resource);
        $stream = new Stream($resource);
        $stream->write($bytes);
        $stream->rewind();
        return new UploadedFile($stream, 'receipt.pdf', 'application/pdf', strlen($bytes));
    }

    /** @param array<string, mixed>|null $body */
    private function request(string $method, string $path, ?array $body = null, ?UploadedFile $upload = null): ResponseInterface
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost'.$path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        if ($upload !== null) {
            $request = $request->withUploadedFiles(['receipt' => $upload]);
        }
        return $this->app->handle($request, new Response());
    }

    /** @return array<string, string> */
    private function entry(string $kind = 'out'): array
    {
        return ['csrf' => $_SESSION['csrf'], 'kind' => $kind, 'date' => '2026-01-01',
            'description' => 'My private entry', 'amount' => '12', 'account' => (string) $this->account,
            'fund' => (string) $this->fund, 'other' => (string) $this->categories[$kind === 'in' ? '4000' : '5000'],
            'request_key' => bin2hex(random_bytes(32))];
    }

    public function testStrictRouteAllowlistAndCreatorOnlyDataAndReceipts(): void
    {
        $own = $this->ledger->recordMoney($this->actor, 'out', $this->account, $this->categories['5000'], '2026-01-01', 'My private entry', '12', bin2hex(random_bytes(32)), $this->fund);
        $other = $this->ledger->recordMoney($this->other, 'out', $this->account, $this->categories['5000'], '2026-01-02', 'Other secret entry', '99', bin2hex(random_bytes(32)), $this->fund);
        $receipts = new ExpenseReceipts($this->db);
        $ownReceipt = $receipts->add($this->actor, $own, $this->upload(), bin2hex(random_bytes(32)));
        $staffReceipt = $receipts->add(1, $own, $this->upload("%PDF-1.4\nSTAFF-SECRET\n%%EOF"), bin2hex(random_bytes(32)));
        $otherReceipt = $receipts->add($this->other, $other, $this->upload("%PDF-1.4\nOTHER-SECRET\n%%EOF"), bin2hex(random_bytes(32)));
        $page = $this->request('GET', '/?period=custom&start=2026-01-01&end=2026-01-31');
        self::assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        $html = (string) $page->getBody();
        self::assertStringContainsString('My private entry', $html);
        self::assertStringNotContainsString('Other secret entry', $html);
        self::assertStringNotContainsString('href="/reports"', $html);
        self::assertStringNotContainsString('name="to_fund"', $html);
        self::assertStringContainsString('data-entry-open="in"', $html);
        self::assertStringContainsString('data-entry-open="out"', $html);
        self::assertStringContainsString('id="entry-record-dialog"', $html);
        self::assertStringContainsString('id="entry-dashboard-dialog"', $html);
        self::assertStringContainsString('data-entry-editor-open', $html);
        self::assertStringContainsString('class="amount-input"', $html);
        self::assertStringContainsString('data-entry-period', $html);
        $otherPeriod = (string) $this->request('GET', '/?period=custom&start=2026-02-01&end=2026-02-28')->getBody();
        self::assertStringNotContainsString('My private entry', $otherPeriod);
        self::assertStringContainsString('type="date"', $html);
        self::assertStringContainsString('type="file" name="receipt"', $html);
        self::assertSame(200, $this->request('GET', '/entry.js')->getStatusCode());
        self::assertSame(200, $this->request('GET', '/entry/new')->getStatusCode());
        self::assertSame(200, $this->request('GET', '/entry/'.$own)->getStatusCode());
        self::assertStringContainsString('PDF · 14 B', (string) $this->request('GET', '/entry/'.$own)->getBody());
        self::assertSame(400, $this->request('GET', '/entry/'.$other)->getStatusCode());
        self::assertSame(200, $this->request('GET', '/entry/receipts/'.$ownReceipt)->getStatusCode());
        $deniedStaff = $this->request('GET', '/entry/receipts/'.$staffReceipt);
        self::assertSame(400, $deniedStaff->getStatusCode());
        self::assertStringNotContainsString('STAFF-SECRET', (string) $deniedStaff->getBody());
        self::assertStringNotContainsString('/entry/receipts/'.$staffReceipt, (string) $this->request('GET', '/entry/'.$own)->getBody());
        $denied = $this->request('GET', '/entry/receipts/'.$otherReceipt);
        self::assertSame(400, $denied->getStatusCode());
        self::assertStringNotContainsString('OTHER-SECRET', (string) $denied->getBody());
        foreach (['/activity', '/reports', '/reports?format=csv', '/money', '/money/import', '/receipts/'.$ownReceipt,
            '/journals/'.$own, '/users', '/home/dashboard', '/audit', '/profile', '/ui.js'] as $path) {
            self::assertSame(403, $this->request('GET', $path)->getStatusCode(), $path);
        }
        self::assertSame(403, $this->request('POST', '/home/dashboard', ['csrf' => $_SESSION['csrf'], 'action' => 'reset'])->getStatusCode());
        self::assertSame(403, $this->request('PUT', '/')->getStatusCode());
        self::assertSame(400, $this->request('POST', '/entry/'.$other, ['csrf' => $_SESSION['csrf'], 'request_key' => bin2hex(random_bytes(32))], $this->upload())->getStatusCode());
        $root = dirname(__DIR__, 2);
        $withoutRewrite = new Application($this->db, new Config([
            'dsn' => getenv('OA_TEST_DSN'), 'db_user' => getenv('OA_TEST_USER') ?: 'root',
            'db_password' => getenv('OA_TEST_PASSWORD') ?: '', 'base_path' => '', 'production' => false,
            'rewrite' => false, 'setup_token' => str_repeat('a', 64), 'storage' => $root.'/storage', 'updates_enabled' => false,
        ], $root));
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/index.php');
        self::assertSame(403, $withoutRewrite->handle($request->withQueryParams(['route' => '/reports', 'format' => 'csv']), new Response())->getStatusCode());
        try {
            $receipts->add($this->actor, $other, $this->upload(), bin2hex(random_bytes(32)));
            self::fail('A receipt was attached to another creator’s journal.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
    }

    public function testPostingIsAtomicRetryableAndLedgerRejectsOtherMutations(): void
    {
        $input = $this->entry();
        $response = $this->request('POST', '/entry', $input, $this->upload());
        self::assertSame(303, $response->getStatusCode(), (string) $response->getBody());
        self::assertSame(303, $this->request('POST', '/entry', $input, $this->upload())->getStatusCode());
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM journals WHERE description = 'My private entry'")->fetchColumn());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM expense_receipts')->fetchColumn());
        self::assertSame(400, $this->request('POST', '/entry', array_replace($input, ['amount' => '13']))->getStatusCode());
        $this->ledger->recordMoney(1, 'in', $this->account, $this->categories['4000'], '9999-12-30', 'Other user future entry', '1', bin2hex(random_bytes(32)), $this->fund);
        $income = array_replace($this->entry('in'), ['description' => 'My income']);
        self::assertSame(303, $this->request('POST', '/entry', $income)->getStatusCode());
        $invalid = array_replace($this->entry('in'), ['description' => 'Invalid upload']);
        self::assertSame(400, $this->request('POST', '/entry', $invalid, $this->upload('not a receipt'))->getStatusCode());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM journals WHERE description = 'Invalid upload'")->fetchColumn());
        self::assertSame(400, $this->request('POST', '/entry', array_replace($input, ['csrf' => 'wrong']))->getStatusCode());
        self::assertSame(400, $this->request('POST', '/entry', array_replace($input, ['kind' => 'transfer']))->getStatusCode());
        foreach (['transfer', 'opening'] as $kind) {
            try {
                $this->ledger->recordMoney($this->actor, $kind, $this->account, $this->categories['5000'], '2026-01-01', 'Denied', '1', bin2hex(random_bytes(32)), $this->fund);
                self::fail('A restricted mutation was accepted.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('permission', $e->getMessage());
            }
        }
        try {
            $this->ledger->recordMoney($this->actor, 'out', $this->account, $this->categories['5000'], '2026-01-01', 'Denied', '1', bin2hex(random_bytes(32)), $this->fund, $this->fund);
            self::fail('A destination fund was accepted.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
        try {
            $this->ledger->recordMoney($this->actor, 'in', $this->account, $this->categories['4100'], '2026-01-01', 'Denied', '1', bin2hex(random_bytes(32)), $this->fund);
            self::fail('A system FX category was accepted.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('category', $e->getMessage());
        }
        try {
            $this->ledger->post($this->actor, 1);
            self::fail('A data-entry user posted a journal directly.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
    }

    public function testPreviouslyCreatedDraftEditedByAnotherUserIsNotExposed(): void
    {
        $this->ledger->changeUserRole(1, $this->actor, 'accountant');
        $lines = [
            ['account' => $this->account, 'side' => 'debit', 'currency' => 'USD', 'amount' => '1', 'rate' => '1'],
            ['account' => $this->categories['4000'], 'side' => 'credit', 'currency' => 'USD', 'amount' => '1', 'rate' => '1'],
        ];
        $draft = $this->ledger->draft($this->actor, '2026-01-01', 'Original draft', $lines, bin2hex(random_bytes(32)));
        $this->ledger->draft(1, '2026-01-01', 'Another user secret', $lines, bin2hex(random_bytes(32)), $draft, true);
        $this->ledger->changeUserRole(1, $this->actor, 'data_entry');
        $home = $this->request('GET', '/');
        self::assertSame(200, $home->getStatusCode());
        self::assertStringNotContainsString('Another user secret', (string) $home->getBody());
        self::assertSame(400, $this->request('GET', '/entry/'.$draft)->getStatusCode());
        try {
            (new ExpenseReceipts($this->db))->add($this->actor, $draft, $this->upload(), bin2hex(random_bytes(32)));
            self::fail('A receipt was attached to a non-entry journal.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
    }

    public function testDemotionIsRecheckedInsideExistingSnapshot(): void
    {
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try {
            self::assertSame('data_entry', $this->db->query('SELECT role FROM users WHERE id = '.$this->actor)->fetchColumn());
            $other = Database::connect(getenv('OA_TEST_DSN'), getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
            (new Ledger($other))->changeUserRole(1, $this->actor, 'reader');
            try {
                $this->ledger->recordMoney($this->actor, 'in', $this->account, $this->categories['4000'], '2026-01-01', 'Denied', '1', bin2hex(random_bytes(32)), $this->fund);
                self::fail('A stale snapshot authorized a demoted user.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('permission', $e->getMessage());
            }
        } finally {
            $this->db->rollBack();
        }
    }

    public function testAdministratorCanAssignDataEntryAndFundLead(): void
    {
        $_SESSION['user'] = 1;
        $page = $this->request('GET', '/users');
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('value="data_entry"', (string) $page->getBody());
        $reader = $this->ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-password-only', 'reader');
        $change = ['csrf' => $_SESSION['csrf'], 'action' => 'change_role', 'id' => (string) $reader, 'role' => 'fund_lead'];
        self::assertSame(303, $this->request('POST', '/users', $change)->getStatusCode());
        self::assertSame('fund_lead', $this->db->query('SELECT role FROM users WHERE id = '.$reader)->fetchColumn());
        $change['role'] = 'data_entry';
        self::assertSame(303, $this->request('POST', '/users', $change)->getStatusCode());
        self::assertSame('data_entry', $this->db->query('SELECT role FROM users WHERE id = '.$reader)->fetchColumn());
        $_SESSION['user'] = $reader;
        self::assertSame(403, $this->request('GET', '/reports')->getStatusCode());
        self::assertSame(200, $this->request('GET', '/')->getStatusCode());
    }

    public function testDashboardPreferencesAreScopedValidatedAndResettable(): void
    {
        $this->ledger->recordMoney($this->actor, 'out', $this->account, $this->categories['5000'], '2026-01-01', 'My missing receipt', '12', bin2hex(random_bytes(32)), $this->fund);
        $this->ledger->recordMoney($this->other, 'out', $this->account, $this->categories['5000'], '2026-01-02', 'Other secret', '99', bin2hex(random_bytes(32)), $this->fund);
        $shared = new DashboardPreferences($this->db);
        $shared->save($this->actor, [['type' => 'attention', 'filters' => []]]);
        $save = ['csrf' => $_SESSION['csrf'], 'action' => 'save',
            'order' => ['summary' => '2', 'missing' => '3', 'recent' => '1'],
            'visible' => ['recent' => '1', 'missing' => '1']];
        self::assertSame(200, $this->request('GET', '/entry/dashboard')->getStatusCode());
        $saved = $this->request('POST', '/entry/dashboard?period=custom&start=2026-01-01&end=2026-01-31', $save);
        self::assertSame(303, $saved->getStatusCode());
        self::assertStringContainsString('period=custom', $saved->getHeaderLine('Location'));
        $home = (string) $this->request('GET', '/?period=custom&start=2026-01-01&end=2026-01-31')->getBody();
        self::assertStringContainsString('data-entry-dismiss', $home);
        self::assertStringNotContainsString('<h2>Quick Entry Summary</h2>', $home);
        self::assertStringContainsString('My missing receipt', $home);
        self::assertStringNotContainsString('Other secret', $home);
        self::assertLessThan(strpos($home, 'Needs Attention: Missing Receipts'), strpos($home, 'My Recent Activity'));
        self::assertSame([['type' => 'attention', 'filters' => []]], $shared->load($this->actor));
        $_SESSION['user'] = $this->other;
        self::assertStringContainsString('<h2>Quick Entry Summary</h2>', (string) $this->request('GET', '/')->getBody());
        $_SESSION['user'] = $this->actor;
        foreach ([
            $save + ['user_id' => (string) $this->other],
            $save + ['filters' => ['fund_id' => '1']],
            array_replace($save, ['order' => ['summary' => '1', 'missing' => '1', 'recent' => '3']]),
            array_replace($save, ['order' => ['summary' => '1', 'missing' => '2', 'snapshot' => '3']]),
            array_replace($save, ['visible' => ['recent' => '1', 'funds_accounts' => '1']]),
            array_replace($save, ['csrf' => 'wrong']),
        ] as $invalid) {
            self::assertSame(400, $this->request('POST', '/entry/dashboard', $invalid)->getStatusCode());
        }
        self::assertSame(403, $this->request('POST', '/home/dashboard', ['csrf' => $_SESSION['csrf'], 'action' => 'reset'])->getStatusCode());
        self::assertSame(303, $this->request('POST', '/entry/dashboard', ['csrf' => $_SESSION['csrf'], 'action' => 'reset'])->getStatusCode());
        self::assertStringContainsString('<h2>Quick Entry Summary</h2>', (string) $this->request('GET', '/')->getBody());
        self::assertNull((new DataEntryPreferences($this->db))->load($this->actor));
        self::assertSame([['type' => 'attention', 'filters' => []]], $shared->load($this->actor));
    }

    public function testDashboardPreferenceChangeRechecksRoleInsideSnapshot(): void
    {
        $this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->beginTransaction();
        try {
            self::assertSame('data_entry', $this->db->query('SELECT role FROM users WHERE id = '.$this->actor)->fetchColumn());
            $other = Database::connect(getenv('OA_TEST_DSN'), getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
            (new Ledger($other))->changeUserRole(1, $this->actor, 'reader');
            try {
                (new DataEntryPreferences($this->db))->save($this->actor, DataEntryPreferences::defaults());
                self::fail('A stale snapshot authorized a dashboard change.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('permission', $e->getMessage());
            }
        } finally {
            $this->db->rollBack();
        }
    }

    public function testDashboardMigrationReplaysFrom18AndDetectsIncompleteDdl(): void
    {
        $this->db->exec('DROP TABLE equity_classifications, data_entry_dashboard_preferences');
        RoleSchema::withoutScopedRoles($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 18 WHERE id = 1');
        $installer = new Installer($this->db, dirname(__DIR__, 2).'/database/migrations/001_initial.sql', str_repeat('a', 64));
        self::assertTrue($installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame(22, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        self::assertTrue($installer->installed());
        RoleSchema::withoutScopedRoles($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 18 WHERE id = 1');
        $this->expectExceptionMessage('data entry dashboard migration is incomplete');
        $installer->installed();
    }

    public function testUpgradePreservesUsersAndRejectsPartialRoleMigration(): void
    {
        $this->db->exec('DELETE FROM users WHERE role = \'data_entry\'');
        RoleSchema::legacy($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 16 WHERE id = 1');
        $installer = new Installer($this->db, dirname(__DIR__, 2).'/database/migrations/001_initial.sql', str_repeat('a', 64));
        self::assertTrue($installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame('admin', $this->db->query('SELECT role FROM users WHERE id = 1')->fetchColumn());
        $this->ledger->addUser(1, 'New entry', 'new@example.test', 'fixture-password-only', 'data_entry');
        $this->db->exec('UPDATE installation SET schema_version = 16 WHERE id = 1');
        $this->expectExceptionMessage('data entry role migration is incomplete');
        $installer->installed();
    }
}
