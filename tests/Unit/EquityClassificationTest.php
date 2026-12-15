<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use Brick\Math\BigDecimal;
use OpenAccounts\Accounting\EquityClassification;
use OpenAccounts\Accounting\Reports;
use PDO;
use PHPUnit\Framework\TestCase;

final class EquityClassificationTest extends TestCase
{
    private function fixture(): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is needed for the in-memory report fixture.');
        }
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec("CREATE TABLE installation (id INTEGER, schema_version INTEGER);
            CREATE TABLE accounts (id INTEGER, code TEXT, name TEXT, category TEXT, currency TEXT, active INTEGER, is_group INTEGER);
            CREATE TABLE equity_classifications (account_id INTEGER, classification TEXT);
            CREATE TABLE journals (id INTEGER, entry_date TEXT, status TEXT);
            CREATE TABLE journal_lines (journal_id INTEGER, account_id INTEGER, side TEXT, base_amount NUMERIC);
            INSERT INTO installation VALUES (1, 20);
            INSERT INTO accounts VALUES
                (1, '1000', 'Cash', 'asset', 'USD', 1, 0),
                (2, '3000', 'Old equity', 'equity', NULL, 0, 0),
                (3, '3100', 'Designated', 'equity', NULL, 1, 0),
                (4, '3200', 'Unknown', 'equity', NULL, 1, 0),
                (5, '4000', 'Income', 'income', NULL, 1, 0);
            INSERT INTO equity_classifications VALUES (2, 'unrestricted'), (3, 'designated');
            INSERT INTO journals VALUES
                (1, '2025-12-01', 'posted'), (2, '2026-01-02', 'posted'),
                (3, '2026-01-03', 'posted'), (4, '2026-01-04', 'posted'),
                (5, '2026-01-05', 'draft'), (6, '2026-02-01', 'posted');
            INSERT INTO journal_lines VALUES
                (1, 1, 'debit', 100), (1, 2, 'credit', 100),
                (2, 1, 'debit', 20), (2, 3, 'credit', 20),
                (3, 4, 'debit', 8), (3, 1, 'credit', 8),
                (4, 1, 'debit', 12), (4, 5, 'credit', 12),
                (5, 1, 'debit', 90), (5, 3, 'credit', 90),
                (6, 1, 'debit', 70), (6, 3, 'credit', 70)");
        return $db;
    }

    public function testBreakdownUsesPostedBalancesIncludingArchivedAndNegativeEquity(): void
    {
        $db = $this->fixture();
        $financial = (new Reports($db))->financial('2026-01-01', '2026-01-31');
        $report = (new EquityClassification($db))->breakdown($financial);
        foreach (['unrestricted' => '100', 'designated' => '20', 'unclassified' => '-8'] as $class => $expected) {
            self::assertTrue(BigDecimal::of($report['buckets'][$class])->isEqualTo($expected), $class);
        }
        self::assertTrue(BigDecimal::of($report['unclosed_earnings'])->isEqualTo('12'));
        self::assertTrue(BigDecimal::of($report['earnings_buckets']['unclassified'])->isEqualTo('12'));
        self::assertTrue(BigDecimal::of($report['net_assets'])->isEqualTo('124'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
        self::assertSame('unrestricted', $report['account_classes'][2]);
    }

    public function testExplicitIncomeAndExpenseClassificationsSplitUnclosedEarnings(): void
    {
        $db = $this->fixture();
        $db->exec("INSERT INTO accounts VALUES (6, '5000', 'Expense', 'expense', NULL, 1, 0);
            INSERT INTO equity_classifications VALUES (5, 'designated'), (6, 'unrestricted');
            INSERT INTO journals VALUES (7, '2026-01-06', 'posted');
            INSERT INTO journal_lines VALUES (7, 6, 'debit', 3), (7, 1, 'credit', 3)");
        $financial = (new Reports($db))->financial('2026-01-01', '2026-01-31');
        $report = (new EquityClassification($db))->breakdown($financial);
        self::assertTrue(BigDecimal::of($report['earnings_buckets']['designated'])->isEqualTo('12'));
        self::assertTrue(BigDecimal::of($report['earnings_buckets']['unrestricted'])->isEqualTo('-3'));
        self::assertTrue(BigDecimal::of($report['earnings_buckets']['unclassified'])->isZero());
        self::assertTrue(BigDecimal::of($report['unclosed_earnings'])->isEqualTo('9'));
        self::assertTrue(BigDecimal::of($report['net_assets'])->isEqualTo('121'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
    }

    public function testLegacySchemaLeavesAllEquityUnclassified(): void
    {
        $db = $this->fixture();
        $db->exec('DROP TABLE equity_classifications; UPDATE installation SET schema_version = 19');
        $financial = (new Reports($db))->financial('2026-01-01', '2026-01-31');
        $report = (new EquityClassification($db))->breakdown($financial);
        self::assertTrue(BigDecimal::of($report['buckets']['unclassified'])->isEqualTo('112'));
        self::assertTrue(BigDecimal::of($report['buckets']['unrestricted'])->isZero());
        self::assertTrue(BigDecimal::of($report['net_assets'])->isEqualTo('124'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
    }
}
