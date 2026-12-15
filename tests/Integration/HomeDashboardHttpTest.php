<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Http\Application;
use OpenAccounts\Http\DashboardData;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\DashboardPreferences;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class HomeDashboardHttpTest extends TestCase
{
    private PDO $db;
    private bool $ownsDatabase = false;
    private Application $app;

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
        $this->app = new Application($this->db, new Config([
            'dsn' => $dsn, 'db_user' => getenv('OA_TEST_USER') ?: 'root', 'db_password' => getenv('OA_TEST_PASSWORD') ?: '',
            'base_path' => '', 'production' => false, 'rewrite' => true, 'setup_token' => str_repeat('a', 64),
            'storage' => $root.'/storage', 'updates_enabled' => false,
        ], $root));
        $_SESSION = ['user' => 1, 'csrf' => str_repeat('b', 64)];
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

    /** @param array<string, mixed>|null $body */
    private function request(string $method, string $path, ?array $body = null): Response
    {
        $request = (new ServerRequestFactory())->createServerRequest($method, 'http://localhost'.$path);
        if ($body !== null) {
            $request = $request->withParsedBody($body);
        }
        return $this->app->handle($request, new Response());
    }

    public function testReaderCanSaveOrderedCardsResetAndCannotChangeAnotherUser(): void
    {
        $ledger = new Ledger($this->db);
        $account = $ledger->addMoneyAccount(1, 'Fixture account', bin2hex(random_bytes(32)));
        $fund = $ledger->addFund(1, 'Fixture fund', bin2hex(random_bytes(32)), $account);
        $this->db->exec("INSERT INTO users (name, email, password_hash, role) VALUES ('Reader', 'reader@example.test', 'unused', 'reader')");
        $reader = (int) $this->db->lastInsertId();
        $service = new DashboardPreferences($this->db);
        $service->save(1, [['type' => 'attention', 'filters' => []]]);
        $_SESSION['user'] = $reader;
        $body = [
            'csrf' => $_SESSION['csrf'], 'action' => 'save', 'user_id' => '1', 'return_period' => 'year',
            'widgets' => [
                ['type' => 'spotlight', 'visible' => '1', 'target' => 'fund:'.$fund],
                ['type' => 'spotlight', 'visible' => '1', 'target' => 'account:'.$account],
                ['type' => 'snapshot', 'visible' => '1', 'metrics' => ['cash_balance', 'period_income']],
                ['type' => 'attention'],
            ],
        ];
        $response = $this->request('POST', '/home/dashboard', $body);
        self::assertSame(303, $response->getStatusCode());
        self::assertSame('/?period=year', $response->getHeaderLine('Location'));
        self::assertSame([
            ['type' => 'spotlight', 'filters' => ['fund_id' => $fund]],
            ['type' => 'spotlight', 'filters' => ['account_id' => $account]],
            ['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'period_income']]],
        ], $service->load($reader));
        self::assertSame([['type' => 'attention', 'filters' => []]], $service->load(1));
        $page = $this->request('GET', '/');
        self::assertSame(200, $page->getStatusCode(), (string) $page->getBody());
        self::assertStringContainsString('Fixture fund', (string) $page->getBody());
        self::assertStringContainsString('Fixture account', (string) $page->getBody());
        $body['csrf'] = 'bad';
        self::assertSame(400, $this->request('POST', '/home/dashboard', $body)->getStatusCode());
        $body['csrf'] = $_SESSION['csrf'];
        $body['widgets'][0]['target'] = 'fund:999999';
        self::assertSame(400, $this->request('POST', '/home/dashboard', $body)->getStatusCode());
        $body['widgets'] = [];
        self::assertSame(303, $this->request('POST', '/home/dashboard', $body)->getStatusCode());
        self::assertSame([], $service->load($reader));
        self::assertSame(303, $this->request('POST', '/home/dashboard', ['csrf' => $_SESSION['csrf'], 'action' => 'reset'])->getStatusCode());
        self::assertNull($service->load($reader));
        self::assertSame(403, $this->request('POST', '/admin/money', ['csrf' => $_SESSION['csrf']])->getStatusCode());
    }

    public function testGlobalRecordShowsCurrentFundBalanceOnAnotherPage(): void
    {
        $ledger = new Ledger($this->db);
        $account = $ledger->addMoneyAccount(1, 'Record bank', bin2hex(random_bytes(32)));
        $fund = $ledger->addFund(1, 'Record fund', bin2hex(random_bytes(32)), $account);
        $income = array_column($ledger->accounts(), 'id', 'code')['4000'];
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $ledger->recordMoney(1, 'in', $account, $income, $today->format('Y-m-d'), 'Today', '12', bin2hex(random_bytes(32)), $fund);
        $ledger->recordMoney(1, 'in', $account, $income, $today->modify('+1 day')->format('Y-m-d'), 'Tomorrow', '30', bin2hex(random_bytes(32)), $fund);

        $response = $this->request('GET', '/profile');
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('value="'.$fund.'" data-account="'.$account.'" data-balance="$12.00"', $html);
    }

    public function testPeriodCardsUsePostedDataAndDoNotInventFundCategoriesOrPayments(): void
    {
        $ledger = new Ledger($this->db);
        $account = $ledger->addMoneyAccount(1, 'Period account', bin2hex(random_bytes(32)));
        $accounts = array_column($ledger->accounts(), 'id', 'code');
        $ledger->recordMoney(1, 'in', $account, $accounts['4000'], '2026-01-02', 'Included gift', '30', bin2hex(random_bytes(32)));
        $ledger->recordMoney(1, 'out', $account, $accounts['5000'], '2026-01-03', 'Fund expense', '5', bin2hex(random_bytes(32)), 1);
        $ledger->recordMoney(1, 'in', $account, $accounts['4000'], '2026-02-02', 'Excluded gift', '40', bin2hex(random_bytes(32)));
        (new DashboardPreferences($this->db))->save(1, [
            ['type' => 'categories', 'filters' => ['direction' => 'income']],
            ['type' => 'categories', 'filters' => ['direction' => 'expense', 'fund_id' => 1]],
            ['type' => 'recent_activity', 'filters' => ['account_id' => $account, 'limit' => 5]],
            ['type' => 'upcoming', 'filters' => []],
        ]);
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/')->withQueryParams(['period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31']);
        $page = $this->app->handle($request, new Response());
        $html = (string) $page->getBody();
        self::assertSame(200, $page->getStatusCode(), $html);
        self::assertStringContainsString('Included gift', $html);
        self::assertStringContainsString(array_column($ledger->accounts(), 'name', 'code')['5000'], $html);
        self::assertStringNotContainsString('Excluded gift', $html);
        self::assertStringNotContainsString('Fund-specific category totals are unavailable', $html);
        self::assertStringContainsString('Next 30 days within the selected period', $html);
    }

    public function testScopedRolesAreConfinedToTheirOwnFundsPage(): void
    {
        RoleSchema::permitUnexpectedRoles($this->db);
        foreach (['fund_lead', 'board_viewer'] as $role) {
            $statement = $this->db->prepare('UPDATE users SET role = ? WHERE id = 1');
            $statement->execute([$role]);
            self::assertSame(303, $this->request('GET', '/')->getStatusCode(), $role);
            self::assertSame(200, $this->request('GET', '/my-funds')->getStatusCode(), $role);
            self::assertSame(403, $this->request('GET', '/activity')->getStatusCode(), $role);
            self::assertSame(303, $this->request('GET', '/reports')->getStatusCode(), $role);
            foreach (['/accounts', '/users', '/receipts/1'] as $path) {
                self::assertSame(403, $this->request('GET', $path)->getStatusCode(), $role.' '.$path);
            }
            self::assertSame(403, $this->request('POST', '/home/dashboard', [
                'csrf' => $_SESSION['csrf'], 'action' => 'reset',
            ])->getStatusCode(), $role);
        }
        $this->db->exec("UPDATE users SET role = 'unexpected' WHERE id = 1");
        self::assertSame(403, $this->request('GET', '/')->getStatusCode());
    }

    public function testSpotlightFlowsAndUpcomingItemsUseTheSelectedScope(): void
    {
        $ledger = new Ledger($this->db);
        $bank = $ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $other = $ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $fund = $ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $bank);
        $default = $this->db->prepare('SELECT id FROM funds WHERE account_id = ? AND is_default = 1');
        $default->execute([$other]);
        $otherFund = (int) $default->fetchColumn();
        $accounts = array_column($ledger->accounts(), 'id', 'code');
        $ledger->recordMoney(1, 'in', $bank, $accounts['4000'], '2026-01-01', 'Gift', '100', bin2hex(random_bytes(32)), 1);
        $ledger->transferFunds(1, 1, $fund, '2026-01-02', 'Allocation', '40', bin2hex(random_bytes(32)));
        $ledger->recordMoney(1, 'out', $bank, $accounts['5000'], '2026-01-03', 'Supplies', '10', bin2hex(random_bytes(32)), $fund);
        $ledger->recordMoney(1, 'transfer', $bank, $other, '2026-01-04', 'To savings', '7', bin2hex(random_bytes(32)), $fund, $otherFund);
        $ledger->recordMoney(1, 'in', $bank, $accounts['4000'], '2026-02-01', 'Future gift', '3', bin2hex(random_bytes(32)), 1);
        $ledger->transferFunds(1, 1, $fund, '2026-01-30', 'Future allocation', '2', bin2hex(random_bytes(32)));
        $ledger->saveInvoice(1, 'DUE-1', 'Example', '2026-01-01', '2026-01-20', $accounts['1000'], [
            ['account' => $accounts['4000'], 'description' => 'Service', 'amount' => '5'],
        ], bin2hex(random_bytes(32)));

        $data = new DashboardData($this->db, 16);
        $accountFlows = $data->cashFlows('2026-01-01', '2026-01-04', $bank, null);
        $fundFlows = $data->cashFlows('2026-01-01', '2026-01-04', null, $fund);
        self::assertTrue(\Brick\Math\BigDecimal::of($accountFlows['in'])->isEqualTo('100'));
        self::assertTrue(\Brick\Math\BigDecimal::of($accountFlows['out'])->isEqualTo('17'));
        self::assertTrue(\Brick\Math\BigDecimal::of($fundFlows['in'])->isEqualTo('40'));
        self::assertTrue(\Brick\Math\BigDecimal::of($fundFlows['out'])->isEqualTo('17'));
        $upcoming = $data->upcoming('2026-01-01', '2026-02-28', '2026-01-15', true);
        self::assertSame(['Future allocation', 'Future gift'], array_column($upcoming['transactions'], 'description'));
        self::assertSame(['DUE-1'], array_column($upcoming['invoices'], 'number'));
        self::assertSame([], $data->upcoming('2026-02-15', '2026-02-28', '2026-01-15', true)['transactions']);
        self::assertSame([], $data->upcoming('2026-01-01', '2026-02-28', '2026-01-15', false)['invoices']);
        self::assertSame(['Supplies'], array_column($data->missingReceipts('2026-01-01', '2026-01-31'), 'description'));
        self::assertSame([], $data->missingReceipts('2026-02-01', '2026-02-28'));
        self::assertSame(['DUE-1'], array_column($data->pastDueDates('2026-01-01', '2026-01-31', '2026-01-21', true), 'number'));
        self::assertSame([], $data->pastDueDates('2026-01-01', '2026-01-31', '2026-01-20', true));
    }
}
