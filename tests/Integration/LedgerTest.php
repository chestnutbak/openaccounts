<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use Brick\Math\BigDecimal;
use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Accounting\Reports;
use OpenAccounts\Http\Application;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\Migrations;
use PDO;
use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;

final class LedgerTest extends TestCase
{
    private PDO $db;
    private Ledger $ledger;
    private Installer $installer;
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

    private function resetSchema(): void
    {
        $this->db->exec('SET FOREIGN_KEY_CHECKS = 0');
        foreach (['money_accounts', 'invoice_lines', 'invoices', 'audit_events', 'journal_lines', 'journals', 'exchange_rates', 'periods', 'accounts', 'company', 'users', 'installation'] as $table) {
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

    public function testMoneyTransactionsRespectLocksPermissionsAndValidation(): void
    {
        $first = $this->ledger->addMoneyAccount(1, 'Checking', bin2hex(random_bytes(32)));
        $this->ledger->recordMoney(1, 'opening', $first, $this->accounts['3000'], '2025-12-31', 'Starting balance', '10', bin2hex(random_bytes(32)));
        try {
            $this->ledger->recordMoney(1, 'opening', $first, $this->accounts['3000'], '2025-12-31', 'Again', '10', bin2hex(random_bytes(32)));
            self::fail('Starting balance must not be added twice.');
        } catch (AccountingError $e) {
            self::assertStringContainsString('before other activity', $e->getMessage());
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
        self::assertStringContainsString('Nothing connects to your bank', (string) $page->getBody());
        $post = $factory->createServerRequest('POST', 'http://localhost/money')->withParsedBody(['csrf' => $_SESSION['csrf'], 'action' => 'add_account', 'name' => 'Checking', 'request_key' => bin2hex(random_bytes(32))]);
        self::assertSame(303, $app->handle($post, new Response())->getStatusCode());
        $page = $app->handle($factory->createServerRequest('GET', 'http://localhost/money'), new Response());
        self::assertStringContainsString('Money in', (string) $page->getBody());
        self::assertStringContainsString('Checking', (string) $page->getBody());
        $_SESSION['user'] = $this->ledger->addUser(1, 'Reader', 'money-http-reader@example.test', 'fixture-password-only', 'reader');
        self::assertSame(403, $app->handle($post, new Response())->getStatusCode());
    }

    public function testMoneyMigrationPreservesExistingRecords(): void
    {
        $journal = $this->posted([$this->line($this->accounts['1000'], 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '10')]);
        $this->db->exec('DROP TABLE money_accounts');
        $this->db->exec('UPDATE installation SET schema_version = 2 WHERE id = 1');
        self::assertTrue($this->installer->installed());
        $app = $this->application();
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/money');
        self::assertSame(503, $app->handle($request, new Response())->getStatusCode());
        Migrations::run($this->db, dirname(__DIR__, 2).'/database');
        self::assertSame(3, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
        self::assertSame('posted', $this->ledger->journal($journal)['status']);
        self::assertSame(200, $app->handle($request, new Response())->getStatusCode());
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
        $journal = $this->posted([$this->line($this->accounts['1000'], 'debit', '10'), $this->line($this->accounts['4000'], 'credit', '10')]);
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
        self::assertSame(3, (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn());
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
        self::assertStringContainsString('12.50 USD', (string) $detail->getBody());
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

    public function testHomeFinancialSummaryUsesPostedEntriesAndFiscalPeriod(): void
    {
        $this->db->exec("UPDATE company SET fiscal_start = '12-31' WHERE id = 1");
        $today = new \DateTimeImmutable('today', new \DateTimeZone('UTC'));
        $year = (int) $today->format('Y');
        $start = $today->format('m-d') < '12-31' ? ($year - 1).'-12-31' : $year.'-12-31';
        $previous = (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $this->posted([$this->line($this->accounts['1000'], 'debit', '40'), $this->line($this->accounts['4000'], 'credit', '40')], $previous);
        $this->posted([$this->line($this->accounts['1000'], 'debit', '100'), $this->line($this->accounts['4000'], 'credit', '100')], $today->format('Y-m-d'));
        $this->posted([$this->line($this->accounts['1000'], 'debit', '25'), $this->line($this->accounts['2000'], 'credit', '25')], $today->format('Y-m-d'));
        $this->ledger->draft(1, $today->format('Y-m-d'), 'Draft', [$this->line($this->accounts['1000'], 'debit', '300'), $this->line($this->accounts['4000'], 'credit', '300')], bin2hex(random_bytes(32)));
        $this->posted([$this->line($this->accounts['1000'], 'debit', '500'), $this->line($this->accounts['4000'], 'credit', '500')], $today->modify('+1 day')->format('Y-m-d'));

        $app = $this->application(false, '/books');
        $request = (new ServerRequestFactory())->createServerRequest('GET', 'http://localhost/books/index.php')->withQueryParams(['route' => '/']);
        $response = $app->handle($request, new Response());
        $html = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<dt>Assets</dt><dd>165.00 USD</dd>', $html);
        self::assertStringContainsString('<dt>Liabilities</dt><dd>25.00 USD</dd>', $html);
        self::assertStringContainsString('<dt>Period profit / loss</dt><dd>100.00 USD</dd>', $html);
        self::assertStringContainsString('href="/books/index.php?route=%2Freports&amp;start='.$start.'&amp;end='.$today->format('Y-m-d').'"', $html);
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
