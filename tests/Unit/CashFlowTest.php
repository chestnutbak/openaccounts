<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use Brick\Math\BigDecimal;
use OpenAccounts\Accounting\CashFlow;
use PDO;
use PHPUnit\Framework\TestCase;

final class CashFlowTest extends TestCase
{
    private function fixture(): PDO
    {
        if (!in_array('sqlite', PDO::getAvailableDrivers(), true)) {
            self::markTestSkipped('PDO SQLite is needed for the in-memory report fixture.');
        }
        $db = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
        $db->exec('CREATE TABLE installation (id INTEGER, schema_version INTEGER)');
        $db->exec('CREATE TABLE accounts (id INTEGER, code TEXT, name TEXT, category TEXT, active INTEGER, is_group INTEGER)');
        $db->exec('CREATE TABLE money_accounts (account_id INTEGER)');
        $db->exec('CREATE TABLE cash_flow_classifications (account_id INTEGER, classification TEXT)');
        $db->exec('CREATE TABLE journals (id INTEGER, entry_date TEXT, description TEXT, status TEXT)');
        $db->exec('CREATE TABLE journal_lines (journal_id INTEGER, account_id INTEGER, side TEXT, base_amount NUMERIC)');
        $db->exec("INSERT INTO installation VALUES (1, 18);
            INSERT INTO money_accounts VALUES (1), (2);
            INSERT INTO cash_flow_classifications VALUES (3, 'operating'), (4, 'operating'), (5, 'investing'), (6, 'financing')");
        $journals = [
            [1, '2025-12-31', 'posted', [[1, 'debit', 100], [9, 'credit', 100]]],
            [2, '2026-01-02', 'posted', [[1, 'debit', 30], [3, 'credit', 30]]],
            [3, '2026-01-03', 'posted', [[4, 'debit', 5], [1, 'credit', 5]]],
            [4, '2026-01-04', 'posted', [[5, 'debit', 20], [1, 'credit', 20]]],
            [5, '2026-01-05', 'posted', [[1, 'debit', 40], [6, 'credit', 40]]],
            [6, '2026-01-06', 'posted', [[1, 'credit', 10], [2, 'debit', 10]]],
            [7, '2026-01-07', 'posted', [[1, 'debit', 7], [9, 'credit', 7]]],
            [8, '2026-01-08', 'posted', [[1, 'debit', 4], [3, 'credit', 6], [5, 'debit', 2]]],
            [9, '2026-01-09', 'posted', [[1, 'debit', 1], [2, 'credit', 1], [4, 'debit', 2], [5, 'credit', 2]]],
            [10, '2026-01-10', 'draft', [[1, 'debit', 99], [3, 'credit', 99]]],
            [11, '2026-02-01', 'posted', [[1, 'debit', 25], [3, 'credit', 25]]],
            [12, '2026-01-11', 'posted', [[1, 'debit', 2], [4, 'credit', 2]]],
        ];
        $journal = $db->prepare('INSERT INTO journals VALUES (?, ?, ?, ?)');
        $line = $db->prepare('INSERT INTO journal_lines VALUES (?, ?, ?, ?)');
        foreach ($journals as [$id, $date, $status, $lines]) {
            $journal->execute([$id, $date, 'Journal '.$id, $status]);
            foreach ($lines as [$account, $side, $amount]) {
                $line->execute([$id, $account, $side, $amount]);
            }
        }
        return $db;
    }

    public function testPostedCashFlowsExcludeTransfersAndLeaveMixedEntriesUnclassified(): void
    {
        $report = (new CashFlow($this->fixture()))->report('2026-01-01', '2026-01-31');
        foreach ([
            ['opening', '100'], ['ending', '158'], ['difference', '0'],
        ] as [$key, $expected]) {
            self::assertTrue(BigDecimal::of($report[$key])->isEqualTo($expected), $key);
        }
        foreach ([
            'operating' => ['32', '5', '27'], 'investing' => ['0', '20', '-20'],
            'financing' => ['40', '0', '40'], 'unclassified' => ['11', '0', '11'],
        ] as $key => [$in, $out, $net]) {
            foreach (['in' => $in, 'out' => $out, 'net' => $net] as $measure => $expected) {
                self::assertTrue(BigDecimal::of($report['buckets'][$key][$measure])->isEqualTo($expected), $key.' '.$measure);
            }
        }
        self::assertSame([7, 8, 9], array_column($report['unclassified'], 'id'));
        self::assertTrue(BigDecimal::of($report['unclassified'][2]['movement'])->isZero());
    }

    public function testLegacySchemaDoesNotGuessClassifications(): void
    {
        $db = $this->fixture();
        $db->exec('DROP TABLE cash_flow_classifications');
        $db->exec('UPDATE installation SET schema_version = 17');
        $report = (new CashFlow($db))->report('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($report['buckets']['unclassified']['net'])->isEqualTo('58'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
        self::assertSame([2, 3, 4, 5, 7, 8, 9, 12], array_column($report['unclassified'], 'id'));
    }

    public function testMixedDirectionCashAndCounterlinesRemainUnclassified(): void
    {
        $db = $this->fixture();
        $db->exec("INSERT INTO journals VALUES
            (13, '2026-01-12', 'Mixed inflow', 'posted'),
            (14, '2026-01-13', 'Mixed outflow', 'posted'),
            (15, '2026-01-14', 'Mixed zero movement', 'posted');
            INSERT INTO journal_lines VALUES
            (13, 1, 'debit', 50), (13, 2, 'credit', 30), (13, 3, 'credit', 20),
            (14, 1, 'credit', 12), (14, 2, 'debit', 5), (14, 4, 'debit', 7),
            (15, 1, 'debit', 5), (15, 2, 'credit', 5), (15, 4, 'debit', 4), (15, 3, 'credit', 4)");
        $report = (new CashFlow($db))->report('2026-01-01', '2026-01-31');
        self::assertTrue(BigDecimal::of($report['buckets']['operating']['net'])->isEqualTo('27'));
        self::assertTrue(BigDecimal::of($report['buckets']['unclassified']['in'])->isEqualTo('31'));
        self::assertTrue(BigDecimal::of($report['buckets']['unclassified']['out'])->isEqualTo('7'));
        self::assertTrue(BigDecimal::of($report['buckets']['unclassified']['net'])->isEqualTo('24'));
        self::assertTrue(BigDecimal::of($report['ending'])->isEqualTo('171'));
        self::assertTrue(BigDecimal::of($report['difference'])->isZero());
        self::assertSame([7, 8, 9, 13, 14, 15], array_column($report['unclassified'], 'id'));
        self::assertTrue(BigDecimal::of($report['unclassified'][5]['movement'])->isZero());
    }
}
