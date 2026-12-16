<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use Brick\Math\BigDecimal;
use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\CashFlow;
use OpenAccounts\Accounting\EquityClassification;
use OpenAccounts\Accounting\ExpenseReceipts;
use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Accounting\Reports;
use OpenAccounts\Authorization\ScopedFundAccess;
use OpenAccounts\Http\Application;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\Migrations;
use PDO;
use PhpOffice\PhpSpreadsheet\Spreadsheet;
use PhpOffice\PhpSpreadsheet\Writer\Xlsx;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Psr7\UploadedFile;

final class LedgerTest extends TestCase
{
    private PDO $db;
    private Ledger $ledger;
    private Installer $installer;
    private bool $ownsDatabase = false;
    /** @var array<string, int> */
    private array $accounts;

    protected function setUp(): void
    {
        $dsn = getenv('OA_TEST_DSN');
        if ($dsn === false || $dsn === '') {
            self::markTestSkipped('Set OA_TEST_DSN for a disposable real MySQL/MariaDB database.');
        }
        $this->db = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        $name = (string) $this->db->query('SELECT DATABASE()')->fetchColumn();
        if (!preg_match('/^oa_test_[a-z0-9_]+$/D', $name)) {
            self::fail('Integration tests may only use a dedicated oa_test_ database.');
        }
        $this->ownsDatabase = true;
        $this->resetSchema();
        $this->installer = new Installer($this->db, dirname(__DIR__, 2).'/database/migrations/001_initial.sql', str_repeat('a', 64));
        $this->installer->install($this->setupInput());
        $this->ledger = new Ledger($this->db);
        $this->accounts = [];
        foreach ($this->ledger->accounts() as $account) {
            $this->accounts[$account['code']] = $account['id'];
        }
        $_SESSION = ['csrf' => str_repeat('b', 64), 'user' => 1];
    }

    protected function tearDown(): void
    {
        if ($this->ownsDatabase) {
            $this->resetSchema();
        }
    }

    private function resetSchema(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['category_merges', 'equity_classifications', 'data_entry_dashboard_preferences', 'cash_flow_classifications', 'user_fund_access', 'user_dashboard_preferences', 'correction_requests', 'expense_receipts', 'money_batches', 'money_conversions', 'journal_account_funds', 'fund_transfers', 'money_drafts', 'journal_funds', 'funds', 'money_accounts', 'invoice_lines', 'invoices', 'audit_events', 'journal_lines', 'journals', 'exchange_rates', 'periods', 'accounts', 'company', 'users', 'installation'] as $table) {
            $this->db->exec('DROP TABLE IF EXISTS '.$table);
        }
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 1');
    }

    /** @return array<string, string> */
    private function setupInput(): array
    {
        return ['token' => str_repeat('a', 64), 'company' => 'Fixture company', 'currency' => 'USD', 'email' => 'admin@example.test', 'password' => 'fixture-password-only', 'locale' => 'en', 'timezone' => 'UTC', 'fiscal_start' => '01-01'];
    }

    /** @return array{account: int, side: string, currency: string, amount: string, rate: string} */
    private function line(int $account, string $side, string $amount, string $currency = 'USD', string $rate = '1'): array
    {
        return compact('account', 'side', 'currency', 'amount', 'rate');
    }

    /** @param list<array{account: int, side: string, currency: string, amount: string, rate: string}> $lines */
    private function posted(array $lines, string $date = '2026-01-01'): int
    {
        $id = $this->ledger->draft(1, $date, 'Fixture journal', $lines, bin2hex(random_bytes(32)));
        $this->ledger->post(1, $id);
        return $id;
    }

    private function foreignPosition(string $category = 'asset'): int
    {
        $id = $this->ledger->addAccount(1, 'EUR', 'EUR position', $category, 'EUR');
        $this->posted([
            $this->line($id, $category === 'asset' ? 'debit' : 'credit', '100', 'EUR', '1.20'),
            $this->line($this->accounts['3000'], $category === 'asset' ? 'credit' : 'debit', '120'),
        ]);
        return $id;
    }

    public function testBalancedPostingIsIdempotentAndReportsExcludeDrafts(): void
    {
        $lines = [$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['3000'], 'credit', '100')];
        $key = bin2hex(random_bytes(32));
        $id = $this->ledger->draft(1, '2026-01-01', 'Opening', $lines, $key);
        self::assertSame($id, $this->ledger->draft(1, '2026-01-01', 'Opening', $lines, $key));
        $this->ledger->post(1, $id);
        $this->ledger->post(1, $id);
        $this->ledger->draft(1, '2026-01-02', 'Draft not included', [$this->line($this->accounts['1000'], 'debit', '5'), $this->line($this->accounts['4000'], 'credit', '5')], bin2hex(random_bytes(32)));
        $report = (new Reports($this->db))->financial('2026-01-01', '2026-12-31');
        self::assertTrue(BigDecimal::of($report['assets'])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($report['equity'])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($report['equation'])->isZero());
        self::assertCount(10, $report['accounts']);
        self::assertSame('1', (string) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'journal.posted'")->fetchColumn());
    }

    public function testFundActivitySeparatesIncomeExpensesAndTransfers(): void
    {
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $bank);
        $this->ledger->recordMoney(1, 'opening', $bank, $this->accounts['3000'], '2025-12-31', 'Opening', '100', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-02', 'Gift', '30', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'out', $bank, $this->accounts['5000'], '2026-01-03', 'Expense', '5', bin2hex(random_bytes(32)));
        $this->ledger->transferFunds(1, 1, $fund, '2026-01-04', 'Allocation', '20', bin2hex(random_bytes(32)));
        $this->ledger->draft(1, '2026-01-05', 'Draft', [$this->line($bank, 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '10')], bin2hex(random_bytes(32)));
        $report = (new Reports($this->db))->fundActivity('2026-01-01', '2026-01-31');
        $funds = array_column($report['funds'], null, 'id');
        foreach (['opening' => '100', 'income' => '30', 'expenses' => '5', 'adjustments' => '-20', 'net' => '5', 'ending' => '105'] as $key => $value) {
            self::assertTrue(BigDecimal::of($funds[1][$key])->isEqualTo($value), $key);
        }
        self::assertTrue(BigDecimal::of($funds[$fund]['adjustments'])->isEqualTo('20'));
        self::assertTrue(BigDecimal::of($report['totals']['net'])->isEqualTo('25'));
        self::assertTrue(BigDecimal::of($report['totals']['adjustments'])->isZero());
    }

    public function testFundActivityDoesNotGuessMultiFundIncomeOrCountAccountTransfersAsIncome(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $this->posted([$this->line($checking, 'debit', '40'), $this->line($savings, 'debit', '60'), $this->line($this->accounts['4000'], 'credit', '100')]);
        $this->ledger->recordMoney(1, 'transfer', $checking, $savings, '2026-01-02', 'Bank transfer', '10', bin2hex(random_bytes(32)));
        $report = (new Reports($this->db))->fundActivity('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($report['totals']['income'])->isZero());
        self::assertTrue(BigDecimal::of($report['totals']['expenses'])->isZero());
        self::assertTrue(BigDecimal::of($report['totals']['adjustments'])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($report['totals']['ending'])->isEqualTo('100'));
    }

    public function testReportsDashboardUsesSelectedPeriodAndFundBalances(): void
    {
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $bank);
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-02', 'Gift', '30', bin2hex(random_bytes(32)));
        $this->ledger->transferFunds(1, 1, $fund, '2026-01-03', 'Designation', '20', bin2hex(random_bytes(32)));
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/reports')
            ->withQueryParams(['period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31']);
        $response = $this->application()->handle($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('Financial Reports', $html);
        self::assertStringContainsString('Fund Balances &amp; Period Activity', $html);
        self::assertStringContainsString('<dt>Total Church Cash</dt><dd class="">$30.00</dd>', $html);
        self::assertStringContainsString('<dt>Designated Fund Balances</dt><dd class="">$20.00</dd>', $html);
        self::assertStringContainsString('<dt>General Fund (Available)</dt><dd class="">$10.00</dd>', $html);
        self::assertStringContainsString('+$30.00 net change this period', $html);
        self::assertStringNotContainsString('Additional financial details', $html);
        self::assertStringContainsString('<small class="row-hint">Checking</small>', $html);
        self::assertMatchesRegularExpression('/name="start"\s+value="2026-01-01"/', $html);
    }

    public function testReportFundCategoryAttributionAndRegisterAreConservative(): void
    {
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $bank);
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2025-12-31', 'Earlier gift', '20', bin2hex(random_bytes(32)), $fund);
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-02', 'Gift', '30', bin2hex(random_bytes(32)), $fund);
        $this->ledger->transferFunds(1, $fund, 1, '2026-01-03', 'Transfer', '5', bin2hex(random_bytes(32)));
        $ambiguous = $this->posted([
            $this->line($bank, 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '10'),
            $this->line($this->accounts['1000'], 'debit', '3'), $this->line($this->accounts['3000'], 'credit', '3'),
        ], '2026-01-04');
        $this->db->prepare('UPDATE journal_account_funds SET fund_id = ? WHERE journal_id = ? AND account_id = ?')->execute([$fund, $ambiguous, $bank]);
        $this->ledger->draft(1, '2026-01-05', 'Draft', [$this->line($bank, 'debit', '99'), $this->line($this->accounts['4000'], 'credit', '99')], bin2hex(random_bytes(32)));
        $reports = new Reports($this->db);
        $statement = $reports->categoryStatement('2026-01-01', '2026-01-31', $fund);
        self::assertTrue(BigDecimal::of($statement['income'])->isEqualTo('30'));
        self::assertSame(1, $statement['unassigned']);
        self::assertTrue(BigDecimal::of($reports->categoryStatement('2026-01-01', '2026-01-31')['income'])->isEqualTo('40'));
        $activity = array_column($reports->fundActivity('2026-01-01', '2026-01-31')['funds'], null, 'id');
        self::assertTrue(BigDecimal::of($activity[$fund]['income'])->isEqualTo('30'));
        self::assertTrue(BigDecimal::of($activity[$fund]['adjustments'])->isEqualTo('5'));
        $register = $reports->register('2026-01-01', '2026-01-31', null, $fund);
        self::assertTrue(BigDecimal::of($register['opening'])->isEqualTo('20'));
        self::assertCount(3, $register['lines']);
        self::assertTrue(BigDecimal::of($register['closing'])->isEqualTo('55'));
        $balances = array_column($reports->fundBalances('2026-01-31'), 'balance', 'id');
        self::assertTrue(BigDecimal::of($balances[$fund])->isEqualTo($register['closing']));
    }

    public function testReportViewsAndCsvUseSelectedReport(): void
    {
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-02', 'Gift', '30', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        foreach (['fund-summary', 'income-expense', 'reconciliation', 'register', 'general-ledger', 'trial-balance', 'balance-sheet', 'cash-flow'] as $view) {
            $query = ['view' => $view, 'period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31'];
            if ($view === 'register') {
                $query['register_target'] = 'a:'.$bank;
            }
            $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/reports')->withQueryParams($query), new Response());
            self::assertSame(200, $response->getStatusCode(), $view);
            self::assertStringContainsString('Export CSV', (string) $response->getBody(), $view);
            $query['export'] = 'csv';
            $csv = $app->handle($factory->createServerRequest('GET', 'http://localhost/reports')->withQueryParams($query), new Response());
            self::assertSame(200, $csv->getStatusCode(), $view);
            self::assertStringContainsString($view.'.csv', $csv->getHeaderLine('Content-Disposition'));
            self::assertStringContainsString('30', (string) $csv->getBody(), $view);
            if ($view === 'income-expense') {
                self::assertStringNotContainsString('4000', (string) $response->getBody());
                self::assertStringNotContainsString('4000', (string) $csv->getBody());
            }
            if ($view === 'reconciliation') {
                self::assertStringContainsString('Checking', (string) $csv->getBody());
            }
        }
    }

    public function testFundSummaryCashShareUsesBankTotalAndHandlesZero(): void
    {
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $old = $this->ledger->addFund(1, 'Old ministry', bin2hex(random_bytes(32)), $bank);
        $current = $this->ledger->addFund(1, 'New ministry', bin2hex(random_bytes(32)), $bank);
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-02', 'Gift', '100', bin2hex(random_bytes(32)));
        $this->ledger->transferFunds(1, 1, $old, '2026-01-03', 'Set aside', '40', bin2hex(random_bytes(32)));
        $this->ledger->transferFunds(1, $old, 1, '2026-02-01', 'Return', '40', bin2hex(random_bytes(32)));
        $this->ledger->setFundActive(1, $old, false);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $query = ['view' => 'fund-summary', 'period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31'];
        $request = static fn (array $params) => $factory->createServerRequest('GET', 'http://localhost/reports')->withQueryParams($params);
        $html = (string) $app->handle($request($query), new Response())->getBody();
        self::assertStringContainsString('60.0%', $html);
        self::assertStringNotContainsString('100.0%', $html);
        $this->ledger->recordMoney(1, 'out', $bank, $this->accounts['5000'], '2026-03-01', 'Expense', '100', bin2hex(random_bytes(32)));
        $this->ledger->transferFunds(1, 1, $current, '2026-03-02', 'Allocation', '20', bin2hex(random_bytes(32)));
        $query['end'] = '2026-03-31';
        $html = (string) $app->handle($request($query), new Response())->getBody();
        self::assertStringNotContainsString('%</td>', $html);
    }

    public function testCashFlowClassificationRequiresAdminAndARealNonCashPostingAccount(): void
    {
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-02', 'Gift', '30', bin2hex(random_bytes(32)));
        $service = new CashFlow($this->db);
        $accountant = $this->ledger->addUser(1, 'Accountant', 'cashflow-accountant@example.test', 'fixture-password-only', 'accountant');
        try {
            $service->classify($accountant, $this->accounts['4000'], 'operating');
            self::fail('An accountant classified an account.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }

        foreach ([[$bank, 'operating'], [$this->accounts['4000'], 'guess']] as [$account, $classification]) {
            try {
                $service->classify(1, $account, $classification);
                self::fail('An invalid classification was accepted.');
            } catch (AccountingError) {
                self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM cash_flow_classifications')->fetchColumn());
            }
        }
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $input = ['csrf' => $_SESSION['csrf'], 'account' => (string) $this->accounts['4000'], 'classification' => 'operating', 'start' => '2026-01-01', 'end' => '2026-01-31'];
        $post = $factory->createServerRequest('POST', 'http://localhost/reports/cash-flow-classification')->withParsedBody($input);
        self::assertSame(400, $app->handle($post->withParsedBody(array_replace($input, ['csrf' => 'invalid'])), new Response())->getStatusCode());
        self::assertSame(400, $app->handle($post->withParsedBody(array_replace($input, ['classification' => ''])), new Response())->getStatusCode());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM cash_flow_classifications')->fetchColumn());
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        self::assertSame('operating', $this->db->query('SELECT classification FROM cash_flow_classifications')->fetchColumn());
        $cash = $service->report('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($cash['buckets']['operating']['net'])->isEqualTo('30'));
        self::assertCount(0, $cash['unclassified']);
        self::assertSame('1', (string) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'report.cash_flow_classification'")->fetchColumn());
        $_SESSION['user'] = $accountant;
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
        $request = $factory->createServerRequest('GET', 'http://localhost/reports')->withQueryParams(['view' => 'cash-flow', 'period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31']);
        self::assertStringNotContainsString('Manage cash-flow classifications', (string) $app->handle($request, new Response())->getBody());
        $_SESSION['user'] = 1;
        $service->classify(1, $this->accounts['4000'], '');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM cash_flow_classifications')->fetchColumn());
        self::assertCount(1, $service->report('2026-01-01', '2026-01-31')['unclassified']);
    }

    public function testEquityClassificationAuthorizationAuditAndReportExports(): void
    {
        $service = new EquityClassification($this->db);
        $equity = $this->accounts['3000'];
        $group = $this->ledger->addAccount(1, '3100', 'Equity group', 'equity', null, null, true);
        $accountant = $this->ledger->addUser(1, 'Accountant', 'equity-accountant@example.test', 'fixture-password-only', 'accountant');
        foreach ([[$accountant, $equity, 'unrestricted'], [1, $this->accounts['1000'], 'designated'], [1, $group, 'designated'], [1, $equity, 'guess']] as [$actor, $account, $classification]) {
            try {
                $service->classify($actor, $account, $classification);
                self::fail('An invalid equity classification was accepted.');
            } catch (AccountingError) {
                self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM equity_classifications')->fetchColumn());
            }
        }
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->posted([$this->line($bank, 'debit', '40'), $this->line($equity, 'credit', '40')], '2026-01-02');
        $this->db->exec("UPDATE company SET experience_mode = 'full'");
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $input = ['csrf' => $_SESSION['csrf'], 'account' => (string) $equity, 'classification' => 'designated', 'start' => '2026-01-01', 'end' => '2026-01-31'];
        $post = $factory->createServerRequest('POST', 'http://localhost/reports/equity-classification')->withParsedBody($input);
        self::assertSame(400, $app->handle($post->withParsedBody(array_replace($input, ['csrf' => 'invalid'])), new Response())->getStatusCode());
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        self::assertSame('designated', $this->db->query('SELECT classification FROM equity_classifications')->fetchColumn());
        $service->classify(1, $equity, 'designated');
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'report.equity_classification'")->fetchColumn());
        $query = ['view' => 'balance-sheet', 'period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31'];
        $get = static fn (array $params) => $factory->createServerRequest('GET', 'http://localhost/reports')->withQueryParams($params);
        $html = (string) $app->handle($get($query), new Response())->getBody();
        self::assertStringContainsString('Manage equity classifications', $html);
        self::assertStringContainsString('Designated equity', $html);
        self::assertStringContainsString('Total net assets', $html);
        $csv = (string) $app->handle($get($query + ['export' => 'csv']), new Response())->getBody();
        self::assertStringContainsString('Designated equity', $csv);
        self::assertStringContainsString('not fund allocations', $csv);
        self::assertStringContainsString('40.00', $csv);
        $_SESSION['user'] = $accountant;
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
        self::assertStringNotContainsString('Manage equity classifications', (string) $app->handle($get($query), new Response())->getBody());
        $_SESSION['user'] = 1;
        $service->classify(1, $equity, '');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM equity_classifications')->fetchColumn());
        self::assertSame(2, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'report.equity_classification'")->fetchColumn());
        $this->posted([$this->line($bank, 'debit', '12'), $this->line($this->accounts['4000'], 'credit', '12')], '2026-01-03');
        $service->classify(1, $this->accounts['4000'], 'designated');
        $csv = (string) $app->handle($get($query + ['export' => 'csv']), new Response())->getBody();
        self::assertStringContainsString('Unclosed earnings: designated', $csv);
        self::assertStringContainsString('12.00', $csv);
    }

    public function testEquityMigrationUpgradesAndDetectsPartialDdl(): void
    {
        $this->db->exec('DROP TABLE equity_classifications');
        RoleSchema::withoutScopedRoles($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 19 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM equity_classifications')->fetchColumn());
        self::assertTrue($this->installer->installed());
        RoleSchema::withoutScopedRoles($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 19 WHERE id = 1');
        $this->expectExceptionMessage('equity classification migration is incomplete');
        $this->installer->installed();
    }

    public function testCashFlowMixedDirectionJournalRemainsUnclassified(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $service = new CashFlow($this->db);
        $service->classify(1, $this->accounts['4000'], 'operating');
        $service->classify(1, $this->accounts['5000'], 'operating');
        $this->posted([$this->line($checking, 'debit', '10'), $this->line($savings, 'credit', '10')], '2026-01-01');
        $mixed = $this->posted([$this->line($checking, 'debit', '50'), $this->line($savings, 'credit', '30'), $this->line($this->accounts['4000'], 'credit', '20')], '2026-01-02');
        $this->posted([$this->line($checking, 'debit', '7'), $this->line($this->accounts['4000'], 'credit', '7')], '2026-01-03');
        $zero = $this->posted([$this->line($checking, 'debit', '5'), $this->line($savings, 'credit', '5'), $this->line($this->accounts['5000'], 'debit', '4'), $this->line($this->accounts['4000'], 'credit', '4')], '2026-01-04');
        $report = $service->report('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($report['buckets']['operating']['net'])->isEqualTo('7'));
        self::assertTrue(BigDecimal::of($report['buckets']['unclassified']['net'])->isEqualTo('20'));
        self::assertTrue(BigDecimal::of($report['ending'])->isEqualTo('27'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
        self::assertSame([$mixed, $zero], array_column($report['unclassified'], 'id'));
    }

    public function testCashFlowMigrationStartsUnclassifiedAndDetectsPartialUpgrade(): void
    {
        $this->db->exec('DROP TABLE equity_classifications, data_entry_dashboard_preferences, cash_flow_classifications');
        RoleSchema::withoutScopedRoles($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 17 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM cash_flow_classifications')->fetchColumn());
        self::assertTrue($this->installer->installed());
        RoleSchema::withoutScopedRoles($this->db);
        $this->db->exec('UPDATE installation SET schema_version = 17 WHERE id = 1');
        try {
            $this->installer->installed();
            self::fail('An unrecorded cash-flow migration was accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('cash-flow classification migration is incomplete', $e->getMessage());
        }
    }

    public function testReportPdfExportsHonorFiltersAndAccess(): void
    {
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $missions = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $bank);
        $youth = $this->ledger->addFund(1, 'Youth', bin2hex(random_bytes(32)), $bank);
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-02', 'Missions gift', '30', bin2hex(random_bytes(32)), $missions);
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-01-03', 'Youth gift', '20', bin2hex(random_bytes(32)), $youth);
        $this->ledger->recordMoney(1, 'in', $bank, $this->accounts['4000'], '2026-02-01', 'Later gift', '10', bin2hex(random_bytes(32)), $missions);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $query = ['view' => 'register', 'register_target' => 'f:'.$missions, 'period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31'];
        $request = static fn (array $params) => $factory->createServerRequest('GET', 'http://localhost/reports')->withQueryParams($params);
        $html = (string) $app->handle($request($query), new Response())->getBody();
        self::assertStringContainsString('Missions gift', $html);
        self::assertStringNotContainsString('Youth gift', $html);
        self::assertStringNotContainsString('Later gift', $html);
        self::assertStringContainsString('Export PDF', $html);
        $pdf = $app->handle($request($query + ['export' => 'pdf']), new Response());
        self::assertSame(200, $pdf->getStatusCode());
        self::assertSame('application/pdf', $pdf->getHeaderLine('Content-Type'));
        self::assertSame('attachment; filename="register.pdf"', $pdf->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString('no-store', $pdf->getHeaderLine('Cache-Control'));
        $bytes = (string) $pdf->getBody();
        self::assertStringStartsWith('%PDF-', $bytes);
        preg_match_all('/stream\r?\n(.*?)\r?\nendstream/s', $bytes, $streams);
        $content = '';
        foreach ($streams[1] as $stream) {
            $content .= @gzuncompress($stream) ?: $stream;
        }
        self::assertStringContainsString(mb_convert_encoding('Missions gift', 'UTF-16BE', 'UTF-8'), $content);
        self::assertStringNotContainsString(mb_convert_encoding('Youth gift', 'UTF-16BE', 'UTF-8'), $content);
        self::assertStringNotContainsString(mb_convert_encoding('Later gift', 'UTF-16BE', 'UTF-8'), $content);
        $directory = $app->handle($request(['period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31', 'export' => 'pdf']), new Response());
        self::assertSame(200, $directory->getStatusCode());
        self::assertSame('attachment; filename="financial-reports.pdf"', $directory->getHeaderLine('Content-Disposition'));
        self::assertStringStartsWith('%PDF-', (string) $directory->getBody());
        $missing = $app->handle($request(['view' => 'register', 'export' => 'pdf']), new Response());
        self::assertSame(400, $missing->getStatusCode());
        $reader = $this->ledger->addUser(1, 'Reader', 'pdf-reader@example.test', 'fixture-password-only', 'reader');
        $entry = $this->ledger->addUser(1, 'Entry', 'pdf-entry@example.test', 'fixture-password-only', 'data_entry');
        $_SESSION['user'] = $reader;
        self::assertSame(200, $app->handle($request($query + ['export' => 'pdf']), new Response())->getStatusCode());
        $_SESSION['user'] = $entry;
        self::assertSame(403, $app->handle($request($query + ['export' => 'pdf']), new Response())->getStatusCode());
        self::assertSame(403, $app->handle($request(['export' => 'pdf']), new Response())->getStatusCode());
        unset($_SESSION['user']);
        self::assertSame(303, $app->handle($request($query + ['export' => 'pdf']), new Response())->getStatusCode());
    }

    public function testMoneyAccountsTrackIncomeExpensesTransfersAndReversals(): void
    {
        $key = bin2hex(random_bytes(32));
        $first = $this->ledger->addMoneyAccount(1, 'Checking', $key);
        self::assertSame($first, $this->ledger->addMoneyAccount(1, 'Checking', $key));
        try {
            $this->ledger->addMoneyAccount(1, 'Different account', $key);
            self::fail('An account creation key cannot be reused for other data.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('different account', $e->getMessage());
        }
    }

    public function testBulkMoneyIsAtomicAndRetrySafe(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $rows = [
            ['kind' => 'in', 'account' => $account, 'fund' => 1, 'other' => $this->accounts['4000'], 'date' => '2026-01-01', 'description' => 'Gift', 'amount' => '20'],
            ['kind' => 'out', 'account' => $account, 'fund' => 1, 'other' => $this->accounts['5000'], 'date' => '2026-01-02', 'description' => '', 'amount' => '5'],
        ];
        $key = bin2hex(random_bytes(32));
        try {
            $this->ledger->recordMoneyBatch(1, $rows, $key);
            self::fail('An invalid row must roll back the entire batch.');
        } catch (AccountingError $e) {
            self::assertSame('bulk-1-description', $e->field);
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $rows[1]['description'] = 'Supplies';
        $batch = $this->ledger->recordMoneyBatch(1, $rows, $key);
        self::assertSame($batch, $this->ledger->recordMoneyBatch(1, $rows, $key));
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        self::assertTrue(BigDecimal::of($this->ledger->moneyAccounts()[0]['balance'])->isEqualTo('15'));
        $rows[1]['amount'] = '6';
        $this->expectException(AccountingError::class);
        $this->ledger->recordMoneyBatch(1, $rows, $key);
    }

    public function testExcelImportIsAtomicAndRetrySafeForBothTransferKinds(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $otherAccount = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $otherFund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $savingsFund = $this->ledger->addFund(1, 'Building', bin2hex(random_bytes(32)), $otherAccount);
        $book = new Spreadsheet();
        $book->getActiveSheet()->setTitle('January')->fromArray([
            ['Date', 'Description', 'Withdrawal', 'Deposit', 'Transfer', 'Outstanding Balance'],
            ['2026-01-01', 'Gift', null, 20, null, 20],
            ['2026-01-01', 'Supplies', 5, null, null, 15],
            ['2026-01-01', 'Savings', null, null, 3, 12],
            ['2026-01-01', 'Missions', null, null, 2, 10],
        ]);
        $path = tempnam(sys_get_temp_dir(), 'oa-import-');
        self::assertIsString($path);
        try {
            (new Xlsx($book))->save($path);
            $app = $this->application();
            $factory = new ServerRequestFactory();
            $request = static fn (array $input, bool $direct = false) => $factory->createServerRequest('POST', 'http://localhost/money/import')
                ->withParsedBody($input)->withUploadedFiles(['workbook' => new UploadedFile($path, 'transactions.xlsx', null, (int) filesize($path))])
                ->withHeader('X-OpenAccounts-Fetch', $direct ? '1' : '0')->withHeader('X-OpenAccounts-Direct', $direct ? '1' : '0');
            $mapping = [['selected' => '1', 'header' => '1', 'opening' => '0', 'date' => '1', 'description' => '2', 'withdrawal' => '3', 'deposit' => '4', 'transfer' => '5', 'balance' => '6']];
            $input = ['csrf' => $_SESSION['csrf'], 'action' => 'preview', 'file_hash' => hash_file('sha256', $path), 'map' => $mapping, 'account' => (string) $account, 'fund' => '1', 'income' => (string) $this->accounts['4000'], 'expense' => (string) $this->accounts['5000']];
            $preview = $app->handle($request($input), new Response());
            self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
            self::assertStringContainsString('name="transfer_checks[2]" value="out"', (string) $preview->getBody());
            self::assertStringContainsString('name="transfers[2][fund]"', (string) $preview->getBody());
            self::assertStringContainsString('Out of General Fund (Checking)', (string) $preview->getBody());
            self::assertStringContainsString('>Destination fund</span>', (string) $preview->getBody());
            self::assertMatchesRegularExpression('~<option value="out"\\s+selected\\s*>Out of General Fund \\(Checking\\)</option>~', (string) $preview->getBody());
            self::assertMatchesRegularExpression('~<option value="in"\\s+disabled>Into General Fund \\(Checking\\)</option>~', (string) $preview->getBody());
            self::assertStringContainsString('All transactions', (string) $preview->getBody());
            self::assertLessThan(strpos((string) $preview->getBody(), 'All transactions'), strpos((string) $preview->getBody(), 'name="transfers[2][fund]"'));
            $book->getActiveSheet()->setCellValue('F4', 18)->setCellValue('F5', 16);
            (new Xlsx($book))->save($path);
            clearstatcache(true, $path);
            $input['file_hash'] = hash_file('sha256', $path);
            $incomingPreview = $app->handle($request($input), new Response());
            self::assertSame(200, $incomingPreview->getStatusCode(), (string) $incomingPreview->getBody());
            self::assertStringContainsString('>Source fund</span>', (string) $incomingPreview->getBody());
            self::assertMatchesRegularExpression('~<option value="in"\\s+selected\\s*>Into General Fund \\(Checking\\)</option>~', (string) $incomingPreview->getBody());
            self::assertMatchesRegularExpression('~<option value="out"\\s+disabled>Out of General Fund \\(Checking\\)</option>~', (string) $incomingPreview->getBody());
            $book->getActiveSheet()->setCellValue('F4', 12)->setCellValue('F5', 10);
            (new Xlsx($book))->save($path);
            clearstatcache(true, $path);
            $input['file_hash'] = hash_file('sha256', $path);
            $preview = $app->handle($request($input), new Response());
            self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
            self::assertSame(1, preg_match('/name="preview_signature" value="([a-f0-9]{64})"/', (string) $preview->getBody(), $matches));
            $input['action'] = 'commit';
            $input['preview_signature'] = $matches[1];
            $input['transfer_checks'] = [2 => 'out', 3 => 'out'];
            $input['_direct_key'] = bin2hex(random_bytes(32));
            $input['transfers'] = [2 => ['direction' => 'in', 'fund' => (string) $savingsFund], 3 => ['direction' => 'out', 'fund' => (string) $otherFund]];
            self::assertSame(400, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            $input['transfer_checks'][2] = 'in';
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(400, $app->handle($request($input, true), new Response())->getStatusCode());
            $input['transfer_checks'][2] = 'out';
            $input['_direct_key'] = bin2hex(random_bytes(32));
            $input['transfers'] = [2 => ['direction' => 'out', 'fund' => (string) $savingsFund], 3 => ['direction' => 'out', 'fund' => '']];
            self::assertSame(400, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            $input['transfers'][3]['fund'] = (string) $otherFund;
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(200, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(200, $app->handle($request($input, true), new Response())->getStatusCode());
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(200, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM fund_transfers')->fetchColumn());
            $input['transfers'][3]['direction'] = 'in';
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(400, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            $book->getProperties()->setTitle('A separately saved copy');
            (new Xlsx($book))->save($path);
            clearstatcache(true, $path);
            $input['file_hash'] = hash_file('sha256', $path);
            $input['action'] = 'preview';
            $preview = $app->handle($request($input), new Response());
            self::assertSame(200, $preview->getStatusCode(), (string) $preview->getBody());
            self::assertStringContainsString('Possible duplicate', (string) $preview->getBody());
            self::assertStringContainsString('name="confirm_duplicates"', (string) $preview->getBody());
            self::assertLessThan(strpos((string) $preview->getBody(), 'All transactions'), strpos((string) $preview->getBody(), 'name="confirm_duplicates"'));
            self::assertSame(1, preg_match('/name="preview_signature" value="([a-f0-9]{64})"/', (string) $preview->getBody(), $matches));
            $input['action'] = 'commit';
            $input['preview_signature'] = $matches[1];
            $input['transfers'][3]['direction'] = 'out';
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(400, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            $input['confirm_duplicates'] = '1';
            $input['_direct_key'] = bin2hex(random_bytes(32));
            $confirmedImport = $app->handle($request($input, true), new Response());
            self::assertSame(200, $confirmedImport->getStatusCode(), (string) $confirmedImport->getBody());
            self::assertSame(6, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            $book->getActiveSheet()->setCellValue('F3', 99);
            (new Xlsx($book))->save($path);
            clearstatcache(true, $path);
            $input['file_hash'] = hash_file('sha256', $path);
            $input['action'] = 'preview';
            $preview = $app->handle($request($input), new Response());
            self::assertSame(200, $preview->getStatusCode());
            self::assertStringContainsString('<button class="button-primary" disabled>Import transactions</button>', (string) $preview->getBody());
            self::assertStringContainsString('name="preview_signature" value=""', (string) $preview->getBody());
            self::assertStringContainsString('Mismatch', (string) $preview->getBody());
            self::assertLessThan(strpos((string) $preview->getBody(), 'All transactions'), strpos((string) $preview->getBody(), 'Mismatch'));
            $input['action'] = 'commit';
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(400, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(6, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            $another = $this->ledger->addMoneyAccount(1, 'Another account', bin2hex(random_bytes(32)));
            $default = (int) $this->db->query('SELECT id FROM funds WHERE account_id = '.(int) $another.' AND is_default = 1')->fetchColumn();
            $unordered = new Spreadsheet();
            $unordered->getActiveSheet()->fromArray([['Date', 'Description', 'Deposit'], ['2026-02-02', 'Later fixture', 2], ['2026-02-01', 'Earlier fixture', 1]]);
            (new Xlsx($unordered))->save($path);
            clearstatcache(true, $path);
            $input = ['csrf' => $_SESSION['csrf'], 'action' => 'preview', 'file_hash' => hash_file('sha256', $path), 'map' => [['selected' => '1', 'header' => '1', 'date' => '1', 'description' => '2', 'deposit' => '3']], 'account' => (string) $another, 'fund' => (string) $default, 'income' => (string) $this->accounts['4000'], 'expense' => ''];
            $preview = $app->handle($request($input), new Response());
            self::assertSame(200, $preview->getStatusCode());
            self::assertStringContainsString('name="confirm_order"', (string) $preview->getBody());
            self::assertLessThan(strpos((string) $preview->getBody(), 'All transactions'), strpos((string) $preview->getBody(), 'name="confirm_order"'));
            self::assertSame(1, preg_match('/name="preview_signature" value="([a-f0-9]{64})"/', (string) $preview->getBody(), $matches));
            $input['action'] = 'commit';
            $input['preview_signature'] = $matches[1];
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(400, $app->handle($request($input, true), new Response())->getStatusCode());
            $input['confirm_order'] = '1';
            $input['_direct_key'] = bin2hex(random_bytes(32));
            self::assertSame(200, $app->handle($request($input, true), new Response())->getStatusCode());
            self::assertSame(['Earlier fixture', 'Later fixture'], $this->db->query("SELECT description FROM journals WHERE description IN ('Earlier fixture', 'Later fixture') ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            unlink($path);
        }
    }

    public function testBulkMoneyDirectSaveAndHttpRetry(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $request = static fn (string $path, array $input) => $factory->createServerRequest('POST', 'http://localhost'.$path)->withHeader('X-OpenAccounts-Fetch', '1')->withHeader('X-OpenAccounts-Direct', '1')->withParsedBody($input);
        $key = bin2hex(random_bytes(32));
        $rows = [['kind' => 'in', 'date' => '2026-01-01', 'account' => (string) $account, 'fund' => '1', 'other' => (string) $this->accounts['4000'], 'amount' => '10', 'description' => 'Gift']];
        $values = ['action' => 'bulk', 'entries' => json_encode($rows, JSON_THROW_ON_ERROR)];
        $input = ['csrf' => $_SESSION['csrf'], 'request_key' => $key, '_direct_key' => bin2hex(random_bytes(32))] + $values;
        self::assertSame(200, $app->handle($request('/money/bulk', $input), new Response())->getStatusCode());
        self::assertSame(200, $app->handle($request('/money/bulk', $input), new Response())->getStatusCode());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $rows[0]['amount'] = '0';
        $input['entries'] = json_encode($rows, JSON_THROW_ON_ERROR);
        $input['_direct_key'] = bin2hex(random_bytes(32));
        $response = $app->handle($request('/money/bulk', $input), new Response());
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('bulk-0-amount', json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['field']);
    }

    public function testConversionsPreserveBalancesAndAreIdempotent(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $missions = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $checking);
        $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '2026-01-01', 'Gift', '35', bin2hex(random_bytes(32)), $missions);
        $key = bin2hex(random_bytes(32));
        $converted = $this->ledger->convertMoney(1, 'fund_to_account', $missions, null, 'Missions bank', 'bank', '2026-01-02', $key);
        self::assertSame($converted, $this->ledger->convertMoney(1, 'fund_to_account', $missions, null, 'Missions bank', 'bank', '2026-01-02', $key));
        $balances = array_column($this->ledger->moneyAccounts(), 'balance', 'id');
        self::assertTrue(BigDecimal::of($balances[$checking])->isZero());
        self::assertTrue(BigDecimal::of($balances[$converted])->isEqualTo('35'));
        self::assertFalse(array_column((new Reports($this->db))->fundBalances('9999-12-31'), 'active', 'id')[$missions]);
        $backKey = bin2hex(random_bytes(32));
        $fund = $this->ledger->convertMoney(1, 'account_to_fund', $converted, $checking, 'Returned Missions', 'other', '2026-01-03', $backKey);
        self::assertSame($fund, $this->ledger->convertMoney(1, 'account_to_fund', $converted, $checking, 'Returned Missions', 'other', '2026-01-03', $backKey));
        $funds = array_column((new Reports($this->db))->fundBalances('9999-12-31'), null, 'id');
        self::assertTrue(BigDecimal::of($funds[$fund]['balance'])->isEqualTo('35'));
        self::assertFalse((bool) array_column($this->ledger->moneyAccounts(), 'active', 'id')[$converted]);
        self::assertTrue(BigDecimal::of((new Reports($this->db))->funds('2026-01-01', '2026-12-31')['difference'])->isZero());
    }

    public function testConversionRejectsUnauthorizedAndLockedRequestsWithoutChanges(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $checking);
        $actor = $this->ledger->addUser(1, 'Accountant', 'conversion@example.test', 'fixture-password-only', 'accountant');
        try {
            $this->ledger->convertMoney($actor, 'fund_to_account', $fund, null, 'New bank', 'bank', '2026-01-01', bin2hex(random_bytes(32)));
            self::fail('Only administrators can convert funds.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        try {
            $this->ledger->convertMoney(1, 'fund_to_account', $fund, null, 'New bank', 'bank', '2026-01-01', bin2hex(random_bytes(32)));
            self::fail('Conversions must respect period locks.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        }
        self::assertCount(1, $this->ledger->moneyAccounts());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM money_conversions')->fetchColumn());
        self::assertTrue(array_column((new Reports($this->db))->fundBalances('9999-12-31'), 'active', 'id')[$fund]);
    }

    public function testAccountConversionMovesOffsettingFundBalances(): void
    {
        $source = $this->ledger->addMoneyAccount(1, 'Source', bin2hex(random_bytes(32)));
        $destination = $this->ledger->addMoneyAccount(1, 'Destination', bin2hex(random_bytes(32)));
        $negative = $this->ledger->addFund(1, 'Expenses', bin2hex(random_bytes(32)), $source);
        $this->ledger->recordMoney(1, 'in', $source, $this->accounts['4000'], '2026-01-01', 'Gift', '10', bin2hex(random_bytes(32)), 1);
        $this->ledger->recordMoney(1, 'out', $source, $this->accounts['5000'], '2026-01-02', 'Supplies', '10', bin2hex(random_bytes(32)), $negative);
        $result = $this->ledger->convertMoney(1, 'account_to_fund', $source, $destination, 'Converted', 'other', '2026-01-03', bin2hex(random_bytes(32)));
        $funds = array_column((new Reports($this->db))->fundBalances('2026-12-31'), 'balance', 'id');
        self::assertTrue(BigDecimal::of($funds[1])->isZero());
        self::assertTrue(BigDecimal::of($funds[$negative])->isZero());
        self::assertTrue(BigDecimal::of($funds[$result])->isZero());
        self::assertSame(4, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        self::assertTrue(BigDecimal::of((new Reports($this->db))->funds('2026-01-01', '2026-12-31')['difference'])->isZero());
    }

    public function testFundTransfersAreIdempotentAndDoNotMoveCash(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-01', 'Gift', '100', bin2hex(random_bytes(32)), 1);
        $key = bin2hex(random_bytes(32));
        $id = $this->ledger->transferFunds(1, 1, $fund, '2026-02-01', 'Designate', '40', $key);
        self::assertSame($id, $this->ledger->transferFunds(1, 1, $fund, '2026-02-01', 'Designate', '40', $key));
        $reports = new Reports($this->db);
        $before = array_column($reports->fundBalances('2026-01-31'), 'balance', 'id');
        $after = array_column($reports->fundBalances('2026-02-01'), 'balance', 'id');
        self::assertTrue(BigDecimal::of($before[1])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($after[1])->isEqualTo('60'));
        self::assertTrue(BigDecimal::of($after[$fund])->isEqualTo('40'));
        self::assertTrue(BigDecimal::of($this->ledger->moneyAccounts()[0]['balance'])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($reports->funds('2026-01-01', '2026-12-31')['difference'])->isZero());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $this->ledger->period(1, '2026-03-01', '2026-03-31', true);
        try {
            $this->ledger->transferFunds(1, 1, $fund, '2026-03-01', 'Locked', '1', bin2hex(random_bytes(32)));
            self::fail('Locked periods must reject transfers.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        }
    }

    public function testAdministratorsCanRenameAccountsAndFundsWithoutChangingBalances(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $other = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $other);
        $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-01', 'Gift', '25', bin2hex(random_bytes(32)), $fund);
        $this->ledger->renameMoneyAccount(1, $account, ' Church checking ');
        $this->ledger->renameFund(1, $fund, ' Outreach ');
        $this->ledger->renameFund(1, 1, 'Unrestricted');
        $balances = array_column((new Reports($this->db))->fundBalances('2026-12-31'), null, 'id');
        self::assertSame('Church checking', $balances[$fund]['account']);
        self::assertSame('Outreach', $balances[$fund]['name']);
        self::assertTrue(BigDecimal::of($balances[$fund]['balance'])->isEqualTo('25'));
        self::assertSame('Unrestricted', $balances[1]['name']);
        try {
            $this->ledger->renameFund(1, $fund, 'Unrestricted');
            self::fail('Duplicate fund names within an account must be rejected.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('already exists', $e->getMessage());
        }
        $reader = $this->ledger->addUser(1, 'Reader', 'rename-reader@example.test', 'fixture-password-only', 'reader');
        try {
            $this->ledger->renameMoneyAccount($reader, $account, 'Denied');
            self::fail('Readers cannot rename money accounts.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'money.account_renamed'")->fetchColumn());
        self::assertSame(2, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'fund.renamed'")->fetchColumn());
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $page = $app->handle($factory->createServerRequest('GET', 'http://localhost/admin/money'), new Response());
        self::assertStringContainsString('value="Church checking"', (string) $page->getBody());
        self::assertStringContainsString('value="Outreach"', (string) $page->getBody());
        $post = $factory->createServerRequest('POST', 'http://localhost/admin/money')->withParsedBody(['csrf' => $_SESSION['csrf'], 'action' => 'rename_fund', 'id' => (string) $fund, 'name' => 'Outreach work']);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        $_SESSION['user'] = $reader;
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
    }

    public function testManagementRowsExplainArchiveEligibilityAndKeepEditsClosed(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Offset account', bin2hex(random_bytes(32)), 'bank');
        $empty = $this->ledger->addMoneyAccount(1, 'Empty account', bin2hex(random_bytes(32)), 'cash');
        $fund = $this->ledger->addFund(1, 'Designated', bin2hex(random_bytes(32)), $account);
        $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-01', 'Gift', '10', bin2hex(random_bytes(32)), $fund);
        $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-01', 'Expense', '10', bin2hex(random_bytes(32)), 1);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $html = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/admin/money'), new Response())->getBody();
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        self::assertSame(1, $xpath->query('//button[@value="archive_account" and @disabled and ../input[@name="id" and @value="'.$account.'"]]')->length);
        self::assertSame(1, $xpath->query('//button[@value="archive_account" and not(@disabled) and ../input[@name="id" and @value="'.$empty.'"]]')->length);
        self::assertSame(1, $xpath->query('//button[@value="archive_fund" and @disabled and ../input[@name="id" and @value="'.$fund.'"]]')->length);
        self::assertStringContainsString('Move the remaining fund balances', $html);
        self::assertStringContainsString('Default', $html);
        self::assertSame(0, $xpath->query('//tbody//input[not(@type="hidden") and not(ancestor::details[not(@open)])]')->length);
        self::assertSame(0, $xpath->query('//tbody//select[not(ancestor::details[not(@open)])]')->length);

        foreach (['/accounts', '/admin/categories'] as $path) {
            $html = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost'.$path), new Response())->getBody();
            $document = new \DOMDocument();
            self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
            $xpath = new \DOMXPath($document);
            self::assertSame(0, $xpath->query('//tbody//input[not(@type="hidden") and not(ancestor::details[not(@open)])]')->length);
            self::assertGreaterThan(0, $xpath->query('//tbody//details[not(@open)]/summary')->length);
        }
    }

    public function testConversionToolsRenderAsModalWithBothDirections(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)), 'bank');
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2090-01-01', 'Gift', '35', bin2hex(random_bytes(32)), $fund);
        $html = (string) $this->application()->handle((new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/admin/money'), new Response())->getBody();
        $document = new \DOMDocument();
        self::assertTrue($document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING));
        $xpath = new \DOMXPath($document);
        self::assertSame(1, $xpath->query('//section[contains(@class,"section-card")]//h2[text()="Convert accounts & funds"]')->length);
        self::assertSame(0, $xpath->query('//summary[contains(.,"Turn a fund into an account") or contains(.,"Turn an account into a fund")]')->length);
        self::assertSame(1, $xpath->query('//button[@data-open-dialog="convert-structure"]')->length);
        self::assertSame(2, $xpath->query('//dialog[@id="convert-structure"]//input[@name="conversion_choice"]')->length);
        self::assertSame(1, $xpath->query('//dialog[@id="convert-structure"]//form[@data-conversion-form="fund_to_account"]//select[@name="source"]/option[@value="'.$fund.'"]')->length);
        $option = $xpath->query('//dialog[@id="convert-structure"]//form[@data-conversion-form="fund_to_account"]//option[@value="'.$fund.'"]')->item(0);
        self::assertInstanceOf(\DOMElement::class, $option);
        self::assertSame('Missions', $option->getAttribute('data-name'));
        self::assertSame('$35.00', $option->getAttribute('data-balance'));
        self::assertStringContainsString('$35.00', $option->textContent);
        self::assertSame(1, $xpath->query('//dialog[@id="convert-structure"]//*[@data-conversion-summary and @hidden]')->length);
        self::assertSame(1, $xpath->query('//dialog[@id="convert-structure"]//form[@data-conversion-form="account_to_fund" and @hidden]//select[@name="destination"]/option[@value="'.$account.'"]')->length);
        self::assertSame(2, $xpath->query('//dialog[@id="convert-structure"]//div[contains(@class,"modal-footer")]//button[@data-close-dialog]')->length);
    }

    public function testArchiveChecksAllActivityAndPreservesHistory(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)));
        $entry = $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2090-01-01', 'Future gift', '20', bin2hex(random_bytes(32)), $fund);
        foreach (['account', 'fund'] as $type) {
            try {
                if ($type === 'account') {
                    $this->ledger->setMoneyAccountActive(1, $account, false);
                } else {
                    $this->ledger->setFundActive(1, $fund, false);
                }
                self::fail('Nonzero balances cannot be archived.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('zero balance', $e->getMessage());
            }
        }
        try {
            $this->ledger->editAccount(1, $account, 'Checking', false);
            self::fail('Chart editing must not bypass archive checks.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('administrator', $e->getMessage());
        }
        $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2090-01-02', 'Spend', '20', bin2hex(random_bytes(32)), $fund);
        $this->ledger->setMoneyAccountActive(1, $account, false);
        $this->ledger->setFundActive(1, $fund, false);
        $page = (string) $this->application()->handle((new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/money'), new Response())->getBody();
        self::assertStringNotContainsString('<option value="'.$fund.'">Missions</option>', $page);
        self::assertFalse(array_column((new Reports($this->db))->fundBalances('2090-01-01'), 'active', 'id')[$fund]);
        $this->ledger->setMoneyAccountActive(1, $account, true);
        try {
            $this->ledger->reverse(1, $entry, '2090-01-03', bin2hex(random_bytes(32)));
            self::fail('An archived fund must be restored before reversing its entries.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('Restore', $e->getMessage());
        }
        $this->ledger->setFundActive(1, $fund, true);
        self::assertTrue(array_column((new Reports($this->db))->fundBalances('2090-01-01'), 'active', 'id')[$fund]);
    }
    public function testMoneyTransactionBalances(): void
    {
        $first = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $second = $this->ledger->addMoneyAccount(1, 'Virtual wallet', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'opening', $first, $this->accounts['3000'], '2025-12-31', 'Starting balance', '10', bin2hex(random_bytes(32)));
        $key = bin2hex(random_bytes(32));
        $in = $this->ledger->recordMoney(1, 'in', $first, $this->accounts['4000'], '2026-01-01', 'Sale', '100', $key);
        self::assertSame($in, $this->ledger->recordMoney(1, 'in', $first, $this->accounts['4000'], '2026-01-01', 'Sale', '100', $key));
        try {
            $this->ledger->recordMoney(1, 'in', $first, $this->accounts['4000'], '2026-01-01', 'Sale', '200', $key);
            self::fail('A transaction key cannot be reused for a different amount.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('different journal data', $e->getMessage());
        }

        $this->ledger->recordMoney(1, 'transfer', $first, $second, '2026-01-02', 'Move money', '30', bin2hex(random_bytes(32)));
        $expense = $this->ledger->recordMoney(1, 'out', $second, $this->accounts['5000'], '2026-01-03', 'Supplies', '10', bin2hex(random_bytes(32)));
        $balances = array_column($this->ledger->moneyAccounts(), 'balance', 'id');
        self::assertTrue(BigDecimal::of($balances[$first])->isEqualTo('80'));
        self::assertTrue(BigDecimal::of($balances[$second])->isEqualTo('20'));
        $report = (new Reports($this->db))->financial('2026-01-01', '2026-12-31');
        self::assertTrue(BigDecimal::of($report['income'])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($report['expenses'])->isEqualTo('10'));
        $this->ledger->reverse(1, $expense, '2026-01-04', bin2hex(random_bytes(32)));
        $balances = array_column($this->ledger->moneyAccounts(), 'balance', 'id');
        self::assertTrue(BigDecimal::of($balances[$second])->isEqualTo('30'));
    }

    public function testFundArchivePermissionsAndInactiveFundValidation(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)));
        $accountant = $this->ledger->addUser(1, 'Accountant', 'archive-accountant@example.test', 'fixture-password-only', 'accountant');
        try {
            $this->ledger->setFundActive($accountant, $fund, false);
            self::fail('Only administrators can archive funds.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
        try {
            $this->ledger->setFundActive(1, 1, false);
            self::fail('General Fund must remain active.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('default fund', $e->getMessage());
        }
        $this->ledger->setFundActive(1, $fund, false);
        try {
            $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-01', 'Gift', '1', bin2hex(random_bytes(32)), $fund);
            self::fail('Archived funds cannot receive entries.');
        } catch (AccountingError $e) {
            self::assertSame('fund', $e->field);
        }
        try {
            $this->ledger->transferFunds(1, 1, $fund, '2026-01-01', 'Transfer', '1', bin2hex(random_bytes(32)));
            self::fail('Archived funds cannot receive transfers.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('active funds', $e->getMessage());
        }
    }

    public function testArchiveMigrationDetectsPartialUpgrade(): void
    {
        $this->db->exec('DROP TABLE fund_transfers');
        $this->expectExceptionMessage('fund archive migration is incomplete');
        $this->installer->installed();
    }

    public function testFundTransferDirectSaveAndHttpRetry(): void
    {
        $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $key = bin2hex(random_bytes(32));
        $values = ['action' => 'fund_transfer', 'date' => '2026-01-01', 'from_fund' => '1', 'to_fund' => (string) $fund, 'amount' => '10', 'description' => 'Move designation'];
        $request = static fn (string $path, array $input) => $factory->createServerRequest('POST', 'http://localhost'.$path)->withHeader('X-OpenAccounts-Fetch', '1')->withHeader('X-OpenAccounts-Direct', '1')->withParsedBody($input);
        $input = ['csrf' => $_SESSION['csrf'], 'request_key' => $key, '_direct_key' => bin2hex(random_bytes(32))] + $values;
        self::assertSame(200, $app->handle($request('/money', $input), new Response())->getStatusCode());
        self::assertSame(200, $app->handle($request('/money', $input), new Response())->getStatusCode());
        $page = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response())->getBody();
        self::assertStringContainsString('Move designation', $page);
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM fund_transfers')->fetchColumn());
    }

    public function testExpenseReceiptsArePrivateValidatedAndRetrySafe(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $expense = $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-01', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $income = $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-02', 'Gift', '10', bin2hex(random_bytes(32)), 1);
        $path = tempnam(sys_get_temp_dir(), 'oa-receipt-');
        self::assertIsString($path);
        try {
            $image = imagecreatetruecolor(2, 2);
            self::assertNotFalse($image);
            self::assertTrue(imagepng($image, $path));
            imagedestroy($image);
            $png = file_get_contents($path);
            self::assertIsString($png);
            $app = $this->application();
            $factory = new ServerRequestFactory();
            $input = ['csrf' => $_SESSION['csrf'], 'action' => 'add_receipt', 'request_key' => bin2hex(random_bytes(32))];
            $upload = static fn () => new UploadedFile($path, 'receipt.png', 'image/png', (int) filesize($path));
            $request = static function (int $id) use ($factory, &$input, $upload) {
                return $factory->createServerRequest('POST', 'http://localhost/journals/'.$id)->withParsedBody($input)->withUploadedFiles(['receipt' => $upload()]);
            };
            self::assertSame(303, $app->handle($request($expense), new Response())->getStatusCode());
            self::assertSame(303, $app->handle($request($expense), new Response())->getStatusCode());
            self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM expense_receipts')->fetchColumn());
            $id = (int) $this->db->query('SELECT id FROM expense_receipts')->fetchColumn();
            $page = $app->handle($factory->createServerRequest('GET', 'http://localhost/journals/'.$expense), new Response());
            self::assertStringContainsString('href="/receipts/'.$id.'"', (string) $page->getBody());
            self::assertStringContainsString('PNG · '.strlen($png).' B', (string) $page->getBody());
            self::assertSame(strlen($png), (int) (new \OpenAccounts\Accounting\ExpenseReceipts($this->db))->forJournalOnly($expense)[0]['size_bytes']);
            $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/receipts/'.$id), new Response());
            self::assertSame('image/png', $response->getHeaderLine('Content-Type'));
            self::assertSame($png, (string) $response->getBody());
            $input['request_key'] = bin2hex(random_bytes(32));
            self::assertSame(303, $app->handle($request($income), new Response())->getStatusCode());
            self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM expense_receipts')->fetchColumn());
            $reader = $this->ledger->addUser(1, 'Reader', 'receipt-reader@example.test', 'fixture-password-only', 'reader');
            $_SESSION['user'] = $reader;
            self::assertSame(403, $app->handle($request($expense), new Response())->getStatusCode());
            $_SESSION['user'] = 1;
            file_put_contents($path, 'not an image');
            clearstatcache(true, $path);
            self::assertSame(400, $app->handle($request($expense), new Response())->getStatusCode());
            unset($_SESSION['user']);
            self::assertSame(303, $app->handle($factory->createServerRequest('GET', 'http://localhost/receipts/'.$id), new Response())->getStatusCode());
        } finally {
            unlink($path);
        }
    }

    public function testLanguageAndReceiptMigrationsPreserveExistingData(): void
    {
        RoleSchema::legacy($this->db);
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $expense = $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-01', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('ALTER TABLE expense_receipts DROP FOREIGN KEY receipt_removed_by_fk, DROP COLUMN removed_at, DROP COLUMN removed_by');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN interface_language');
        $this->db->exec('UPDATE installation SET schema_version = 10 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertTrue($this->installer->installed());
        self::assertSame('en', $this->db->query('SELECT interface_language FROM users WHERE id = 1')->fetchColumn());
        self::assertSame('Supplies', $this->ledger->journal($expense)['description']);
        $this->db->exec('UPDATE installation SET schema_version = 11 WHERE id = 1');
        $this->expectExceptionMessage('user language migration is incomplete');
        $this->installer->installed();
    }

    public function testProfileLanguageIsPerUserAndReaderCanChangeIt(): void
    {
        $reader = $this->ledger->addUser(1, 'Reader', 'language@example.test', 'fixture-password-only', 'reader');
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $home = $factory->createServerRequest('GET', 'http://localhost/');
        self::assertStringContainsString('lang="en"', (string) $app->handle($home, new Response())->getBody());
        $_SESSION['user'] = $reader;
        $post = $factory->createServerRequest('POST', 'http://localhost/profile')->withParsedBody([
            'csrf' => $_SESSION['csrf'], 'name' => 'Volunteer', 'language' => 'th',
        ]);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        $page = (string) $app->handle($home, new Response())->getBody();
        self::assertStringContainsString('lang="th"', $page);
        self::assertStringContainsString('หน้าหลัก', $page);
        foreach (['/money', '/activity', '/reports', '/profile'] as $path) {
            $response = $app->handle($factory->createServerRequest('GET', 'http://localhost'.$path), new Response());
            self::assertSame(200, $response->getStatusCode(), $path);
            self::assertStringContainsString('lang="th"', (string) $response->getBody());
        }
        self::assertSame('Volunteer', $this->db->query('SELECT name FROM users WHERE id = '.$reader)->fetchColumn());
        self::assertSame('en', $this->db->query('SELECT interface_language FROM users WHERE id = 1')->fetchColumn());
        $invalid = $app->handle($post->withParsedBody(['csrf' => $_SESSION['csrf'], 'name' => 'Volunteer', 'language' => 'xx']), new Response());
        self::assertSame(400, $invalid->getStatusCode());
        self::assertStringContainsString('ป้อนชื่อและเลือกภาษาที่มีให้ใช้', (string) $invalid->getBody());
        self::assertSame('th', $this->db->query('SELECT interface_language FROM users WHERE id = '.$reader)->fetchColumn());
        $_SESSION['user'] = 1;
        self::assertSame(303, $app->handle($post->withParsedBody(['csrf' => $_SESSION['csrf'], 'name' => 'Administrator', 'language' => 'th']), new Response())->getStatusCode());
        $bulk = $factory->createServerRequest('POST', 'http://localhost/money/bulk')->withHeader('X-OpenAccounts-Fetch', '1');
        $invalidRow = $app->handle($bulk->withParsedBody(['csrf' => $_SESSION['csrf'], 'entries' => '[null]']), new Response());
        self::assertSame(400, $invalidRow->getStatusCode());
        self::assertStringContainsString('แถว 1 ไม่ถูกต้อง', json_decode((string) $invalidRow->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);
        $invalidAccount = $app->handle($bulk->withParsedBody(['csrf' => $_SESSION['csrf'], 'entries' => '[{"date":"2026-01-01","amount":"1","account":""}]']), new Response());
        self::assertSame(400, $invalidAccount->getStatusCode());
        self::assertStringContainsString('แถว 1: เลือกบัญชีที่ถูกต้อง', json_decode((string) $invalidAccount->getBody(), true, 512, JSON_THROW_ON_ERROR)['error']);
    }

    public function testTransactionModalReceiptsAndFundTransfers(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $expense = $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-01', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $transfer = $this->ledger->transferFunds(1, 1, $fund, '2026-01-02', 'Designation', '1', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $detail = $app->handle($factory->createServerRequest('GET', 'http://localhost/transactions/journal/'.$expense), new Response());
        self::assertSame(200, $detail->getStatusCode());
        self::assertStringContainsString('Supplies', (string) $detail->getBody());
        self::assertStringContainsString('Checking', (string) $detail->getBody());
        self::assertStringContainsString('data-transaction-action', (string) $detail->getBody());
        self::assertStringContainsString('class="modal-summary"', (string) $detail->getBody());
        self::assertStringContainsString('data-receipt-upload', (string) $detail->getBody());
        self::assertStringContainsString('data-receipt-submit', (string) $detail->getBody());
        self::assertStringContainsString('Enable correction review', (string) $detail->getBody());
        $this->ledger->setCorrectionsEnabled(1, true);
        $editable = $this->application()->handle($factory->createServerRequest('GET', 'http://localhost/transactions/journal/'.$expense), new Response());
        self::assertStringContainsString('data-transaction-correction', (string) $editable->getBody());
        $detail = $app->handle($factory->createServerRequest('GET', 'http://localhost/transactions/fund_transfer/'.$transfer), new Response());
        self::assertSame(200, $detail->getStatusCode());
        self::assertStringContainsString('Missions', (string) $detail->getBody());
        $homeRequest = $factory->createServerRequest('GET', 'http://localhost/')->withQueryParams(['period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31']);
        $home = (string) $app->handle($homeRequest, new Response())->getBody();
        self::assertStringContainsString('Expenses missing receipts', $home);
        self::assertStringContainsString('data-transaction-url="/transactions/journal/'.$expense.'"', $home);
        $file = tempnam(sys_get_temp_dir(), 'oa-pdf-');
        self::assertIsString($file);
        try {
            file_put_contents($file, "%PDF-1.4\n%%EOF\n");
            $upload = new UploadedFile($file, 'receipt.pdf', 'application/pdf', (int) filesize($file));
            $input = ['csrf' => $_SESSION['csrf'], 'action' => 'add_receipt', 'request_key' => bin2hex(random_bytes(32))];
            $post = $factory->createServerRequest('POST', 'http://localhost/transactions/journal/'.$expense)->withHeader('X-OpenAccounts-Fetch', '1')->withParsedBody($input)->withUploadedFiles(['receipt' => $upload]);
            self::assertSame(200, $app->handle($post, new Response())->getStatusCode());
            $withReceipt = $app->handle($factory->createServerRequest('GET', 'http://localhost/transactions/journal/'.$expense), new Response());
            self::assertStringContainsString('receipt-pdf', (string) $withReceipt->getBody());
            self::assertStringContainsString('PDF · 15 B', (string) $withReceipt->getBody());
            self::assertStringContainsString('Remove this receipt?', (string) $withReceipt->getBody());
            $home = (string) $app->handle($homeRequest, new Response())->getBody();
            self::assertStringNotContainsString('Expenses missing receipts', $home);
            self::assertStringContainsString('Receipt attached', $home);
            self::assertSame(303, $app->handle($post->withoutHeader('X-OpenAccounts-Fetch'), new Response())->getStatusCode());
            $id = (int) $this->db->query('SELECT id FROM expense_receipts')->fetchColumn();
            $receipt = $app->handle($factory->createServerRequest('GET', 'http://localhost/receipts/'.$id), new Response());
            self::assertSame('application/pdf', $receipt->getHeaderLine('Content-Type'));
            self::assertStringContainsString('sandbox', $receipt->getHeaderLine('Content-Security-Policy'));
            $remove = $post->withParsedBody(['csrf' => $_SESSION['csrf'], 'action' => 'remove_receipt', 'receipt_id' => (string) $id]);
            self::assertSame(200, $app->handle($remove, new Response())->getStatusCode());
            self::assertSame(200, $app->handle($remove, new Response())->getStatusCode());
            self::assertSame(400, $app->handle($factory->createServerRequest('GET', 'http://localhost/receipts/'.$id), new Response())->getStatusCode());
            self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM expense_receipts WHERE removed_at IS NOT NULL')->fetchColumn());
            self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'expense.receipt_removed'")->fetchColumn());
        } finally {
            unlink($file);
        }
    }

    public function testMoneyEntryReceiptIsAtomicAndRetrySafe(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $file = tempnam(sys_get_temp_dir(), 'oa-entry-receipt-');
        self::assertIsString($file);
        try {
            file_put_contents($file, "%PDF-1.4\n%%EOF\n");
            $input = ['csrf' => $_SESSION['csrf'], 'action' => 'in', 'account' => (string) $account,
                'other' => (string) $this->accounts['4000'], 'fund' => '1', 'date' => '2026-01-01',
                'description' => 'Offering', 'amount' => '1,234.50', 'request_key' => bin2hex(random_bytes(32)),
                '_direct_key' => bin2hex(random_bytes(32))];
            $request = static function () use ($factory, &$input, $file) {
                return $factory->createServerRequest('POST', 'http://localhost/money')
                    ->withHeader('X-OpenAccounts-Fetch', '1')->withHeader('X-OpenAccounts-Direct', '1')
                    ->withParsedBody($input)->withUploadedFiles(['receipt' => new UploadedFile($file, 'receipt.pdf', 'application/pdf', (int) filesize($file))]);
            };
            self::assertSame(200, $app->handle($request(), new Response())->getStatusCode());
            self::assertSame(200, $app->handle($request(), new Response())->getStatusCode());
            self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
            self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM expense_receipts')->fetchColumn());
            $journal = (int) $this->db->query('SELECT id FROM journals')->fetchColumn();
            self::assertTrue((new ExpenseReceipts($this->db))->isAttachable($journal));
            file_put_contents($file, "%PDF-1.5\n%%EOF\n");
            self::assertSame(400, $app->handle($request(), new Response())->getStatusCode());
            $input['action'] = 'out';
            $input['other'] = (string) $this->accounts['5000'];
            $input['request_key'] = bin2hex(random_bytes(32));
            $input['_direct_key'] = bin2hex(random_bytes(32));
            file_put_contents($file, 'invalid');
            self::assertSame(400, $app->handle($request(), new Response())->getStatusCode());
            self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        } finally {
            unlink($file);
        }
    }

    public function testCorrectionReviewMustBeEnabledByAdministrator(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $entry = $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-01', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $detail = $factory->createServerRequest('GET', 'http://localhost/transactions/journal/'.$entry);
        self::assertStringNotContainsString('data-transaction-correction', (string) $app->handle($detail, new Response())->getBody());
        $settings = $factory->createServerRequest('POST', 'http://localhost/admin/modules')
            ->withParsedBody(['csrf' => $_SESSION['csrf'], 'corrections_enabled' => '1']);
        self::assertSame(303, $app->handle($settings, new Response())->getStatusCode());
        self::assertStringContainsString('data-transaction-correction', (string) $app->handle($detail, new Response())->getBody());
        $this->ledger->setCorrectionsEnabled(1, false);
        $request = $factory->createServerRequest('GET', 'http://localhost/corrections/new/journal/'.$entry);
        self::assertSame(400, $app->handle($request, new Response())->getStatusCode());
    }

    public function testStartingBalancesCanBeRecordedAfterActivityPerFund(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $missions = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-10', 'Gift', '5', bin2hex(random_bytes(32)), 1);
        $key = bin2hex(random_bytes(32));
        $opening = $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2026-01-01', 'Starting balance', '100', $key, 1);
        self::assertSame($opening, $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2026-01-01', 'Starting balance', '100', $key, 1));
        $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2026-01-02', 'Missions starting balance', '20', bin2hex(random_bytes(32)), $missions);
        self::assertTrue(BigDecimal::of($this->ledger->moneyAccounts('2026-01-02')[0]['balance'])->isEqualTo('120'));
        self::assertTrue(BigDecimal::of($this->ledger->moneyAccounts()[0]['balance'])->isEqualTo('125'));
        try {
            $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2026-01-01', 'Duplicate', '100', bin2hex(random_bytes(32)), 1);
            self::fail('A fund must not have two unreversed starting balances.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('already been recorded', $e->getMessage());
        }
        $this->ledger->reverse(1, $opening, '2026-01-11', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2026-01-01', 'Replacement', '80', bin2hex(random_bytes(32)), 1);
        self::assertTrue(BigDecimal::of($this->ledger->moneyAccounts()[0]['balance'])->isEqualTo('105'));
        $lockedFund = $this->ledger->addFund(1, 'Locked', bin2hex(random_bytes(32)), $account);
        $this->ledger->period(1, '2025-12-01', '2025-12-31', true);
        try {
            $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2025-12-31', 'Locked opening', '1', bin2hex(random_bytes(32)), $lockedFund);
            self::fail('A starting balance must respect locked periods.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        }
    }

    public function testCorrectionRequiresAnotherUserAndPreservesFundAndHistory(): void
    {
        $this->ledger->setCorrectionsEnabled(1, true);
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $reviewer = $this->ledger->addUser(1, 'Reviewer', 'reviewer@example.test', 'fixture-password-only', 'accountant');
        $entry = $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-01', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $this->db->prepare("INSERT INTO expense_receipts (journal_id, media_type, image_data, sha256, request_key, created_by) VALUES (?, 'image/png', ?, ?, ?, 1)")
            ->execute([$entry, 'receipt bytes', hash('sha256', 'receipt bytes'), bin2hex(random_bytes(32))]);
        $receiptId = (int) $this->db->lastInsertId();
        $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-10', 'Later', '100', bin2hex(random_bytes(32)), 1);
        $original = $this->ledger->correctionTarget('journal', $entry);
        $lines = [];
        foreach ($original['lines'] as $line) {
            $item = $this->line((int) $line['account_id'], $line['side'], '15');
            if ($line['is_money']) {
                $item['fund'] = $fund;
            }
            $lines[] = $item;
        }
        $proposal = ['date' => '2026-01-02', 'description' => 'Corrected supplies', 'lines' => $lines];
        $key = bin2hex(random_bytes(32));
        $request = $this->ledger->requestCorrection(1, 'journal', $entry, $proposal, 'Wrong amount and fund', $key);
        self::assertSame($request, $this->ledger->requestCorrection(1, 'journal', $entry, $proposal, 'Wrong amount and fund', $key));
        try {
            $this->ledger->reviewCorrection(1, $request, true);
            self::fail('Self-approval must be denied.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('different', $e->getMessage());
        }
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $this->ledger->reviewCorrection($reviewer, $request, true);
        $this->ledger->reviewCorrection($reviewer, $request, true);
        $row = $this->db->query('SELECT * FROM correction_requests WHERE id = '.$request)->fetch();
        self::assertSame('approved', $row['status']);
        self::assertSame($entry, (int) $this->ledger->journal((int) $row['reversal_id'])['reversal_of']);
        self::assertSame('Supplies', $this->ledger->journal($entry)['description']);
        self::assertSame('Corrected supplies', $this->ledger->journal((int) $row['replacement_id'])['description']);
        self::assertSame($fund, (int) $this->db->query('SELECT fund_id FROM journal_account_funds WHERE journal_id = '.(int) $row['replacement_id'])->fetchColumn());
        self::assertSame($receiptId, (int) (new ExpenseReceipts($this->db))->forJournal((int) $row['replacement_id'])[0]['id']);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $activity = $factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams(['month' => '2026-01', 'receipt' => 'with']);
        $html = (string) $app->handle($activity, new Response())->getBody();
        self::assertStringContainsString('Corrected supplies', $html);
        self::assertStringContainsString('Receipt attached', $html);
        self::assertStringNotContainsString('Later</a>', $html);
        self::assertSame(4, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $balances = array_column((new Reports($this->db))->fundBalances('2026-12-31'), 'balance', 'id');
        self::assertTrue(BigDecimal::of($balances[$fund])->isEqualTo('-15'));
        self::assertTrue(BigDecimal::of($balances[1])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of((new Reports($this->db))->funds('2026-01-01', '2026-12-31')['difference'])->isZero());
    }

    public function testFundCorrectionRollsBackOnLockedOriginalAndRetriesSafely(): void
    {
        $this->ledger->setCorrectionsEnabled(1, true);
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $reviewer = $this->ledger->addUser(1, 'Reviewer', 'reviewer@example.test', 'fixture-password-only', 'accountant');
        $transfer = $this->ledger->transferFunds(1, 1, $fund, '2026-01-01', 'Original', '10', bin2hex(random_bytes(32)));
        $proposal = ['date' => '2026-02-01', 'description' => 'Corrected', 'from' => 1, 'to' => $fund, 'amount' => '20'];
        $request = $this->ledger->requestCorrection(1, 'fund_transfer', $transfer, $proposal, 'Wrong amount', bin2hex(random_bytes(32)));
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        try {
            $this->ledger->reviewCorrection($reviewer, $request, true);
            self::fail('A locked original period must prevent its reversal.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        }

        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM fund_transfers')->fetchColumn());
        self::assertSame('pending', $this->db->query('SELECT status FROM correction_requests WHERE id = '.$request)->fetchColumn());
        $this->ledger->period(1, '2026-01-01', '2026-01-31', false);
        $this->ledger->reviewCorrection($reviewer, $request, true);
        $this->ledger->reviewCorrection($reviewer, $request, true);
        self::assertSame(3, (int) $this->db->query('SELECT COUNT(*) FROM fund_transfers')->fetchColumn());
        $balances = array_column((new Reports($this->db))->fundBalances('2026-12-31'), 'balance', 'id');
        self::assertTrue(BigDecimal::of($balances[$fund])->isEqualTo('20'));
    }

    public function testCorrectedStartingBalanceStillPreventsDuplicates(): void
    {
        $this->ledger->setCorrectionsEnabled(1, true);
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $reviewer = $this->ledger->addUser(1, 'Reviewer', 'reviewer@example.test', 'fixture-password-only', 'accountant');
        $entry = $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2026-01-01', 'Starting balance', '10', bin2hex(random_bytes(32)), 1);
        $original = $this->ledger->correctionTarget('journal', $entry);
        $lines = [];
        foreach ($original['lines'] as $line) {
            $item = $this->line((int) $line['account_id'], $line['side'], '12');
            if ($line['is_money']) {
                $item['fund'] = 1;
            }
            $lines[] = $item;
        }
        $request = $this->ledger->requestCorrection(1, 'journal', $entry, ['date' => '2026-01-01', 'description' => 'Corrected starting balance', 'lines' => $lines], 'Incorrect amount', bin2hex(random_bytes(32)));
        $this->ledger->reviewCorrection($reviewer, $request, true);
        $this->expectExceptionMessage('already been recorded');
        $this->ledger->recordMoney(1, 'opening', $account, $this->accounts['3000'], '2026-01-01', 'Duplicate', '5', bin2hex(random_bytes(32)), 1);
    }

    public function testCorrectionRejectsStaleEntriesAndUnauthorizedReviewers(): void
    {
        $this->ledger->setCorrectionsEnabled(1, true);
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $reviewer = $this->ledger->addUser(1, 'Reviewer', 'reviewer@example.test', 'fixture-password-only', 'accountant');
        $reader = $this->ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-password-only', 'reader');
        $entry = $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-01', 'Gift', '10', bin2hex(random_bytes(32)), 1);
        $lines = [];
        foreach ($this->ledger->correctionTarget('journal', $entry)['lines'] as $line) {
            $item = $this->line((int) $line['account_id'], $line['side'], '12');
            if ($line['is_money']) {
                $item['fund'] = 1;
            }
            $lines[] = $item;
        }
        $request = $this->ledger->requestCorrection(1, 'journal', $entry, ['date' => '2026-01-01', 'description' => 'Corrected', 'lines' => $lines], 'Incorrect amount', bin2hex(random_bytes(32)));
        try {
            $this->ledger->reviewCorrection($reader, $request, true);
            self::fail('Readers cannot approve corrections.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
        $this->ledger->reverse(1, $entry, '2026-01-01', bin2hex(random_bytes(32)));
        try {
            $this->ledger->reviewCorrection($reviewer, $request, true);
            self::fail('An entry reversed after the request cannot be corrected.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('cannot be corrected', $e->getMessage());
        }
        self::assertSame('pending', $this->db->query('SELECT status FROM correction_requests WHERE id = '.$request)->fetchColumn());
        self::assertSame(2, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $this->ledger->reviewCorrection($reviewer, $request, false);
        self::assertSame('rejected', $this->db->query('SELECT status FROM correction_requests WHERE id = '.$request)->fetchColumn());
    }

    public function testCorrectionMigrationDetectsPartialUpgrade(): void
    {
        $this->db->exec('DROP TABLE correction_requests');
        $this->expectExceptionMessage('correction migration is incomplete');
        $this->installer->installed();
    }

    public function testCorrectionHttpRequestAndIndependentReview(): void
    {
        $this->ledger->setCorrectionsEnabled(1, true);
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $reviewer = $this->ledger->addUser(1, 'Reviewer', 'reviewer@example.test', 'fixture-password-only', 'accountant');
        $entry = $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-01', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $path = '/corrections/new/journal/'.$entry;
        $page = $app->handle($factory->createServerRequest('GET', 'http://localhost'.$path), new Response());
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Request a correction', (string) $page->getBody());
        $target = $this->ledger->correctionTarget('journal', $entry);
        $lines = [];
        foreach ($target['lines'] as $line) {
            $lines[] = ['account' => (string) $line['account_id'], 'fund' => (string) ($line['fund_id'] ?? '')];
        }
        $input = ['csrf' => $_SESSION['csrf'], 'request_key' => bin2hex(random_bytes(32)), 'date' => '2026-01-02', 'description' => 'New supplies', 'amount' => '12', 'reason' => 'Incorrect amount', 'lines' => $lines];
        $result = $app->handle($factory->createServerRequest('POST', 'http://localhost'.$path)->withParsedBody($input), new Response());
        self::assertSame(303, $result->getStatusCode());
        $reviewPath = $result->getHeaderLine('Location');
        $review = $app->handle($factory->createServerRequest('GET', 'http://localhost'.$reviewPath), new Response());
        self::assertSame(200, $review->getStatusCode());
        self::assertStringContainsString('Incorrect amount', (string) $review->getBody());
        self::assertStringNotContainsString('Approve correction</button>', (string) $review->getBody());
        $_SESSION['user'] = $reviewer;
        $review = $app->handle($factory->createServerRequest('GET', 'http://localhost'.$reviewPath), new Response());
        self::assertSame(200, $review->getStatusCode());
        self::assertStringContainsString('Approve correction</button>', (string) $review->getBody());
        $approved = $app->handle($factory->createServerRequest('POST', 'http://localhost'.$reviewPath)->withParsedBody(['csrf' => $_SESSION['csrf'], 'action' => 'approve']), new Response());
        self::assertSame(303, $approved->getStatusCode());
    }

    public function testMoneyTransactionsRespectLocksPermissionsAndValidation(): void
    {
        $first = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'opening', $first, $this->accounts['3000'], '2025-12-31', 'Starting balance', '10', bin2hex(random_bytes(32)));
        try {
            $this->ledger->recordMoney(1, 'opening', $first, $this->accounts['3000'], '2025-12-31', 'Again', '10', bin2hex(random_bytes(32)));
            self::fail('Starting balance must not be added twice.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('already been recorded', $e->getMessage());
        }
        try {
            $this->ledger->recordMoney(1, 'transfer', $first, $first, '2026-01-01', 'Move', '10', bin2hex(random_bytes(32)));
            self::fail('Self transfers must be rejected.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('different accounts', $e->getMessage());
        }
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        try {
            $this->ledger->recordMoney(1, 'in', $first, $this->accounts['4000'], '2026-01-01', 'Sale', '10', bin2hex(random_bytes(32)));
            self::fail('Locked periods must block money transactions.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        }
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $reader = $this->ledger->addUser(1, 'Reader', 'money-reader@example.test', 'fixture-password-only', 'reader');
        $this->expectException(AccountingError::class);
        $this->ledger->addMoneyAccount($reader, 'Denied', bin2hex(random_bytes(32)));
    }

    public function testMoneyScreenSupportsSimpleEntryAndReadOnlyUsers(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $page = $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response());
        self::assertSame(200, $page->getStatusCode());
        self::assertStringContainsString('Accounts show where money sits.', (string) $page->getBody());
        self::assertStringNotContainsString('data-open-dialog="money-add_account"', (string) $page->getBody());
        self::assertStringNotContainsString('data-open-dialog="money-add_fund"', (string) $page->getBody());
        $setup = $app->handle($factory->createServerRequest('GET', 'http://localhost/admin/money'), new Response());
        self::assertStringContainsString('data-open-dialog="money-add_account"', (string) $setup->getBody());
        self::assertStringContainsString('data-open-dialog="money-add_fund"', (string) $setup->getBody());
        $post = $factory->createServerRequest('POST', 'http://localhost/admin/money')->withParsedBody(['csrf' => $_SESSION['csrf'], 'action' => 'add_account', 'name' => 'Checking', 'request_key' => bin2hex(random_bytes(32))]);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        $page = $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response());
        self::assertStringContainsString('Money in', (string) $page->getBody());
        self::assertStringContainsString('Checking', (string) $page->getBody());
        $_SESSION['user'] = $this->ledger->addUser(1, 'Reader', 'money-http-reader@example.test', 'fixture-password-only', 'reader');
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
    }

    public function testTransferModalUsesCurrentBalancesAndAvailableTransferTypes(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $missions = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $checking);
        $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '2020-01-01', 'Current', '10', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '9999-12-30', 'Future', '50', bin2hex(random_bytes(32)));
        $app = $this->application();
        $get = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/money');
        $html = (string) $app->handle($get, new Response())->getBody();
        self::assertStringContainsString('data-segment-target="transfer-accounts-panel" disabled', $html);
        self::assertStringContainsString('role="tooltip" id="transfer-account-hint">Add a second bank or cash account', $html);
        self::assertStringContainsString('data-balance="$10.00"', $html);
        self::assertStringContainsString('data-same-account', $html);
        self::assertStringContainsString('value="'.$missions.'" data-account="'.$checking.'"', $html);
        self::assertStringContainsString('data-transfer-form', $html);
        self::assertStringContainsString('Save Transfer', $html);
        $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $html = (string) $app->handle($get, new Response())->getBody();
        self::assertStringContainsString('id="transfer-accounts-panel" role="tabpanel"', $html);
        self::assertStringContainsString('name="to_fund" data-fund-account="other"', $html);
        self::assertStringContainsString('data-segment-target="transfer-accounts-panel"  tabindex="-1"', $html);
    }

    public function testOnlyAdministratorsCanSetUpAccountsAndFunds(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $accountant = $this->ledger->addUser(1, 'Accountant', 'money-accountant@example.test', 'fixture-password-only', 'accountant');
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $_SESSION['user'] = $accountant;
        self::assertSame(403, $app->handle($factory->createServerRequest('GET', 'http://localhost/admin/money'), new Response())->getStatusCode());
        foreach (['add_account', 'add_fund'] as $action) {
            $input = ['csrf' => $_SESSION['csrf'], 'action' => $action, 'name' => 'Denied', 'request_key' => bin2hex(random_bytes(32))];
            foreach (['/admin/money', '/money'] as $path) {
                self::assertSame(403, $app->handle($factory->createServerRequest('POST', 'http://localhost'.$path)->withParsedBody($input), new Response())->getStatusCode());
            }
            try {
                if ($action === 'add_account') {
                    $this->ledger->addMoneyAccount($accountant, 'Denied', bin2hex(random_bytes(32)));
                } else {
                    $this->ledger->addFund($accountant, 'Denied', bin2hex(random_bytes(32)));
                }
                self::fail('Accountants cannot create money accounts or funds.');
            } catch (AccountingError $e) {
                self::assertStringContainsString('permission', $e->getMessage());
            }
        }
        $input = ['csrf' => $_SESSION['csrf'], 'action' => 'in', 'account' => (string) $account, 'other' => (string) $this->accounts['4000'], 'fund' => '1', 'date' => '2026-01-02', 'description' => 'Income', 'amount' => '10', 'request_key' => bin2hex(random_bytes(32))];
        self::assertSame(303, $app->handle($factory->createServerRequest('POST', 'http://localhost/money')->withParsedBody($input), new Response())->getStatusCode());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
    }

    public function testMoneyMigrationPreservesExistingRecords(): void
    {
        RoleSchema::legacy($this->db);
        $journal = $this->posted([$this->line($this->accounts['1000'], 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '10')]);
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('DROP TABLE correction_requests, expense_receipts, money_batches, money_conversions');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->db->exec('DROP TABLE journal_account_funds');
        $this->db->exec('DROP TABLE fund_transfers');
        $this->db->exec('DROP TABLE money_drafts');
        $this->db->exec('DROP TABLE journal_funds');
        $this->db->exec('DROP TABLE funds');
        $this->db->exec('ALTER TABLE company DROP COLUMN experience_mode, DROP COLUMN foreign_currency_enabled');
        $this->db->exec('DROP TABLE money_accounts');
        $this->db->exec('UPDATE installation SET schema_version = 2 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        $app = $this->application();
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/money');
        self::assertSame(503, $app->handle($request, new Response())->getStatusCode());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame(22, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        self::assertSame('posted', $this->ledger->journal($journal)['status']);
        self::assertSame(200, $app->handle($request, new Response())->getStatusCode());
    }

    public function testMoneyFetchReportsOnlyKnownInvalidField(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $input = ['csrf' => $_SESSION['csrf'], 'action' => 'in', 'account' => (string) $account, 'other' => (string) $this->accounts['4000'], 'date' => '2026-01-01', 'description' => 'Test', 'amount' => '0', 'request_key' => bin2hex(random_bytes(32))];
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/money')->withHeader('X-OpenAccounts-Fetch', '1');
        $app = $this->application();
        $response = $app->handle($request->withParsedBody($input), new Response());
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('amount', json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['field']);
        $input['amount'] = '10';
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        $response = $app->handle($request->withParsedBody($input), new Response());
        self::assertSame(400, $response->getStatusCode());
        $error = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertNull($error['field']);
        self::assertStringContainsString('locked', $error['error']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
    }

    public function testLegacyUncommittedEntriesRemainPrivateAndReadOnly(): void
    {
        $this->db->prepare('INSERT INTO money_drafts (user_id, kind, revision, request_key, values_json, pending) VALUES (1, ?, ?, ?, ?, 0)')
            ->execute(['money-in', str_repeat('a', 64), str_repeat('b', 64), '{"description":"Private entry"}']);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $get = $factory->createServerRequest('GET', 'http://localhost/recovery');
        self::assertStringContainsString('Private entry', (string) $app->handle($get, new Response())->getBody());
        $home = $factory->createServerRequest('GET', 'http://localhost/');
        $html = (string) $app->handle($home, new Response())->getBody();
        self::assertStringContainsString('Previously unsaved information is available to review.', $html);
        self::assertStringContainsString('data-dismiss-alert', $html);
        $other = $this->ledger->addUser(1, 'Other', 'recovery@example.test', 'fixture-password-only', 'accountant');
        $_SESSION['user'] = $other;
        self::assertStringNotContainsString('Private entry', (string) $app->handle($get, new Response())->getBody());
        self::assertStringNotContainsString('Previously unsaved information is available to review.', (string) $app->handle($home, new Response())->getBody());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM money_drafts')->fetchColumn());
    }

    public function testDirectUserSaveDoesNotStoreFormValuesAndCannotBeReplayedWithOtherValues(): void
    {
        $app = $this->application();
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/users')
            ->withHeader('X-OpenAccounts-Fetch', '1')->withHeader('X-OpenAccounts-Direct', '1');
        $input = ['csrf' => $_SESSION['csrf'], '_direct_key' => bin2hex(random_bytes(32)), 'name' => 'New user',
            'email' => 'direct-user@example.test', 'password' => 'fixture-secret-password', 'role' => 'reader'];
        self::assertSame(200, $app->handle($request->withParsedBody($input), new Response())->getStatusCode());
        self::assertSame(200, $app->handle($request->withParsedBody($input), new Response())->getStatusCode());
        self::assertSame(400, $app->handle($request->withParsedBody(array_replace($input, ['password' => 'other-secret-password'])), new Response())->getStatusCode());
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM users WHERE email = 'direct-user@example.test'")->fetchColumn());
        $details = (string) $this->db->query("SELECT details FROM audit_events WHERE action = 'direct.save'")->fetchColumn();
        self::assertStringNotContainsString('fixture-secret-password', $details);
        self::assertStringNotContainsString('direct-user@example.test', $details);
    }

    public function testDirectSettingsSaveIsAtomicRetryableAndChecksPermissions(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $send = static fn (array $body) => $factory->createServerRequest('POST', 'http://localhost/settings')
            ->withHeader('X-OpenAccounts-Fetch', '1')->withHeader('X-OpenAccounts-Direct', '1')->withParsedBody($body);
        $input = ['csrf' => $_SESSION['csrf'], '_direct_key' => bin2hex(random_bytes(32)), 'name' => 'Saved organization',
            'base_currency' => 'USD', 'locale' => 'en', 'timezone' => 'UTC', 'fiscal_start' => '01-01'];
        self::assertSame(200, $app->handle($send($input), new Response())->getStatusCode());
        self::assertSame(200, $app->handle($send($input), new Response())->getStatusCode());
        self::assertSame('Saved organization', $this->ledger->company()['name']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'company.updated'")->fetchColumn());
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM money_drafts')->fetchColumn());
        self::assertSame(400, $app->handle($send(array_replace($input, ['name' => 'Different'])), new Response())->getStatusCode());
        $invalid = array_replace($input, ['_direct_key' => bin2hex(random_bytes(32)), 'timezone' => 'Invalid/Timezone']);
        $response = $app->handle($send($invalid), new Response());
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('timezone', json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['field']);
        self::assertSame('Saved organization', $this->ledger->company()['name']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'direct.save'")->fetchColumn());
        $_SESSION['user'] = $this->ledger->addUser(1, 'Accountant', 'direct@example.test', 'fixture-password-only', 'accountant');
        self::assertSame(403, $app->handle($send($input), new Response())->getStatusCode());
    }

    public function testOrganizationDateSettingsControlEntryAndDisplay(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $settings = ['csrf' => $_SESSION['csrf'], 'name' => 'Fixture company', 'base_currency' => 'USD', 'locale' => 'en',
            'timezone' => 'Asia/Bangkok', 'fiscal_start' => '01-01', 'date_format' => 'dmy', 'time_format' => '12h'];
        self::assertSame(303, $app->handle($factory->createServerRequest('POST', 'http://localhost/settings')->withParsedBody($settings), new Response())->getStatusCode());
        self::assertSame('dmy', $this->ledger->company()['date_format']);
        $input = ['csrf' => $_SESSION['csrf'], 'action' => 'in', 'account' => (string) $account, 'other' => (string) $this->accounts['4000'],
            'fund' => '1', 'date' => '2026-10-12', '_date_format' => 'dmy', 'description' => 'Dated gift', 'amount' => '10', 'request_key' => bin2hex(random_bytes(32))];
        $post = $factory->createServerRequest('POST', 'http://localhost/money')->withParsedBody($input);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        self::assertSame('2026-10-12', $this->db->query("SELECT entry_date FROM journals WHERE description = 'Dated gift'")->fetchColumn());
        $page = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response())->getBody();
        self::assertStringContainsString('12/10/2026', $page);
        self::assertStringContainsString('type="date" name="date"', $page);
        self::assertStringNotContainsString('data-date-picker', $page);
        $invalid = $post->withHeader('X-OpenAccounts-Fetch', '1')->withParsedBody(array_replace($input, ['date' => '2026-02-31', 'request_key' => bin2hex(random_bytes(32))]));
        $response = $app->handle($invalid, new Response());
        self::assertSame(400, $response->getStatusCode());
        self::assertSame('date', json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR)['field']);
        self::assertSame(303, $app->handle($factory->createServerRequest('POST', 'http://localhost/settings')->withParsedBody(array_replace($settings, ['date_format' => 'mdy'])), new Response())->getStatusCode());
        $stale = $app->handle($post->withHeader('X-OpenAccounts-Fetch', '1'), new Response());
        self::assertSame(400, $stale->getStatusCode());
        self::assertStringContainsString('format changed', (string) $stale->getBody());
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM journals WHERE description = 'Dated gift'")->fetchColumn());
    }

    public function testDateFormatMigrationPreservesDataAndRejectsPartialUpgrade(): void
    {
        RoleSchema::legacy($this->db);
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('ALTER TABLE company DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('UPDATE installation SET schema_version = 13 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame('Fixture company', $this->ledger->company()['name']);
        self::assertSame('ymd', $this->ledger->company()['date_format']);
        self::assertSame('24h', $this->ledger->company()['time_format']);
        $this->db->exec('ALTER TABLE company DROP COLUMN time_format');
        $this->expectExceptionMessage('date and time settings migration is incomplete');
        $this->installer->installed();
    }

    public function testNestedLedgerWriteRollsBackWithOuterTransaction(): void
    {
        $before = $this->ledger->company()['name'];
        try {
            Database::transaction($this->db, function (): void {
                $this->ledger->settings(1, ['name' => 'Must roll back', 'base_currency' => 'USD', 'locale' => 'en', 'timezone' => 'UTC', 'fiscal_start' => '01-01']);
                throw new \RuntimeException('Simulated later failure');
            });
            self::fail('The outer transaction should fail.');
        } catch (\RuntimeException $e) {
            self::assertSame('Simulated later failure', $e->getMessage());
        }
        self::assertSame($before, $this->ledger->company()['name']);
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'company.updated'")->fetchColumn());
    }

    public function testDraftMigrationDetectsPartialUpgrade(): void
    {
        RoleSchema::legacy($this->db);
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('DROP TABLE correction_requests, expense_receipts, money_batches, money_conversions');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->db->exec('DROP TABLE journal_account_funds');
        $this->db->exec('ALTER TABLE funds DROP FOREIGN KEY funds_money_account_fk, DROP INDEX fund_account_name, DROP COLUMN account_id, DROP COLUMN is_default, ADD UNIQUE KEY name (name)');
        $this->db->exec('DROP TABLE fund_transfers');
        $this->db->exec('ALTER TABLE funds DROP COLUMN active');
        $this->db->exec('DROP TABLE money_drafts');
        $this->db->exec('UPDATE installation SET schema_version = 5 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        $migration = require dirname(__DIR__, 2).'/database/migrations/006_server_drafts.php';
        $migration($this->db);
        try {
            $this->installer->installed();
            self::fail('A partial draft migration must not be accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('migration is incomplete', $e->getMessage());
        }
        $this->db->exec('DROP TABLE money_drafts');
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertTrue($this->installer->installed());
    }

    public function testFundsReconcileAcrossTransfersReversalsAndHistoricalActivity(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)), 'bank');
        $cash = $this->ledger->addMoneyAccount(1, 'Cash box', bin2hex(random_bytes(32)));
        $gifts = $this->ledger->addMoneyAccount(1, 'Gift account', bin2hex(random_bytes(32)));
        $fundKey = bin2hex(random_bytes(32));
        $missions = $this->ledger->addFund(1, 'Missions', $fundKey, $gifts);
        self::assertSame($missions, $this->ledger->addFund(1, 'Missions', $fundKey, $gifts));
        $checkingMissions = $this->ledger->addFund(1, 'Checking Missions', bin2hex(random_bytes(32)), $checking);
        $this->ledger->recordMoney(1, 'opening', $checking, $this->accounts['3000'], '2026-01-01', 'Opening', '100', bin2hex(random_bytes(32)));
        $key = bin2hex(random_bytes(32));
        $gift = $this->ledger->recordMoney(1, 'in', $gifts, $this->accounts['4000'], '2026-01-02', 'Gift', '50', $key, $missions);
        self::assertSame($gift, $this->ledger->recordMoney(1, 'in', $gifts, $this->accounts['4000'], '2026-01-02', 'Gift', '50', $key, $missions));
        $this->ledger->recordMoney(1, 'out', $checking, $this->accounts['5000'], '2026-01-03', 'Supplies', '20', bin2hex(random_bytes(32)), $checkingMissions);
        $this->ledger->recordMoney(1, 'transfer', $checking, $cash, '2026-01-04', 'Move', '25', bin2hex(random_bytes(32)));
        $this->ledger->reverse(1, $gift, '2026-02-01', bin2hex(random_bytes(32)));
        $report = (new Reports($this->db))->funds('2026-01-01', '2026-12-31');
        $balances = array_column($report['funds'], 'balance', 'id');
        self::assertTrue(BigDecimal::of($balances[$missions])->isZero());
        self::assertTrue(BigDecimal::of($balances[$checkingMissions])->isEqualTo('-20'));
        self::assertTrue(BigDecimal::of($report['bank_total'])->isEqualTo('80'));
        self::assertTrue(BigDecimal::of($report['fund_total'])->isEqualTo('80'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
        $monthly = [];
        foreach ($report['months'] as $row) {
            $monthly[$row['month']]['income'] = ($monthly[$row['month']]['income'] ?? BigDecimal::zero())->plus($row['income']);
            $monthly[$row['month']]['expenses'] = ($monthly[$row['month']]['expenses'] ?? BigDecimal::zero())->plus($row['expenses']);
        }
        self::assertTrue($monthly['2026-01']['income']->isEqualTo('50'));
        self::assertTrue($monthly['2026-01']['expenses']->isEqualTo('20'));
        self::assertTrue($monthly['2026-02']['income']->isEqualTo('-50'));
        $january = (new Reports($this->db))->funds('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($january['bank_total'])->isEqualTo('130'));
        self::assertTrue(BigDecimal::of($january['difference'])->isZero());
        try {
            $this->ledger->recordMoney(1, 'in', $gifts, $this->accounts['4000'], '2026-01-02', 'Gift', '50', $key, 1);
            self::fail('A request key must not be reused for a different fund.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('different journal data', $e->getMessage());
        }
    }

    public function testFundMigrationAssignsExistingActivityToGeneral(): void
    {
        RoleSchema::legacy($this->db);
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '2026-01-01', 'Older gift', '25', bin2hex(random_bytes(32)));
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('DROP TABLE correction_requests, expense_receipts, money_batches, money_conversions');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->db->exec('DROP TABLE journal_account_funds');
        $this->db->exec('DROP TABLE fund_transfers');
        $this->db->exec('DROP TABLE money_drafts');
        $this->db->exec('DROP TABLE journal_funds');
        $this->db->exec('DROP TABLE funds');
        $this->db->exec('ALTER TABLE money_accounts DROP COLUMN account_type');
        $this->db->exec('UPDATE installation SET schema_version = 4 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        $this->db->exec("ALTER TABLE money_accounts ADD COLUMN account_type VARCHAR(16) NOT NULL DEFAULT 'other'");
        try {
            $this->installer->installed();
            self::fail('A partial fund migration must not be accepted as version 4.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Unsupported schema version', $e->getMessage());
        }
        $this->db->exec('ALTER TABLE money_accounts DROP COLUMN account_type');
        $app = $this->application();
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/money');
        self::assertStringContainsString('Funds need a database update', (string) $app->handle($request, new Response())->getBody());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        $report = (new Reports($this->db))->funds('2026-01-01', '2026-12-31');
        self::assertTrue(BigDecimal::of($report['funds'][0]['balance'])->isEqualTo('25'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
    }

    public function testAccountFundMigrationSplitsLegacyUsageAndPreservesBalances(): void
    {
        RoleSchema::legacy($this->db);
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('DROP TABLE correction_requests, expense_receipts, money_batches, money_conversions, journal_account_funds');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->db->exec('DELETE FROM funds WHERE id <> 1');
        $this->db->exec('ALTER TABLE funds DROP FOREIGN KEY funds_money_account_fk, DROP INDEX fund_account_name, DROP COLUMN account_id, DROP COLUMN is_default, ADD UNIQUE KEY name (name)');
        $this->db->exec('UPDATE installation SET schema_version = 7 WHERE id = 1');
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)));
        $gift = $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '2026-01-01', 'Gift', '40', bin2hex(random_bytes(32)), $fund);
        $this->ledger->recordMoney(1, 'in', $savings, $this->accounts['4000'], '2026-01-02', 'Gift', '25', bin2hex(random_bytes(32)), $fund);
        $this->ledger->reverse(1, $gift, '2026-01-03', bin2hex(random_bytes(32)));
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        $funds = array_values(array_filter((new Reports($this->db))->fundBalances('2026-12-31'), static fn (array $row): bool => $row['name'] === 'Missions'));
        self::assertCount(2, $funds);
        $balances = array_column($funds, 'balance', 'account_id');
        self::assertTrue(BigDecimal::of($balances[$checking])->isZero());
        self::assertTrue(BigDecimal::of($balances[$savings])->isEqualTo('25'));
        self::assertTrue(BigDecimal::of((new Reports($this->db))->funds('2026-01-01', '2026-12-31')['difference'])->isZero());
    }

    public function testMonthlyReportDoesNotGuessFundForMultiAccountJournal(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $this->posted([
            $this->line($checking, 'debit', '10'),
            $this->line($savings, 'debit', '20'),
            $this->line($this->accounts['4000'], 'credit', '30'),
        ]);
        $monthly = (new Reports($this->db))->funds('2026-01-01', '2026-12-31')['months'];
        self::assertCount(1, $monthly);
        self::assertSame('Unassigned (ambiguous or non-cash)', $monthly[0]['fund']);
        self::assertTrue(BigDecimal::of($monthly[0]['income'])->isEqualTo('30'));
    }

    public function testAccountFundMigrationRejectsAmbiguousLegacyTransfersBeforeSchemaChanges(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('DROP TABLE correction_requests, expense_receipts, money_batches, money_conversions, journal_account_funds');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->db->exec('DELETE FROM funds WHERE id <> 1');
        $this->db->exec('ALTER TABLE funds DROP FOREIGN KEY funds_money_account_fk, DROP INDEX fund_account_name, DROP COLUMN account_id, DROP COLUMN is_default, ADD UNIQUE KEY name (name)');
        $this->db->exec('UPDATE installation SET schema_version = 7 WHERE id = 1');
        $missions = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '2026-01-01', 'Gift', '10', bin2hex(random_bytes(32)), $missions);
        $this->ledger->recordMoney(1, 'in', $savings, $this->accounts['4000'], '2026-01-02', 'Gift', '10', bin2hex(random_bytes(32)), $missions);
        $this->ledger->transferFunds(1, $missions, 1, '2026-01-03', 'Designation', '1', bin2hex(random_bytes(32)));
        try {
            Migrations::run($this->db, dirname(__DIR__, 2).'/database');
            self::fail('An ambiguous legacy transfer must prevent migration.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('cannot be assigned', $e->getMessage());
        }
        self::assertSame(7, (int) $this->db->query('SELECT schema_version FROM installation')->fetchColumn());
        self::assertSame(0, (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'funds' AND column_name = 'account_id'")->fetchColumn());
    }

    public function testFundMoneyHttpPostsAndDisplaysReports(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)), 'bank');
        $fund = $this->ledger->addFund(1, 'Building', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $input = ['csrf' => $_SESSION['csrf'], 'action' => 'in', 'account' => (string) $checking, 'other' => (string) $this->accounts['4000'], 'fund' => (string) $fund, 'date' => '2026-01-02', 'description' => 'Gift', 'amount' => '12.50', 'request_key' => bin2hex(random_bytes(32))];
        $post = $factory->createServerRequest('POST', 'http://localhost/money')->withParsedBody($input);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        self::assertSame(1, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $page = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response())->getBody();
        self::assertStringContainsString('Building', $page);
        self::assertStringContainsString('$12.50', $page);
        $report = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/reports?start=2026-01-01&end=2026-12-31')->withQueryParams(['start' => '2026-01-01', 'end' => '2026-12-31']), new Response())->getBody();
        self::assertStringContainsString('Income &amp; Expense Statement', $report);
        self::assertStringContainsString('Bank vs. Fund Reconciliation Check', $report);
        self::assertStringContainsString('$12.50', $report);
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)), 'savings');
        $this->ledger->recordMoney(1, 'transfer', $checking, $savings, '2026-01-03', 'Move funds', '5', bin2hex(random_bytes(32)));
        $page = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response())->getBody();
        self::assertMatchesRegularExpression('~<tr><td>2026-01-03</td><td>Checking, Savings</td><td>General Fund</td><td><a data-transaction-url="[^"]+" href="[^"]+">Move funds</a>~', $page);
    }

    public function testJournalPostEntryIsAtomicAndIdempotent(): void
    {
        $lines = [$this->line($this->accounts['1000'], 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '9')];
        try {
            $this->ledger->draft(1, '2026-01-01', 'Unbalanced', $lines, bin2hex(random_bytes(32)), null, true);
            self::fail('An unbalanced entry must not be saved or posted.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('balance', $e->getMessage());
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $lines[1]['amount'] = '10';
        $key = bin2hex(random_bytes(32));
        $id = $this->ledger->draft(1, '2026-01-01', 'Balanced', $lines, $key, null, true);
        self::assertSame($id, $this->ledger->draft(1, '2026-01-01', 'Balanced', $lines, $key, null, true));
        self::assertSame('posted', $this->ledger->journal($id)['status']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'journal.posted'")->fetchColumn());
    }

    public function testExperienceSettingsAreAdminOnlyAndLeaveRecordsIntact(): void
    {
        $journal = $this->posted([$this->line($this->accounts['1000'], 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '10')]);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $home = $factory->createServerRequest('GET', 'http://localhost/');
        $body = (string) $app->handle($home, new Response())->getBody();
        self::assertStringNotContainsString('Manual Journal Entry', $body);
        $post = $factory->createServerRequest('POST', 'http://localhost/admin/experience')->withParsedBody([
            'csrf' => $_SESSION['csrf'], 'experience_mode' => 'full', 'foreign_currency_enabled' => '1',
        ]);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        $body = (string) $app->handle($home, new Response())->getBody();
        self::assertStringContainsString('Manual Journal Entry', $body);
        self::assertStringContainsString('Exchange rates', $body);
        self::assertStringContainsString('toast-success', $body);
        $script = $app->handle($factory->createServerRequest('GET', 'http://localhost/ui.js'), new Response());
        self::assertSame('application/javascript; charset=utf-8', $script->getHeaderLine('Content-Type'));
        self::assertSame('posted', $this->ledger->journal($journal)['status']);
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'company.experience'")->fetchColumn());
        $_SESSION['user'] = $this->ledger->addUser(1, 'Accountant', 'experience@example.test', 'fixture-password-only', 'accountant');
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
        self::assertSame('full', $this->ledger->company()['experience_mode']);
    }

    public function testExperienceMigrationPreservesForeignCurrencyUsage(): void
    {
        RoleSchema::legacy($this->db);
        $this->foreignPosition();
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('DROP TABLE correction_requests, expense_receipts, money_batches, money_conversions');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->db->exec('DROP TABLE journal_account_funds');
        $this->db->exec('DROP TABLE fund_transfers');
        $this->db->exec('DROP TABLE money_drafts');
        $this->db->exec('DROP TABLE journal_funds');
        $this->db->exec('DROP TABLE funds');
        $this->db->exec('ALTER TABLE money_accounts DROP COLUMN account_type');
        $this->db->exec('ALTER TABLE company DROP COLUMN experience_mode, DROP COLUMN foreign_currency_enabled');
        $this->db->exec('UPDATE installation SET schema_version = 3 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame('simple', $this->ledger->company()['experience_mode']);
        self::assertSame(1, (int) $this->ledger->company()['foreign_currency_enabled']);
        self::assertSame(22, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
    }

    public function testUnbalancedJournalFailsWithoutPartialPosting(): void
    {
        $id = $this->ledger->draft(1, '2026-01-01', 'Unbalanced', [$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['3000'], 'credit', '99')], bin2hex(random_bytes(32)));
        try {
            $this->ledger->post(1, $id);
            self::fail('Unbalanced entry must be rejected.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('balance', $e->getMessage());
        }
        self::assertSame('draft', $this->ledger->journal($id)['status']);
        self::assertSame('0', (string) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'journal.posted'")->fetchColumn());
    }

    public function testLockedPeriodBlocksPostingThenAuditedUnlockAllowsIt(): void
    {
        $id = $this->ledger->draft(1, '2026-01-01', 'Opening', [$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['3000'], 'credit', '100')], bin2hex(random_bytes(32)));
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        try {
            $this->ledger->post(1, $id);
            self::fail('Locked posting must fail.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        }
        $this->ledger->period(1, '2026-01-01', '2026-01-31', false);
        $this->ledger->post(1, $id);
        self::assertSame('posted', $this->ledger->journal($id)['status']);
    }

    public function testReversalPreservesHistoryAndCannotEditPostedEntry(): void
    {
        $id = $this->posted([$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['3000'], 'credit', '100')]);
        $key = bin2hex(random_bytes(32));
        $reversal = $this->ledger->reverse(1, $id, '2026-01-02', $key);
        self::assertSame($reversal, $this->ledger->reverse(1, $id, '2026-01-02', $key));
        self::assertSame('posted', $this->ledger->journal($id)['status']);
        self::assertTrue(BigDecimal::of($this->ledger->position($this->accounts['1000'])['carrying'])->isZero());
        $this->expectException(AccountingError::class);
        $this->ledger->draft(1, '2026-01-01', 'Changed', [$this->line($this->accounts['1000'], 'debit', '1'), $this->line($this->accounts['3000'], 'credit', '1')], bin2hex(random_bytes(32)), $id);
    }

    public function testRevaluationPartialSettlementAndFinalSettlementDoNotDoubleCountFx(): void
    {
        $foreign = $this->foreignPosition();
        $preview = $this->ledger->previewFx('fx_revaluation', $foreign, $this->accounts['1000'], $this->accounts['4200'], $this->accounts['5200'], '1.30', '0');
        self::assertTrue(BigDecimal::of($preview['lines'][0]['base'])->isEqualTo('10'));
        self::assertSame('0', $preview['lines'][0]['delta']);
        $this->ledger->fx(1, '2026-01-02', 'fx_revaluation', $foreign, $this->accounts['1000'], $this->accounts['4200'], $this->accounts['5200'], '1.30', '0', $preview['fingerprint'], bin2hex(random_bytes(32)));
        $preview = $this->ledger->previewFx('fx_settlement', $foreign, $this->accounts['1000'], $this->accounts['4100'], $this->accounts['5100'], '1.40', '40');
        self::assertSame('52.00', $preview['lines'][0]['base']);
        self::assertSame('56.00', $preview['lines'][1]['base']);
        self::assertSame('4.00', $preview['lines'][2]['base']);
        $this->ledger->fx(1, '2026-01-03', 'fx_settlement', $foreign, $this->accounts['1000'], $this->accounts['4100'], $this->accounts['5100'], '1.40', '40', $preview['fingerprint'], bin2hex(random_bytes(32)));
        $preview = $this->ledger->previewFx('fx_settlement', $foreign, $this->accounts['1000'], $this->accounts['4100'], $this->accounts['5100'], '1.40', '60');
        self::assertSame('78.00000000', $preview['lines'][0]['base']);
        $this->ledger->fx(1, '2026-01-04', 'fx_settlement', $foreign, $this->accounts['1000'], $this->accounts['4100'], $this->accounts['5100'], '1.40', '60', $preview['fingerprint'], bin2hex(random_bytes(32)));
        self::assertTrue(BigDecimal::of($this->ledger->position($foreign)['quantity'])->isZero());
        self::assertTrue(BigDecimal::of($this->ledger->position($foreign)['carrying'])->isZero());
        $report = (new Reports($this->db))->financial('2026-01-01', '2026-12-31');
        self::assertTrue(BigDecimal::of($report['profit'])->isEqualTo('20'));
        self::assertTrue(BigDecimal::of($report['assets'])->isEqualTo('140'));
        self::assertTrue(BigDecimal::of($report['equation'])->isZero());
    }

    public function testLiabilitySettlementGainSignsAndStalePreviewProtection(): void
    {
        $foreign = $this->foreignPosition('liability');
        $preview = $this->ledger->previewFx('fx_settlement', $foreign, $this->accounts['1000'], $this->accounts['4100'], $this->accounts['5100'], '1.10', '100');
        self::assertSame('debit', $preview['lines'][0]['side']);
        self::assertSame('credit', $preview['lines'][1]['side']);
        self::assertSame('credit', $preview['lines'][2]['side']);
        self::assertSame('10.00000000', $preview['lines'][2]['base']);
        $revalue = $this->ledger->previewFx('fx_revaluation', $foreign, $this->accounts['1000'], $this->accounts['4200'], $this->accounts['5200'], '1.30', '0');
        $this->ledger->fx(1, '2026-01-02', 'fx_revaluation', $foreign, $this->accounts['1000'], $this->accounts['4200'], $this->accounts['5200'], '1.30', '0', $revalue['fingerprint'], bin2hex(random_bytes(32)));
        $this->expectException(AccountingError::class);
        $this->ledger->fx(1, '2026-01-03', 'fx_settlement', $foreign, $this->accounts['1000'], $this->accounts['4100'], $this->accounts['5100'], '1.10', '100', $preview['fingerprint'], bin2hex(random_bytes(32)));
    }

    public function testRateChangesDoNotRepricePostedHistory(): void
    {
        $foreign = $this->foreignPosition();
        $this->ledger->saveRate(1, 'EUR', '2026-01-01', '1.90');
        self::assertTrue(BigDecimal::of($this->ledger->position($foreign)['carrying'])->isEqualTo('120'));
        $this->expectException(AccountingError::class);
        $this->ledger->saveRate(1, 'EUR', '2026-01-01', '');
    }

    public function testRequestIdentifierCannotSilentlyAcceptDifferentData(): void
    {
        $key = bin2hex(random_bytes(32));
        $lines = [$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['3000'], 'credit', '100')];
        $this->ledger->draft(1, '2026-01-01', 'Original', $lines, $key);
        $this->expectException(AccountingError::class);
        $this->ledger->draft(1, '2026-01-01', 'Different', $lines, $key);
    }

    public function testExplicitRoundingLineAndZeroThreeDecimalCurrencyPostings(): void
    {
        $id = $this->ledger->draft(1, '2026-01-01', 'Currency precision', [
            $this->line($this->accounts['5000'], 'debit', '1', 'JPY', '0.005'),
            $this->line($this->accounts['5000'], 'debit', '1.001', 'KWD', '3'),
            $this->line($this->accounts['3000'], 'credit', '3.01'),
        ], bin2hex(random_bytes(32)));
        $this->ledger->post(1, $id);
        $journal = $this->ledger->journal($id);
        self::assertTrue(BigDecimal::of($journal['lines'][0]['base_amount'])->isEqualTo('0.01'));
        self::assertTrue(BigDecimal::of($journal['lines'][1]['base_amount'])->isEqualTo('3.00'));
        $this->expectException(AccountingError::class);
        $this->ledger->draft(1, '2026-01-02', 'Missing rate', [$this->line($this->accounts['5000'], 'debit', '1', 'EUR', ''), $this->line($this->accounts['3000'], 'credit', '1')], bin2hex(random_bytes(32)));
    }

    public function testRepeatedRevaluationAndOversettlementFailAndFxReversalRestoresPosition(): void
    {
        $foreign = $this->foreignPosition();
        $preview = $this->ledger->previewFx('fx_revaluation', $foreign, $this->accounts['1000'], $this->accounts['4200'], $this->accounts['5200'], '1.30', '0');
        $id = $this->ledger->fx(1, '2026-01-02', 'fx_revaluation', $foreign, $this->accounts['1000'], $this->accounts['4200'], $this->accounts['5200'], '1.30', '0', $preview['fingerprint'], bin2hex(random_bytes(32)));
        try {
            $this->ledger->previewFx('fx_revaluation', $foreign, $this->accounts['1000'], $this->accounts['4200'], $this->accounts['5200'], '1.30', '0');
            self::fail('Repeated rate must not double-count revaluation.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('no revaluation', $e->getMessage());
        }
        $this->ledger->reverse(1, $id, '2026-01-03', bin2hex(random_bytes(32)));
        self::assertTrue(BigDecimal::of($this->ledger->position($foreign)['carrying'])->isEqualTo('120'));
        self::assertTrue(BigDecimal::of($this->ledger->position($foreign)['quantity'])->isEqualTo('100'));
        $this->expectException(AccountingError::class);
        $this->ledger->previewFx('fx_settlement', $foreign, $this->accounts['1000'], $this->accounts['4100'], $this->accounts['5100'], '1.40', '101');
    }

    public function testInstallerTokenAndFailedSchemaRecoveryAndPermanentDisablement(): void
    {
        $this->resetSchema();
        $input = $this->setupInput();
        $input['token'] = str_repeat('c', 64);
        try {
            $this->installer->install($input);
            self::fail('Invalid token must fail.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('token', $e->getMessage());
        }
        self::assertFalse($this->installer->installed());
        $this->db->exec('CREATE TABLE installation (id TINYINT PRIMARY KEY, schema_version INT NOT NULL, installed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP) ENGINE=InnoDB');
        $this->installer->install($this->setupInput());
        self::assertTrue($this->installer->installed());
        $this->expectException(AccountingError::class);
        $this->installer->install($this->setupInput());
    }

    public function testReportOpeningBalancesAndHistoricalUnclosedEarnings(): void
    {
        $this->posted([$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['4000'], 'credit', '100')], '2025-12-31');
        $this->posted([$this->line($this->accounts['5000'], 'debit', '20'), $this->line($this->accounts['1000'], 'credit', '20')], '2026-01-02');
        $reports = new Reports($this->db);
        $report = $reports->financial('2026-01-01', '2026-12-31');
        self::assertTrue(BigDecimal::of($report['profit'])->isEqualTo('-20'));
        self::assertTrue(BigDecimal::of($report['unclosed_earnings'])->isEqualTo('80'));
        self::assertTrue(BigDecimal::of($report['equation'])->isZero());
        $ledger = $reports->generalLedger('2026-01-01', '2026-12-31', $this->accounts['1000']);
        self::assertTrue(BigDecimal::of($ledger['opening'])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($ledger['lines'][0]['running'])->isEqualTo('80'));
    }

    public function testInvoiceIssuanceIsAtomicIdempotentAndReflectsReversal(): void
    {
        $key = bin2hex(random_bytes(32));
        $lines = [
            ['account' => $this->accounts['4000'], 'description' => 'Work', 'amount' => '80.00'],
            ['account' => $this->accounts['4000'], 'description' => 'Materials', 'amount' => '20.00'],
        ];
        $id = $this->ledger->saveInvoice(1, 'INV-1', 'Example customer', '2026-01-10', '2026-02-10', $this->accounts['1000'], $lines, $key);
        self::assertSame($id, $this->ledger->saveInvoice(1, 'INV-1', 'Example customer', '2026-01-10', '2026-02-10', $this->accounts['1000'], $lines, $key));
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        try {
            $this->ledger->issueInvoice(1, $id);
            self::fail('A locked period must reject invoice issuance.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('locked', $e->getMessage());
        }
        self::assertNull($this->ledger->invoice($id)['journal_id']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
        $this->ledger->period(1, '2026-01-01', '2026-01-31', false);
        $journal = $this->ledger->issueInvoice(1, $id);
        self::assertSame($journal, $this->ledger->issueInvoice(1, $id));
        $report = (new Reports($this->db))->financial('2026-01-01', '2026-12-31');
        self::assertTrue(BigDecimal::of($report['assets'])->isEqualTo('100'));
        self::assertTrue(BigDecimal::of($report['income'])->isEqualTo('100'));
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'invoice.issued'")->fetchColumn());
        try {
            $this->ledger->saveInvoice(1, 'INV-1', 'Changed', '2026-01-10', '2026-02-10', $this->accounts['1000'], $lines, bin2hex(random_bytes(32)), $id);
            self::fail('Issued invoices must not be editable.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('cannot be edited', $e->getMessage());
        }
        $reversal = $this->ledger->reverse(1, $journal, '2026-02-01', bin2hex(random_bytes(32)));
        self::assertSame($reversal, (int) $this->ledger->invoice($id)['reversal_id']);
        $report = (new Reports($this->db))->financial('2026-01-01', '2026-12-31');
        self::assertTrue(BigDecimal::of($report['assets'])->isZero());
        self::assertTrue(BigDecimal::of($report['income'])->isZero());
    }

    public function testInvoiceRejectsInvalidAccountsAndReaderWrites(): void
    {
        $lines = [['account' => $this->accounts['1000'], 'description' => 'Not income', 'amount' => '10']];
        try {
            $this->ledger->saveInvoice(1, 'INV-2', 'Customer', '2026-01-01', '2026-01-01', $this->accounts['1000'], $lines, bin2hex(random_bytes(32)));
            self::fail('Asset accounts cannot be invoice income accounts.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('income account', $e->getMessage());
        }
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM invoices')->fetchColumn());
        $reader = $this->ledger->addUser(1, 'Reader', 'invoice-reader@example.test', 'fixture-password-only', 'reader');
        $lines[0]['account'] = $this->accounts['4000'];
        $this->expectException(AccountingError::class);
        $this->ledger->saveInvoice($reader, 'INV-2', 'Customer', '2026-01-01', '2026-01-01', $this->accounts['1000'], $lines, bin2hex(random_bytes(32)));
    }

    public function testInvoiceDraftValidationAndChangedAccountRollback(): void
    {
        $key = bin2hex(random_bytes(32));
        $lines = [['account' => $this->accounts['4000'], 'description' => 'Service', 'amount' => '10.00']];
        $id = $this->ledger->saveInvoice(1, 'INV-3', 'Customer', '2026-01-01', '2026-01-01', $this->accounts['1000'], $lines, $key);
        try {
            $this->ledger->saveInvoice(1, 'INV-3', 'Another customer', '2026-01-01', '2026-01-01', $this->accounts['1000'], $lines, $key);
            self::fail('A creation key must not accept changed data.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('different invoice data', $e->getMessage());
        }
        try {
            $this->ledger->settings(1, ['name' => 'Fixture company', 'base_currency' => 'EUR', 'timezone' => 'UTC', 'locale' => 'en', 'fiscal_start' => '01-01']);
            self::fail('A draft invoice must freeze the base currency.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('invoices exist', $e->getMessage());
        }
        $this->ledger->editAccount(1, $this->accounts['4000'], 'Inactive income', false);
        try {
            $this->ledger->issueInvoice(1, $id);
            self::fail('An inactive account must prevent issuance.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('active posting account', $e->getMessage());
        }
        self::assertNull($this->ledger->invoice($id)['journal_id']);
        self::assertSame(0, (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn());
    }

    public function testInvoiceMigrationPreservesLegacyLedgerAndGatesFeature(): void
    {
        RoleSchema::legacy($this->db);
        $journal = $this->posted([$this->line($this->accounts['1000'], 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '10')]);
        $this->db->exec('DROP TABLE user_fund_access, user_dashboard_preferences');
        $this->db->exec('DROP TABLE correction_requests, expense_receipts, money_batches, money_conversions');
        $this->db->exec('ALTER TABLE company DROP COLUMN corrections_enabled, DROP COLUMN date_format, DROP COLUMN time_format');
        $this->db->exec('ALTER TABLE users DROP COLUMN onboarding_dismissed, DROP COLUMN interface_language');
        $this->db->exec('DROP TABLE journal_account_funds');
        $this->db->exec('DROP TABLE fund_transfers');
        $this->db->exec('DROP TABLE money_drafts');
        $this->db->exec('DROP TABLE journal_funds');
        $this->db->exec('DROP TABLE funds');
        $this->db->exec('ALTER TABLE company DROP COLUMN experience_mode, DROP COLUMN foreign_currency_enabled');
        $this->db->exec('DROP TABLE money_accounts');
        $this->db->exec('DROP TABLE invoice_lines');
        $this->db->exec('DROP TABLE invoices');
        $this->db->exec('ALTER TABLE company DROP COLUMN sales_enabled');
        $this->db->exec('UPDATE installation SET schema_version = 1 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        $app = $this->application();
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/invoices');
        self::assertSame(503, $app->handle($request, new Response())->getStatusCode());
        $this->db->exec('CREATE TABLE invoices (id INT PRIMARY KEY) ENGINE=InnoDB');
        try {
            $this->installer->installed();
            self::fail('A partial migration must not be accepted as the old schema.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('Unsupported schema version', $e->getMessage());
        }
        $this->db->exec('DROP TABLE invoices');
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame(22, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        self::assertSame('posted', $this->ledger->journal($journal)['status']);
        self::assertSame(200, $app->handle($request, new Response())->getStatusCode());
    }

    public function testInvoiceHttpCreationAndReaderProtection(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $get = $factory->createServerRequest('GET', 'http://localhost/invoices/new');
        self::assertSame(200, $app->handle($get, new Response())->getStatusCode());
        $input = ['csrf' => $_SESSION['csrf'], 'action' => 'save', 'request_key' => bin2hex(random_bytes(32)), 'number' => 'INV-HTTP', 'customer' => 'Customer', 'date' => '2026-01-01', 'due' => '2026-01-31', 'receivable' => (string) $this->accounts['1000'], 'lines' => [['account' => (string) $this->accounts['4000'], 'description' => 'Service', 'amount' => '12.50']]];
        $post = $factory->createServerRequest('POST', 'http://localhost/invoices/new')->withParsedBody($input);
        $response = $app->handle($post, new Response());
        self::assertSame(303, $response->getStatusCode());
        $detail = $app->handle($factory->createServerRequest('GET', 'http://localhost'.$response->getHeaderLine('Location')), new Response());
        self::assertStringContainsString('$12.50', (string) $detail->getBody());
        $_SESSION['user'] = $this->ledger->addUser(1, 'Reader', 'reader-invoices@example.test', 'fixture-password-only', 'reader');
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
    }

    public function testSalesModuleCanBeDisabledWithoutChangingDocumentsOrLedger(): void
    {
        $lines = [['account' => $this->accounts['4000'], 'description' => 'Service', 'amount' => '25']];
        $id = $this->ledger->saveInvoice(1, 'INV-MODULE', 'Customer', '2026-01-01', '2026-01-31', $this->accounts['1000'], $lines, bin2hex(random_bytes(32)));
        $journal = $this->ledger->issueInvoice(1, $id);
        $draft = $this->ledger->saveInvoice(1, 'INV-DRAFT', 'Customer', '2026-01-01', '2026-01-31', $this->accounts['1000'], $lines, bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $toggle = $factory->createServerRequest('POST', 'http://localhost/admin/modules');
        self::assertSame(200, $app->handle($factory->createServerRequest('GET', 'http://localhost/admin/modules'), new Response())->getStatusCode());
        $response = $app->handle($toggle->withParsedBody(['csrf' => $_SESSION['csrf'], 'sales_enabled' => '0']), new Response());
        self::assertSame(303, $response->getStatusCode());
        self::assertFalse($this->ledger->salesEnabled());
        self::assertSame(403, $app->handle($factory->createServerRequest('GET', 'http://localhost/invoices/'.$id), new Response())->getStatusCode());
        $home = $app->handle($factory->createServerRequest('GET', 'http://localhost/'), new Response());
        self::assertStringNotContainsString('href="/invoices"', (string) $home->getBody());
        try {
            $this->ledger->issueInvoice(1, $draft);
            self::fail('Disabled sales must reject issuance even when called directly.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('disabled', $e->getMessage());
        }
        try {
            $this->ledger->saveInvoice(1, 'INV-BLOCKED', 'Customer', '2026-01-01', '2026-01-31', $this->accounts['1000'], $lines, bin2hex(random_bytes(32)));
            self::fail('Disabled sales must reject invoice creation.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('disabled', $e->getMessage());
        }
        self::assertSame('posted', $this->ledger->journal($journal)['status']);
        self::assertTrue(BigDecimal::of((new Reports($this->db))->financial('2026-01-01', '2026-12-31')['income'])->isEqualTo('25'));
        $reader = $this->ledger->addUser(1, 'Reader', 'module-reader@example.test', 'fixture-password-only', 'reader');
        $_SESSION['user'] = $reader;
        self::assertSame(403, $app->handle($factory->createServerRequest('GET', 'http://localhost/admin/modules'), new Response())->getStatusCode());
        self::assertSame(403, $app->handle($toggle->withParsedBody(['csrf' => $_SESSION['csrf'], 'sales_enabled' => '1']), new Response())->getStatusCode());
        try {
            $this->ledger->setSalesEnabled($reader, true);
            self::fail('Only administrators may change modules.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('permission', $e->getMessage());
        }
        $_SESSION['user'] = 1;
        self::assertSame(400, $app->handle($toggle->withParsedBody(['csrf' => $_SESSION['csrf'], 'sales_enabled' => 'invalid']), new Response())->getStatusCode());
        self::assertSame(400, $app->handle($toggle->withParsedBody(['csrf' => 'invalid', 'sales_enabled' => '1']), new Response())->getStatusCode());
        self::assertSame(303, $app->handle($toggle->withParsedBody(['csrf' => $_SESSION['csrf'], 'sales_enabled' => '1']), new Response())->getStatusCode());
        self::assertSame(200, $app->handle($factory->createServerRequest('GET', 'http://localhost/invoices/'.$id), new Response())->getStatusCode());
        self::assertSame($journal, (int) $this->ledger->invoice($id)['journal_id']);
        self::assertNull($this->ledger->invoice($draft)['journal_id']);
        self::assertSame(2, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'module.sales'")->fetchColumn());
    }

    private function application(bool $rewrite = true, string $base = ''): Application
    {
        $config = new Config([
            'dsn' => getenv('OA_TEST_DSN'), 'db_user' => getenv('OA_TEST_USER') ?: 'root', 'db_password' => getenv('OA_TEST_PASSWORD') ?: '',
            'setup_token' => str_repeat('a', 64), 'storage' => dirname(__DIR__, 2).'/storage/test',
            'base_path' => $base, 'production' => false, 'rewrite' => $rewrite, 'updates_enabled' => false,
        ], dirname(__DIR__, 2));
        return new Application($this->db, $config);
    }

    public function testHomeFinancialSummaryUsesPostedEntriesAndSelectedPeriod(): void
    {
        $this->db->exec("UPDATE company SET fiscal_start = '12-31' WHERE id = 1");
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $start = $today->format('Y-01-01');
        $previous = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $this->posted([$this->line($this->accounts['1000'], 'debit', '40'), $this->line($this->accounts['4000'], 'credit', '40')], $previous);
        $this->posted([$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['4000'], 'credit', '100')], $today->format('Y-m-d'));
        $this->posted([$this->line($this->accounts['1000'], 'debit', '25'), $this->line($this->accounts['2000'], 'credit', '25')], $today->format('Y-m-d'));
        $this->ledger->draft(1, $today->format('Y-m-d'), 'Draft', [$this->line($this->accounts['1000'], 'debit', '300'), $this->line($this->accounts['4000'], 'credit', '300')], bin2hex(random_bytes(32)));
        $this->posted([$this->line($this->accounts['1000'], 'debit', '500'), $this->line($this->accounts['4000'], 'credit', '500')], $today->modify('+1 day')->format('Y-m-d'));

        $app = $this->application(false, '/books');
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/books/index.php')->withQueryParams(['route' => '/', 'period' => 'year']);
        $response = $app->handle($request, new Response());
        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringNotContainsString('<dt>Assets</dt>', $html);
        self::assertStringContainsString('<dt>Period income</dt><dd>$100.00</dd>', $html);
        self::assertStringContainsString('<dt>Period expenses</dt><dd>$0.00</dd>', $html);
        self::assertStringContainsString('data-auto-submit', $html);
        $custom = new ServerRequestFactory();
        $customRequest = $custom->createServerRequest('GET', 'http://localhost/books/index.php')->withQueryParams(['route' => '/', 'period' => 'custom', 'start' => $previous, 'end' => $previous]);
        $customResponse = $app->handle($customRequest, new Response());
        self::assertSame(200, $customResponse->getStatusCode());
        self::assertStringContainsString('<dt>Period income</dt><dd>$40.00</dd>', (string) $customResponse->getBody());
        $this->ledger->setExperience(1, 'full', false);
        $html = (string) $app->handle($request, new Response())->getBody();
        self::assertStringContainsString('<dt>Period income</dt><dd>$100.00</dd>', $html);
        self::assertStringContainsString('href="/books/index.php?route=%2Freports&amp;period=custom&amp;start='.$start.'&amp;end='.$today->format('Y-m-d').'"', $html);
    }

    public function testDashboardOnboardingCanBeDismissedPerUser(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $get = $factory->createServerRequest('GET', 'http://localhost/');
        self::assertStringContainsString('Get started', (string) $app->handle($get, new Response())->getBody());
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        self::assertStringContainsString('Get started', (string) $app->handle($get, new Response())->getBody());
        $post = $factory->createServerRequest('POST', 'http://localhost/home/dismiss')->withParsedBody(['csrf' => $_SESSION['csrf']]);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        self::assertStringNotContainsString('Get started', (string) $app->handle($get, new Response())->getBody());
        $_SESSION['user'] = $this->ledger->addUser(1, 'Other', 'onboarding@example.test', 'fixture-password-only', 'accountant');
        self::assertStringContainsString('Get started', (string) $app->handle($get, new Response())->getBody());
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        $this->ledger->transferFunds(1, 1, $fund, '2026-01-01', 'Designation', '1', bin2hex(random_bytes(32)));
        self::assertStringNotContainsString('Get started', (string) $app->handle($get, new Response())->getBody());
    }

    public function testDashboardRecentActivityLinksToPaginatedHistory(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $account);
        for ($i = 1; $i <= 51; ++$i) {
            $id = $this->ledger->draft(1, '2026-01-01', 'Entry '.$i, [$this->line($account, 'debit', '1'), $this->line($this->accounts['4000'], 'credit', '1')], bin2hex(random_bytes(32)));
            $this->ledger->post(1, $id);
        }
        $this->ledger->transferFunds(1, 1, $fund, '2026-01-02', 'Mission designation', '1', bin2hex(random_bytes(32)));
        $this->ledger->transferFunds(1, 1, $fund, '2025-12-01', 'Earlier designation', '1', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $homeRequest = $factory->createServerRequest('GET', 'http://localhost/')->withQueryParams(['period' => 'custom', 'start' => '2025-12-01', 'end' => '2026-01-31']);
        $home = (string) $app->handle($homeRequest, new Response())->getBody();
        self::assertStringContainsString('Mission designation', $home);
        self::assertStringContainsString('transaction-type-pill-', $home);
        self::assertStringNotContainsString('Get started', $home);
        self::assertStringContainsString('General Fund → Missions', $home);
        self::assertStringContainsString('Account / Fund', $home);
        self::assertStringContainsString('Entry 48</a>', $home);
        self::assertStringContainsString('Entry 47</a>', $home);
        self::assertStringNotContainsString('Entry 46</a>', $home);
        self::assertStringContainsString('href="/activity?month=2026-01">View all activity', $home);
        $money = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response())->getBody();
        self::assertStringContainsString('Mission designation', $money);
        self::assertStringContainsString('General Fund → Missions', $money);
        self::assertStringContainsString('data-open-dialog="money-transfer"', $money);
        self::assertStringContainsString('Between Funds', $money);
        self::assertStringContainsString('More actions', $money);
        self::assertStringNotContainsString('class="action-bar"', $money);
        self::assertSame(8, substr_count($money, 'data-transaction-url="'));
        self::assertStringContainsString('href="/activity?account='.$account.'"', $money);
        self::assertStringContainsString('href="/activity?fund='.$fund.'"', $money);
        self::assertStringContainsString('transaction-type-pill-transfer', $money);
        self::assertStringNotContainsString('Recent fund transfers', $money);
        $first = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/activity'), new Response())->getBody();
        self::assertStringContainsString('Mission designation', $first);
        self::assertStringContainsString('Next page', $first);
        self::assertStringNotContainsString('Entry 1</a>', $first);
        $secondRequest = $factory->createServerRequest('GET', 'http://localhost/activity?page=2')->withQueryParams(['page' => '2']);
        $second = (string) $app->handle($secondRequest, new Response())->getBody();
        self::assertStringContainsString('Entry 1</a>', $second);
        self::assertStringContainsString('Previous page', $second);
        self::assertStringNotContainsString('Next page', $second);
        self::assertStringContainsString('href="/activity?month=2025-12"', $second);
        self::assertStringNotContainsString('Earlier designation', $second);
        $olderRequest = $factory->createServerRequest('GET', 'http://localhost/activity?month=2025-12')->withQueryParams(['month' => '2025-12']);
        $older = (string) $app->handle($olderRequest, new Response())->getBody();
        self::assertStringContainsString('Earlier designation', $older);
        self::assertStringNotContainsString('Mission designation', $older);
        self::assertStringNotContainsString('data-activity-next', $older);
        $filteredRequest = $factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams(['month' => '2026-01', 'account' => (string) $account, 'search' => 'Entry']);
        $filtered = (string) $app->handle($filteredRequest, new Response())->getBody();
        self::assertStringContainsString('data-month="2026-01"', $filtered);
        self::assertStringContainsString('page=2&amp;account='.$account.'&amp;search=Entry', $filtered);
        self::assertStringContainsString('$51.00', $filtered);
        $csvRequest = $factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams(['month' => '2026-01', 'account' => (string) $account, 'export' => 'csv']);
        $csv = (string) $app->handle($csvRequest, new Response())->getBody();
        self::assertStringContainsString('"Entry 1",', $csv);
        self::assertStringContainsString('"Entry 51",', $csv);
        self::assertStringNotContainsString('Earlier designation', $csv);
        $this->ledger->setExperience(1, 'full', false);
        $secondFull = $factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams(['month' => '2026-01', 'account' => (string) $account, 'page' => '2']);
        $secondFullHtml = (string) $app->handle($secondFull, new Response())->getBody();
        self::assertMatchesRegularExpression('~Entry 1</a>.*?\\$1\\.00</td>~s', $secondFullHtml);
    }

    public function testActivityFiltersAndSummaryUseAllMatchingMoneyMovements(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $missions = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $checking);
        $savingsFund = (int) $this->db->query('SELECT id FROM funds WHERE account_id = '.$savings.' AND is_default = 1')->fetchColumn();
        $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '2026-01-01', 'Gift', '100', bin2hex(random_bytes(32)), 1);
        $this->ledger->recordMoney(1, 'out', $checking, $this->accounts['5000'], '2026-01-02', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $this->ledger->recordMoney(1, 'transfer', $checking, $savings, '2026-01-03', 'Bank move', '20', bin2hex(random_bytes(32)), 1, $savingsFund);
        $this->ledger->transferFunds(1, 1, $missions, '2026-01-04', 'Fund move', '5', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $render = static function (array $filters) use ($app, $factory): string {
            $request = $factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams(['month' => '2026-01'] + $filters);
            $response = $app->handle($request, new Response());
            self::assertSame(200, $response->getStatusCode());
            return (string) $response->getBody();
        };
        $summary = static function (string $html): array {
            self::assertSame(1, preg_match('~<dl class="activity-summary".*?</dl>~s', $html, $block));
            preg_match_all('~<dd[^>]*>(.*?)</dd>~s', $block[0], $values);
            return array_map(static fn (string $value): string => html_entity_decode(strip_tags($value), ENT_QUOTES | ENT_HTML5, 'UTF-8'), $values[1]);
        };
        self::assertSame(['$100.00', '$10.00', '+$90.00'], $summary($render([])));
        $selected = $render(['account' => (string) $checking, 'fund' => '1']);
        self::assertSame(['$100.00', '$35.00', '+$65.00'], $summary($selected));
        self::assertStringContainsString('Fund move', $selected);
        self::assertStringContainsString('amount-negative">-$5.00', $selected);
        self::assertSame(['$5.00', '$0.00', '+$5.00'], $summary($render(['fund' => (string) $missions])));
        $search = $render(['account' => (string) $checking, 'search' => 'Bank move']);
        self::assertSame(['$0.00', '$20.00', '-$20.00'], $summary($search));
        self::assertSame(['$0.00', '$0.00', '$0.00'], $summary($render(['search' => 'No matching activity'])));
        self::assertStringContainsString('Bank move', $search);
        self::assertStringNotContainsString('Supplies', $search);
        self::assertStringContainsString('search=Bank%20move', $search);
        $this->ledger->setExperience(1, 'full', false);
        $fundPage = $render(['fund' => '1']);
        self::assertMatchesRegularExpression('~Fund move</a>.*?\\$65\\.00</td>~s', $fundPage);
        $accountPage = $render(['account' => (string) $checking]);
        self::assertMatchesRegularExpression('~Fund move</a>.*?\\$70\\.00</td>~s', $accountPage);
    }

    public function testActivityReceiptFiltersExportAndRunningBalances(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2025-12-01', 'Opening gift', '50', bin2hex(random_bytes(32)), 1);
        $gift = $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-01', 'Gift', '100', bin2hex(random_bytes(32)), 1);
        $this->ledger->recordMoney(1, 'out', $account, $this->accounts['5000'], '2026-01-02', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $this->db->prepare("INSERT INTO expense_receipts (journal_id, media_type, image_data, sha256, request_key, created_by) VALUES (?, 'image/png', ?, ?, ?, 1)")
            ->execute([$gift, 'fixture', hash('sha256', 'fixture'), bin2hex(random_bytes(32))]);
        $this->ledger->setExperience(1, 'full', false);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $request = static fn (array $filters) => $factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams(['month' => '2026-01', 'account' => (string) $account] + $filters);
        $full = $app->handle($request([]), new Response());
        self::assertSame(200, $full->getStatusCode(), (string) $full->getBody());
        $html = (string) $full->getBody();
        self::assertStringContainsString('Running Balance', $html);
        self::assertStringContainsString('4000 ', $html);
        self::assertStringContainsString('Receipt attached', $html);
        self::assertMatchesRegularExpression('~Supplies</a>.*?\\$140\\.00</td>~s', $html);
        self::assertMatchesRegularExpression('~Gift</a>.*?\\$150\\.00</td>~s', $html);
        $filtered = (string) $app->handle($request(['receipt' => 'missing', 'search' => '10']), new Response())->getBody();
        self::assertStringContainsString('Supplies</a>', $filtered);
        self::assertStringNotContainsString('>Gift</a>', $filtered);
        self::assertStringContainsString('$140.00', $filtered);
        $csv = $app->handle($request(['receipt' => 'missing', 'search' => '10', 'export' => 'csv']), new Response());
        self::assertStringContainsString('text/csv', $csv->getHeaderLine('Content-Type'));
        self::assertStringContainsString('Supplies', (string) $csv->getBody());
        self::assertStringContainsString('140.00', (string) $csv->getBody());
        self::assertStringNotContainsString('Gift', (string) $csv->getBody());
        $with = (string) $app->handle($request(['receipt' => 'with']), new Response())->getBody();
        self::assertStringContainsString('>Gift</a>', $with);
        self::assertStringNotContainsString('>Supplies</a>', $with);
        $this->db->exec('UPDATE expense_receipts SET removed_at = CURRENT_TIMESTAMP');
        $removed = (string) $app->handle($request(['receipt' => 'with']), new Response())->getBody();
        self::assertStringNotContainsString('>Gift</a>', $removed);
        $this->ledger->setExperience(1, 'simple', false);
        $simple = (string) $app->handle($request([]), new Response())->getBody();
        self::assertStringNotContainsString('Running Balance', $simple);
        self::assertStringNotContainsString('4000 ', $simple);
    }

    public function testActivityPeriodsFilterSummaryExportAndBalances(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->db->exec("UPDATE company SET fiscal_start = '07-15' WHERE id = 1");
        foreach ([
            ['2025-07-14', 'Earlier faith', '1'],
            ['2025-07-15', 'Fiscal start faith', '2'],
            ['2026-01-01', 'Invoice FAITH-7', '4'],
            ['2026-07-14', 'Fiscal end faith', '8'],
            ['2026-07-15', 'Next fiscal faith', '16'],
        ] as [$date, $description, $amount]) {
            $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], $date, $description, $amount, bin2hex(random_bytes(32)), 1);
        }
        $this->ledger->setExperience(1, 'full', false);
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $fetch = static function (array $filters) use ($app, $factory): \Psr\Http\Message\ResponseInterface {
            return $app->handle($factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams($filters), new Response());
        };
        $calendar = $fetch(['period' => 'calendar', 'year' => '2026', 'account' => (string) $account]);
        self::assertSame(200, $calendar->getStatusCode(), (string) $calendar->getBody());
        $html = (string) $calendar->getBody();
        self::assertStringContainsString('name="anchor" value="2026-01"', $html);
        self::assertStringContainsString('Invoice FAITH-7', $html);
        self::assertStringNotContainsString('Fiscal start faith', $html);
        self::assertStringContainsString('+$28.00', $html);
        self::assertMatchesRegularExpression('~Invoice FAITH-7</a>.*?\\$7\\.00</td>~s', $html);
        self::assertStringContainsString('period=calendar&amp;year=2025', $html);
        $fiscal = $fetch(['period' => 'fiscal', 'year' => '2025', 'search' => 'faith']);
        self::assertSame(200, $fiscal->getStatusCode(), (string) $fiscal->getBody());
        $html = (string) $fiscal->getBody();
        self::assertStringContainsString('Fiscal start faith', $html);
        self::assertStringContainsString('name="anchor" value="2025-07"', $html);
        self::assertStringContainsString('Fiscal end faith', $html);
        self::assertStringNotContainsString('Earlier faith', $html);
        self::assertStringNotContainsString('Next fiscal faith', $html);
        self::assertStringContainsString('+$14.00', $html);
        $currentFiscal = $fetch(['period' => 'fiscal']);
        self::assertStringContainsString('name="year_choice" value="2026"', (string) $currentFiscal->getBody());
        self::assertStringContainsString('Next fiscal faith', (string) $currentFiscal->getBody());
        self::assertStringNotContainsString('Fiscal end faith', (string) $currentFiscal->getBody());
        $customFilters = ['period' => 'custom', 'start' => '2025-07-15', 'end' => '2026-01-01', 'search' => 'faith'];
        $custom = $fetch($customFilters);
        self::assertSame(200, $custom->getStatusCode(), (string) $custom->getBody());
        self::assertStringContainsString('+$6.00', (string) $custom->getBody());
        self::assertStringNotContainsString('Fiscal end faith', (string) $custom->getBody());
        $csv = $fetch($customFilters + ['export' => 'csv']);
        self::assertStringContainsString('Invoice FAITH-7', (string) $csv->getBody());
        self::assertStringNotContainsString('Fiscal end faith', (string) $csv->getBody());
        $all = $fetch(['period' => 'all', 'search' => 'faith', 'account' => (string) $account]);
        self::assertSame(200, $all->getStatusCode(), (string) $all->getBody());
        self::assertStringContainsString('Earlier faith', (string) $all->getBody());
        self::assertStringContainsString('Next fiscal faith', (string) $all->getBody());
        self::assertStringContainsString('+$31.00', (string) $all->getBody());
        self::assertStringContainsString('data-month="all"', (string) $all->getBody());
        self::assertStringContainsString('Totals cover the selected period and filters.', (string) $all->getBody());
        $allCsv = $fetch(['period' => 'all', 'search' => 'FAITH-7', 'export' => 'csv']);
        self::assertStringContainsString('Invoice FAITH-7', (string) $allCsv->getBody());
        self::assertStringNotContainsString('Earlier faith', (string) $allCsv->getBody());
        self::assertSame(400, $fetch(['period' => 'custom', 'start' => '2026-02-01', 'end' => '2026-01-01'])->getStatusCode());
        self::assertSame(400, $fetch(['period' => 'custom', 'start' => '', 'end' => '2026-01-01'])->getStatusCode());
        self::assertSame(400, $fetch(['period' => 'fiscal', 'year' => '0999'])->getStatusCode());
        self::assertSame(400, $fetch(['period' => 'calendar', 'year' => ''])->getStatusCode());
        self::assertSame(400, $fetch(['period' => 'month', 'year_choice' => '2026', 'month_choice' => ''])->getStatusCode());
        self::assertSame(400, $fetch(['period' => 'invalid'])->getStatusCode());
        self::assertSame(200, $fetch(['period' => 'fiscal', 'year' => '9999'])->getStatusCode());
    }

    public function testActivityYearPaginationPreservesPeriodAndFilters(): void
    {
        $account = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        for ($i = 1; $i <= 51; ++$i) {
            $this->ledger->recordMoney(1, 'in', $account, $this->accounts['4000'], '2026-01-01', 'Faith '.$i, '1', bin2hex(random_bytes(32)), 1);
        }
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $filters = ['period' => 'calendar', 'year' => '2026', 'search' => 'Faith'];
        $page = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams($filters), new Response())->getBody();
        self::assertStringContainsString('period=calendar&amp;year=2026&amp;page=2&amp;search=Faith', $page);
        $next = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams($filters + ['page' => '2']), new Response())->getBody();
        self::assertStringContainsString('Faith 1</a>', $next);
        self::assertStringContainsString('+$51.00', $next);
        $csv = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/activity')->withQueryParams($filters + ['export' => 'csv']), new Response())->getBody();
        self::assertStringContainsString('"Faith 1",', $csv);
        self::assertStringContainsString('"Faith 51",', $csv);
    }

    public function testMoneyActivityIncludesBothKindsOfTransferWithoutDoubleCounting(): void
    {
        $checking = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $savings = $this->ledger->addMoneyAccount(1, 'Savings', bin2hex(random_bytes(32)));
        $missions = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $checking);
        $savingsFund = (int) $this->db->query('SELECT id FROM funds WHERE account_id = '.(int) $savings.' AND is_default = 1')->fetchColumn();
        $this->ledger->recordMoney(1, 'in', $checking, $this->accounts['4000'], '2026-01-01', 'Gift', '10', bin2hex(random_bytes(32)), 1);
        $this->ledger->recordMoney(1, 'out', $checking, $this->accounts['5000'], '2026-01-01', 'Supplies', '2', bin2hex(random_bytes(32)), 1);
        $this->ledger->recordMoney(1, 'transfer', $checking, $savings, '2026-01-01', 'Account move', '3', bin2hex(random_bytes(32)), 1, $savingsFund);
        $this->ledger->transferFunds(1, 1, $missions, '2026-01-01', 'Fund move', '1', bin2hex(random_bytes(32)));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        foreach (['/', '/money'] as $path) {
            $request = $factory->createServerRequest('GET', 'http://localhost'.$path);
            if ($path === '/') {
                $request = $request->withQueryParams(['period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31']);
            }
            $response = $app->handle($request, new Response());
            self::assertSame(200, $response->getStatusCode(), (string) $response->getBody());
            $html = (string) $response->getBody();
            self::assertSame(1, substr_count($html, '>Account move</a>'));
            self::assertSame(1, substr_count($html, '>Fund move</a>'));
            self::assertStringContainsString('Checking, Savings', $html);
            self::assertStringContainsString('General Fund → Missions', $html);
            self::assertStringContainsString('-$2.00', $html);
            self::assertStringContainsString('$3.00', $html);
        }
        $reader = $this->ledger->addUser(1, 'Reader', 'money-ui-reader@example.test', 'fixture-password-only', 'reader');
        $_SESSION['user'] = $reader;
        $html = (string) $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response())->getBody();
        self::assertStringNotContainsString('+ Add an account', $html);
        self::assertStringNotContainsString('+ Add fund', $html);
    }

    public function testCategoryAdministrationRequiresAdministrator(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $post = $factory->createServerRequest('POST', 'http://localhost/admin/categories')->withParsedBody(['csrf' => $_SESSION['csrf'], 'action' => 'add', 'name' => 'Donations', 'category' => 'income']);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        $category = array_values(array_filter($this->ledger->accounts(), static fn (array $account): bool => $account['name'] === 'Donations'))[0];
        $accountant = $this->ledger->addUser(1, 'Accountant', 'categories@example.test', 'fixture-password-only', 'accountant');
        $_SESSION['user'] = $accountant;
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
        try {
            $this->ledger->editAccount($accountant, $category['id'], 'Changed', true);
            self::fail('Accountants cannot edit categories through the chart of accounts.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('administrators', $e->getMessage());
        }
    }

    public function testCategoryMergePreservesPostedLinesAndConsolidatesReportsAndReversals(): void
    {
        $source = $this->accounts['5000'];
        $target = $this->ledger->addAccount(1, '5001', 'Ministry supplies', 'expense', null);
        $third = $this->ledger->addAccount(1, '5002', 'Ministry expenses', 'expense', null);
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $posted = $this->ledger->recordMoney(1, 'out', $bank, $source, '2026-01-02', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $draft = $this->ledger->draft(1, '2026-02-01', 'Draft', [$this->line($source, 'debit', '4'), $this->line($bank, 'credit', '4')], bin2hex(random_bytes(32)));
        $before = $this->ledger->journal($posted)['lines'];
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        $this->ledger->mergeCategory(1, $source, $target);
        self::assertSame($before, $this->ledger->journal($posted)['lines']);
        self::assertSame($target, (int) $this->ledger->journal($draft)['lines'][0]['account_id']);
        self::assertSame(0, (int) $this->db->query('SELECT active FROM accounts WHERE id = '.$source)->fetchColumn());
        self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM audit_events WHERE action = 'category.merged'")->fetchColumn());
        $reports = new Reports($this->db);
        $financial = $reports->financial('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($financial['expenses'])->isEqualTo('10'));
        $rows = array_column($financial['accounts'], null, 'id');
        self::assertArrayNotHasKey($source, $rows);
        self::assertTrue(BigDecimal::of($rows[$target]['movement'])->isEqualTo('10'));
        $statement = $reports->categoryStatement('2026-01-01', '2026-01-31', 1);
        self::assertSame(['Ministry supplies'], array_column($statement['rows'], 'name'));
        self::assertTrue(BigDecimal::of($statement['expenses'])->isEqualTo('10'));
        self::assertCount(1, $reports->generalLedger('2026-01-01', '2026-01-31', $target)['lines']);
        self::assertCount(1, $reports->generalLedger('2026-01-01', '2026-01-31', $source)['lines']);
        self::assertSame('Ministry supplies', $reports->register('2026-01-01', '2026-01-31', $bank, null)['lines'][0]['category']);
        $correction = $this->ledger->correctionTarget('journal', $posted);
        self::assertContains($target, array_map('intval', array_column($correction['lines'], 'account_id')));
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $request = $factory->createServerRequest('GET', 'http://localhost/reports')->withQueryParams([
            'view' => 'general-ledger', 'account' => (string) $source,
            'period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31',
        ]);
        $response = $app->handle($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('Ministry supplies', (string) $response->getBody());
        $this->ledger->mergeCategory(1, $target, $third);
        self::assertSame($third, $this->ledger->categoryMerges()[$source]);
        $reversal = $this->ledger->reverse(1, $posted, '2026-02-02', bin2hex(random_bytes(32)));
        self::assertContains($third, array_map('intval', array_column($this->ledger->journal($reversal)['lines'], 'account_id')));
        self::assertTrue(BigDecimal::of($reports->financial('2026-01-01', '2026-02-28')['expenses'])->isZero());
        self::assertSame($before, $this->ledger->journal($posted)['lines']);
        try {
            $this->ledger->editAccount(1, $source, 'Expenses', true);
            self::fail('A merged category must not be reactivated.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('cannot be restored', $e->getMessage());
        }
    }

    public function testCategoryMergeValidatesPermissionsAndCompatibleDestinations(): void
    {
        $source = $this->accounts['5000'];
        $target = $this->ledger->addAccount(1, '5001', 'Supplies', 'expense', null);
        $inactive = $this->ledger->addAccount(1, '5002', 'Inactive', 'expense', null);
        $this->ledger->editAccount(1, $inactive, 'Inactive', false);
        $accountant = $this->ledger->addUser(1, 'Accountant', 'merge@example.test', 'fixture-password-only', 'accountant');
        foreach ([[$accountant, $source, $target], [1, $source, $source], [1, $source, $this->accounts['4000']], [1, $source, $inactive], [1, $this->accounts['5100'], $target]] as [$actor, $from, $to]) {
            try {
                $this->ledger->mergeCategory($actor, $from, $to);
                self::fail('An invalid category merge was accepted.');
            } catch (AccountingError) {
                self::assertSame([], $this->ledger->categoryMerges());
            }
        }
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $get = $factory->createServerRequest('GET', 'http://localhost/admin/categories');
        self::assertStringContainsString('Merge into', (string) $app->handle($get, new Response())->getBody());
        $data = ['csrf' => $_SESSION['csrf'], 'action' => 'merge', 'id' => (string) $source, 'target' => (string) $target, 'confirm' => '1'];
        $post = $factory->createServerRequest('POST', 'http://localhost/admin/categories')->withParsedBody($data);
        self::assertSame(400, $app->handle($post->withParsedBody(array_replace($data, ['confirm' => ''])), new Response())->getStatusCode());
        $_SESSION['user'] = $accountant;
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
        $_SESSION['user'] = 1;
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        self::assertSame($target, $this->ledger->categoryMerges()[$source]);
    }

    public function testCategoryMergeMigrationUpgradesAndDetectsPartialDdl(): void
    {
        $this->db->exec('DROP TABLE category_merges');
        $this->db->exec('UPDATE installation SET schema_version = 21 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertTrue($this->installer->installed());
        self::assertSame(22, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        $this->db->exec('UPDATE installation SET schema_version = 21 WHERE id = 1');
        $this->expectExceptionMessage('category merge migration is incomplete');
        $this->installer->installed();
    }

    public function testCategoryMergeHandlesInvoicesAndClassificationSafely(): void
    {
        $source = $this->accounts['4000'];
        $target = $this->ledger->addAccount(1, '4001', 'Offerings', 'income', null);
        $invoice = $this->ledger->saveInvoice(1, 'MERGE-1', 'Customer', '2026-01-01', '2026-02-01', $this->accounts['1000'], [
            ['account' => $source, 'description' => 'Service', 'amount' => '10'],
        ], bin2hex(random_bytes(32)));
        $cashFlow = new CashFlow($this->db);
        $cashFlow->classify(1, $source, 'operating');
        try {
            $this->ledger->mergeCategory(1, $source, $target);
            self::fail('Mismatched classifications must not merge.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('classifications', $e->getMessage());
        }
        self::assertSame($source, (int) $this->ledger->invoice($invoice)['lines'][0]['income_account_id']);
        $cashFlow->classify(1, $target, 'operating');
        $this->ledger->mergeCategory(1, $source, $target);
        self::assertSame($target, (int) $this->ledger->invoice($invoice)['lines'][0]['income_account_id']);
        $this->ledger->issueInvoice(1, $invoice);
        self::assertNotContains($source, array_map('intval', array_column($cashFlow->classifications(), 'id')));
        $this->expectException(AccountingError::class);
        $cashFlow->classify(1, $source, 'financing');
    }

    public function testCategoryMergeRejectsPendingCorrectionsAtomically(): void
    {
        $source = $this->accounts['5000'];
        $target = $this->ledger->addAccount(1, '5001', 'Supplies', 'expense', null);
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $entry = $this->ledger->recordMoney(1, 'out', $bank, $source, '2026-01-01', 'Supplies', '10', bin2hex(random_bytes(32)), 1);
        $this->ledger->setCorrectionsEnabled(1, true);
        $lines = [];
        foreach ($this->ledger->correctionTarget('journal', $entry)['lines'] as $line) {
            $item = $this->line((int) $line['account_id'], $line['side'], '12');
            if ($line['is_money']) {
                $item['fund'] = 1;
            }
            $lines[] = $item;
        }
        $this->ledger->requestCorrection(1, 'journal', $entry, ['date' => '2026-01-01', 'description' => 'Corrected', 'lines' => $lines], 'Incorrect amount', bin2hex(random_bytes(32)));
        try {
            $this->ledger->mergeCategory(1, $source, $target);
            self::fail('A pending correction must prevent this category merge.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('pending corrections', $e->getMessage());
        }
        self::assertSame([], $this->ledger->categoryMerges());
        self::assertSame(1, (int) $this->db->query('SELECT active FROM accounts WHERE id = '.$source)->fetchColumn());
    }

    public function testCategoryMergeKeepsCashFlowAndEquityClassificationConsistent(): void
    {
        $source = $this->accounts['4000'];
        $target = $this->ledger->addAccount(1, '4001', 'Offerings', 'income', null);
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'in', $bank, $source, '2026-01-02', 'Gift', '10', bin2hex(random_bytes(32)), 1);
        $cashFlow = new CashFlow($this->db);
        $equity = new EquityClassification($this->db);
        foreach ([$source, $target] as $account) {
            $cashFlow->classify(1, $account, 'operating');
            $equity->classify(1, $account, 'designated');
        }
        $reports = new Reports($this->db);
        $this->ledger->mergeCategory(1, $source, $target);
        $flow = $cashFlow->report('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($flow['buckets']['operating']['net'])->isEqualTo('10'));
        $position = $equity->breakdown($reports->financial('2026-01-01', '2026-01-31'));
        self::assertTrue(BigDecimal::of($position['earnings_buckets']['designated'])->isEqualTo('10'));
        $cashFlow->classify(1, $target, 'financing');
        $flow = $cashFlow->report('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($flow['buckets']['financing']['net'])->isEqualTo('10'));
        self::assertTrue(BigDecimal::of($flow['difference'])->isZero());
        self::assertNotContains($source, array_map('intval', array_column($equity->classifications(), 'id')));
    }

    public function testCategoryMergeUsesDestinationInScopedFundActivity(): void
    {
        $source = $this->accounts['5000'];
        $target = $this->ledger->addAccount(1, '5001', 'Mission supplies', 'expense', null);
        $bank = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $fund = $this->ledger->addFund(1, 'Missions', bin2hex(random_bytes(32)), $bank);
        $lead = $this->ledger->addUser(1, 'Lead', 'merge-lead@example.test', 'fixture-password-only', 'fund_lead');
        $this->db->prepare('INSERT INTO user_fund_access (user_id, fund_id) VALUES (?, ?)')->execute([$lead, $fund]);
        $this->ledger->recordMoney(1, 'out', $bank, $source, '2026-01-02', 'Supplies', '10', bin2hex(random_bytes(32)), $fund);
        $this->ledger->mergeCategory(1, $source, $target);
        $activity = (new ScopedFundAccess($this->db))->activity($lead, $fund, '2026-01-01', '2026-01-31');
        self::assertSame(['Mission supplies'], array_column($activity, 'category'));
    }

    public function testHttpScreensRenderAndReaderCannotMutate(): void
    {
        $app = $this->application();
        foreach (['/', '/accounts', '/journals/new', '/fx', '/rates', '/admin', '/admin/updates', '/periods', '/settings', '/users', '/audit', '/reports', '/login'] as $path) {
            $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost'.$path);
            $response = $app->handle($request, new Response());
            self::assertSame(200, $response->getStatusCode(), $path.': '.(string) $response->getBody());
        }
        $reader = $this->ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-reader-only', 'reader');
        $_SESSION['user'] = $reader;
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/accounts')->withParsedBody(['csrf' => $_SESSION['csrf']]);
        self::assertSame(403, $app->handle($request, new Response())->getStatusCode());
        $this->expectException(AccountingError::class);
        $this->ledger->addAccount($reader, 'BAD', 'Denied', 'asset', null);
    }

    public function testCsrfAndRewriteFreeSubdirectoryRoutes(): void
    {
        $app = $this->application(false, '/books');
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/books/index.php')->withQueryParams(['route' => '/reports']);
        $response = $app->handle($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('href="/books/style.css"', (string) $response->getBody());
        self::assertSame('/books/index.php?route=%2Faccounts', $app->url('/accounts'));
        $request = (new ServerRequestFactory())->createServerRequest('POST', 'http://localhost/books/index.php')->withQueryParams(['route' => '/accounts'])->withParsedBody(['csrf' => 'wrong']);
        self::assertSame(400, $app->handle($request, new Response())->getStatusCode());
    }

    public function testAdministrationNavigationRespectsRolesAndKeepsAuditAccessible(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/admin'), new Response());
        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        foreach (['/settings', '/users', '/periods', '/audit', '/admin/updates'] as $path) {
            self::assertStringContainsString('href="'.$path.'"', $html);
        }
        self::assertStringContainsString('aria-hidden="true"', $html);
        self::assertStringContainsString('bi-gear', $html);
        $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/settings'), new Response());
        self::assertStringContainsString('href="/settings" aria-current="page"', (string) $response->getBody());

        foreach (['reader', 'accountant'] as $role) {
            $user = $this->ledger->addUser(1, ucfirst($role), $role.'@example.test', 'fixture-password-only', $role);
            $_SESSION['user'] = $user;
            $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/'), new Response());
            $html = (string) $response->getBody();
            self::assertStringNotContainsString('href="/admin"', $html);
            self::assertStringContainsString('href="/audit"', $html);
            foreach (['/admin', '/admin/updates', '/admin/updates/check', '/settings', '/users', '/periods'] as $path) {
                self::assertSame(403, $app->handle($factory->createServerRequest('GET', 'http://localhost'.$path), new Response())->getStatusCode());
            }
            self::assertSame(200, $app->handle($factory->createServerRequest('GET', 'http://localhost/audit'), new Response())->getStatusCode());
            $_SESSION['user'] = 1;
        }
    }

    public function testAdministrationLinksWorkWithoutRewriteInSubdirectory(): void
    {
        $app = $this->application(false, '/books');
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/books/index.php')->withQueryParams(['route' => '/admin']);
        $response = $app->handle($request, new Response());
        self::assertSame(200, $response->getStatusCode());
        $html = (string) $response->getBody();
        self::assertStringContainsString('href="/books/index.php?route=%2Fsettings"', $html);
        self::assertStringContainsString('href="/books/index.php?route=%2Fusers"', $html);
        self::assertStringContainsString('href="/books/index.php?route=%2Fperiods"', $html);
        self::assertStringContainsString('href="/books/index.php?route=%2Faudit"', $html);
    }

    public function testReleaseNoticeIsVisibleOnlyToAdministrators(): void
    {
        $storage = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-update-ui-'.bin2hex(random_bytes(12));
        if (!mkdir($storage, 0700)) {
            self::fail('Cannot create isolated test storage.');
        }
        try {
            file_put_contents($storage.'/release-check.json', json_encode(['latest' => '9999-12-31.2', 'checked_at' => time()], JSON_THROW_ON_ERROR));
            $config = new Config([
                'dsn' => getenv('OA_TEST_DSN'), 'db_user' => getenv('OA_TEST_USER') ?: 'root', 'db_password' => getenv('OA_TEST_PASSWORD') ?: '',
                'setup_token' => str_repeat('a', 64), 'storage' => $storage,
                'base_path' => '', 'production' => false, 'rewrite' => true,
            ], dirname(__DIR__, 2));
            $app = new Application($this->db, $config);
            $factory = new ServerRequestFactory();
            $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/'), new Response());
            self::assertStringContainsString('New release available', (string) $response->getBody());
            self::assertStringContainsString('9999-12-31.2', (string) $response->getBody());
            $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/admin/updates'), new Response());
            $version = trim((string) file_get_contents(dirname(__DIR__, 2).'/VERSION'));
            if ($version === 'development') {
                self::assertStringContainsString('This installation has no release version', (string) $response->getBody());
                self::assertStringNotContainsString('name="confirm"', (string) $response->getBody());
            } else {
                self::assertStringContainsString('name="confirm"', (string) $response->getBody());
                self::assertStringContainsString('name="tag" value="9999-12-31.2"', (string) $response->getBody());
            }
            $reader = $this->ledger->addUser(1, 'Reader', 'reader@example.test', 'fixture-reader-only', 'reader');
            $_SESSION['user'] = $reader;
            $response = $app->handle($factory->createServerRequest('GET', 'http://localhost/'), new Response());
            self::assertStringNotContainsString('New release available', (string) $response->getBody());
        } finally {
            foreach (['release-check.json', 'release-check.lock'] as $name) {
                if (is_file($storage.'/'.$name)) {
                    unlink($storage.'/'.$name);
                }
            }
            rmdir($storage);
        }
    }

    public function testUpdateInstallationRequiresAdministratorAndCsrf(): void
    {
        $app = $this->application();
        $factory = new ServerRequestFactory();
        $makeRequest = static fn (string $csrf) => $factory->createServerRequest('POST', 'http://localhost/admin/updates/install')->withParsedBody(['csrf' => $csrf, 'confirm' => '1', 'tag' => '2026-12-07']);
        self::assertSame(400, $app->handle($makeRequest('invalid'), new Response())->getStatusCode());
        $accountant = $this->ledger->addUser(1, 'Accountant', 'accountant-update@example.test', 'fixture-password-only', 'accountant');
        $_SESSION['user'] = $accountant;
        self::assertSame(403, $app->handle($makeRequest($_SESSION['csrf']), new Response())->getStatusCode());
        $_SESSION['user'] = 1;
        self::assertSame(400, $app->handle($makeRequest($_SESSION['csrf']), new Response())->getStatusCode());
    }

    public function testPostingWaitsForCompanyLockAndSeesNewPeriodLock(): void
    {
        $dsn = getenv('OA_TEST_DSN');
        self::assertIsString($dsn);
        $other = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        $id = $this->ledger->draft(1, '2026-01-01', 'Concurrent', [$this->line($this->accounts['1000'], 'debit', '1'), $this->line($this->accounts['3000'], 'credit', '1')], bin2hex(random_bytes(32)));
        $this->db->beginTransaction();
        $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
        $other->exec('SET innodb_lock_wait_timeout = 1');
        try {
            (new Ledger($other))->post(1, $id);
            self::fail('Posting must wait for the company lock.');
        } catch (\PDOException $e) {
            self::assertSame(1205, $e->errorInfo[1]);
        } finally {
            $this->db->rollBack();
        }
        $this->ledger->period(1, '2026-01-01', '2026-01-31', true);
        $this->expectException(AccountingError::class);
        (new Ledger($other))->post(1, $id);
    }

    public function testConcurrentInstallerCannotClaimSetupAndRetrySucceedsAfterRelease(): void
    {
        $this->resetSchema();
        $dsn = getenv('OA_TEST_DSN');
        self::assertIsString($dsn);
        $other = Database::connect($dsn, getenv('OA_TEST_USER') ?: 'root', getenv('OA_TEST_PASSWORD') ?: '');
        $lock = 'openaccounts-install-'.substr(hash('sha256', (string) $this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
        $statement = $other->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$lock]);
        self::assertSame(1, (int) $statement->fetchColumn());
        try {
            $this->installer->install($this->setupInput());
            self::fail('Concurrent installer must fail.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('in progress', $e->getMessage());
        } finally {
            $other->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
        self::assertFalse($this->installer->installed());
        $this->installer->install($this->setupInput());
        self::assertTrue($this->installer->installed());
    }

    public function testMigrationsApplyInOrderAndRejectMissingSteps(): void
    {
        $this->db->exec('UPDATE installation SET schema_version = 1 WHERE id = 1');
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-migration-'.bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700) || !mkdir($directory.'/migrations', 0700)) {
            self::fail('Cannot create migration fixture directory.');
        }
        try {
            file_put_contents($directory.'/schema-version', "3\n");
            file_put_contents($directory.'/migrations/002_add_marker.php', <<<'PHP'
                <?php
                return static function (PDO $db): void {
                    $db->exec('ALTER TABLE company ADD COLUMN migration_marker INT NOT NULL DEFAULT 0');
                };
                PHP);
            try {
                Migrations::run($this->db, $directory);
                self::fail('Missing migration must be rejected before applying any steps.');
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('missing migration 3', $e->getMessage());
            }
            self::assertSame(1, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
            file_put_contents($directory.'/migrations/003_set_marker.php', <<<'PHP'
                <?php
                return static function (PDO $db): void {
                    $db->exec('UPDATE company SET migration_marker = 42 WHERE id = 1');
                };
                PHP);
            Migrations::run($this->db, $directory);
            self::assertSame(3, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
            self::assertSame(42, (int) $this->db->query('SELECT migration_marker FROM company WHERE id = 1')->fetchColumn());
            Migrations::run($this->db, $directory);
            self::assertSame(3, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        } finally {
            foreach (['migrations/002_add_marker.php', 'migrations/003_set_marker.php', 'schema-version'] as $name) {
                if (is_file($directory.'/'.$name)) {
                    unlink($directory.'/'.$name);
                }
            }
            rmdir($directory.'/migrations');
            rmdir($directory);
        }
    }

    public function testFailedMigrationDoesNotAdvanceSchemaVersion(): void
    {
        $this->db->exec('UPDATE installation SET schema_version = 1 WHERE id = 1');
        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'openaccounts-migration-'.bin2hex(random_bytes(12));
        if (!mkdir($directory, 0700) || !mkdir($directory.'/migrations', 0700)) {
            self::fail('Cannot create migration fixture directory.');
        }
        try {
            file_put_contents($directory.'/schema-version', "2\n");
            file_put_contents($directory.'/migrations/002_failure.php', <<<'PHP'
                <?php
                return static function (PDO $db): void {
                    $db->exec('ALTER TABLE company ADD COLUMN partial_marker INT NULL');
                    throw new RuntimeException('fixture failure after DDL');
                };
                PHP);
            try {
                Migrations::run($this->db, $directory);
                self::fail('Failing migration must report an error.');
            } catch (\RuntimeException $e) {
                self::assertSame('fixture failure after DDL', $e->getMessage());
            }
            self::assertSame(1, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
            self::assertSame(1, (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name = 'partial_marker'")->fetchColumn());
        } finally {
            unlink($directory.'/migrations/002_failure.php');
            unlink($directory.'/schema-version');
            rmdir($directory.'/migrations');
            rmdir($directory);
        }
    }
}
