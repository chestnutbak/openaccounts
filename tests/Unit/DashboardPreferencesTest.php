<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Infrastructure\DashboardPreferences;
use PDO;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DashboardPreferencesTest extends TestCase
{
    public function testSavePreservesOrderAndUsesFilterObjects(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with([
            7, '[{"type":"spotlight","filters":{"account_id":2}},{"type":"spotlight","filters":{"fund_id":3}},{"type":"attention","filters":{}}]',
        ])->willReturn(true);
        $db = $this->createMock(PDO::class);
        $db->expects(self::once())->method('prepare')->willReturn($statement);
        (new DashboardPreferences($db))->save(7, [
            ['type' => 'spotlight', 'filters' => ['account_id' => 2]],
            ['type' => 'spotlight', 'filters' => ['fund_id' => 3]],
            ['type' => 'attention', 'filters' => []],
        ]);
    }

    /** @param array<mixed> $filters */
    #[DataProvider('validWidgets')]
    public function testValidCardFiltersAreAccepted(string $type, array $filters): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->willReturn(true);
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($statement);
        (new DashboardPreferences($db))->save(1, [['type' => $type, 'filters' => $filters]]);
    }

    /** @return iterable<string, array{string, array<mixed>}> */
    public static function validWidgets(): iterable
    {
        yield 'two metrics' => ['snapshot', ['metric_keys' => ['cash_balance', 'period_income']]];
        yield 'four metrics' => ['snapshot', ['metric_keys' => ['cash_balance', 'general_fund_available', 'period_income', 'period_expenses']]];
        yield 'additional metrics' => ['snapshot', ['metric_keys' => ['designated_funds_total', 'net_change', 'bank_fund_sync']]];
        yield 'account spotlight' => ['spotlight', ['account_id' => 1]];
        yield 'fund spotlight' => ['spotlight', ['fund_id' => 2]];
        yield 'funds accounts' => ['funds_accounts', []];
        yield 'income categories' => ['categories', ['direction' => 'income']];
        yield 'expense categories with fund' => ['categories', ['direction' => 'expense', 'fund_id' => 2]];
        yield 'unfiltered activity' => ['recent_activity', []];
        yield 'account activity minimum' => ['recent_activity', ['account_id' => 1, 'limit' => 5]];
        yield 'fund activity maximum' => ['recent_activity', ['fund_id' => 2, 'limit' => 10]];
        yield 'attention' => ['attention', []];
        yield 'upcoming' => ['upcoming', []];
    }

    /** @param array<mixed> $widgets */
    #[DataProvider('invalidWidgets')]
    public function testSaveRejectsInvalidConfigurations(array $widgets): void
    {
        $db = $this->createMock(PDO::class);
        $db->expects(self::never())->method('prepare');
        $this->expectException(\InvalidArgumentException::class);
        (new DashboardPreferences($db))->save(1, $widgets);
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidWidgets(): iterable
    {
        yield 'non-list' => [[1 => ['type' => 'attention', 'filters' => []]]];
        yield 'too many' => [array_fill(0, 25, ['type' => 'attention', 'filters' => []])];
        yield 'unknown type' => [[['type' => 'unknown', 'filters' => []]]];
        yield 'old metric widget' => [[['type' => 'cash_balance', 'filters' => []]]];
        yield 'extra widget field' => [[['type' => 'attention', 'filters' => [], 'visible' => true]]];
        yield 'missing filters' => [[['type' => 'attention']]];
        yield 'unknown filter' => [[['type' => 'attention', 'filters' => ['role' => 'admin']]]];
        yield 'incompatible filter' => [[['type' => 'funds_accounts', 'filters' => ['account_id' => 2]]]];
        yield 'numeric filter' => [[['type' => 'attention', 'filters' => ['unexpected']]]];
        yield 'period prohibited' => [[['type' => 'recent_activity', 'filters' => ['period' => 'month']]]];
        yield 'snapshot missing metrics' => [[['type' => 'snapshot', 'filters' => []]]];
        yield 'snapshot one metric' => [[['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance']]]]];
        yield 'snapshot too many metrics' => [[['type' => 'snapshot', 'filters' => ['metric_keys' => array_fill(0, 5, 'cash_balance')]]]];
        yield 'snapshot duplicate metric' => [[['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'cash_balance']]]]];
        yield 'snapshot unknown metric' => [[['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'other']]]]];
        yield 'snapshot non-list' => [[['type' => 'snapshot', 'filters' => ['metric_keys' => ['a' => 'cash_balance', 'b' => 'period_income']]]]];
        yield 'snapshot scalar metrics' => [[['type' => 'snapshot', 'filters' => ['metric_keys' => 'cash_balance']]]];
        yield 'spotlight missing id' => [[['type' => 'spotlight', 'filters' => []]]];
        yield 'spotlight both ids' => [[['type' => 'spotlight', 'filters' => ['account_id' => 1, 'fund_id' => 2]]]];
        yield 'spotlight string id' => [[['type' => 'spotlight', 'filters' => ['account_id' => '2']]]];
        yield 'spotlight zero id' => [[['type' => 'spotlight', 'filters' => ['fund_id' => 0]]]];
        yield 'categories missing direction' => [[['type' => 'categories', 'filters' => []]]];
        yield 'categories invalid direction' => [[['type' => 'categories', 'filters' => ['direction' => 'both']]]];
        yield 'categories incompatible account' => [[['type' => 'categories', 'filters' => ['direction' => 'income', 'account_id' => 1]]]];
        yield 'activity both ids' => [[['type' => 'recent_activity', 'filters' => ['account_id' => 1, 'fund_id' => 2]]]];
        yield 'activity low limit' => [[['type' => 'recent_activity', 'filters' => ['limit' => 4]]]];
        yield 'activity high limit' => [[['type' => 'recent_activity', 'filters' => ['limit' => 11]]]];
        yield 'activity string limit' => [[['type' => 'recent_activity', 'filters' => ['limit' => '5']]]];
    }

    public function testLoadDistinguishesMissingAndEmpty(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetchColumn')->willReturnOnConsecutiveCalls(false, '[]');
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($statement);
        $service = new DashboardPreferences($db);
        self::assertNull($service->load(1));
        self::assertSame([], $service->load(1));
    }

    public function testLoadReturnsValidatedFiltersInOrder(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with([4])->willReturn(true);
        $statement->method('fetchColumn')->willReturn('[{"type":"snapshot","filters":{"metric_keys":["cash_balance","period_income"]}},{"type":"spotlight","filters":{"fund_id":3}},{"type":"spotlight","filters":{"account_id":2}},{"type":"recent_activity","filters":{"limit":5}}]');
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($statement);
        self::assertSame([
            ['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'period_income']]],
            ['type' => 'spotlight', 'filters' => ['fund_id' => 3]],
            ['type' => 'spotlight', 'filters' => ['account_id' => 2]],
            ['type' => 'recent_activity', 'filters' => ['limit' => 5]],
        ], (new DashboardPreferences($db))->load(4));
    }

    #[DataProvider('invalidStoredJson')]
    public function testLoadRejectsCorruptData(string $json): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('execute')->willReturn(true);
        $statement->method('fetchColumn')->willReturn($json);
        $db = $this->createMock(PDO::class);
        $db->method('prepare')->willReturn($statement);
        $this->expectException(\UnexpectedValueException::class);
        (new DashboardPreferences($db))->load(1);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidStoredJson(): iterable
    {
        yield 'invalid json' => ['{'];
        yield 'object instead of list' => ['{}'];
        yield 'filter array' => ['[{"type":"attention","filters":[]}]'];
        yield 'unknown field' => ['[{"type":"attention","filters":{},"x":1}]'];
        yield 'unknown type' => ['[{"type":"unknown","filters":{}}]'];
        yield 'old widget' => ['[{"type":"cash_balance","filters":{}}]'];
        yield 'period' => ['[{"type":"recent_activity","filters":{"period":"month"}}]'];
        yield 'metrics object' => ['[{"type":"snapshot","filters":{"metric_keys":{"0":"cash_balance","1":"period_income"}}}]'];
        yield 'both spotlight filters' => ['[{"type":"spotlight","filters":{"fund_id":1,"account_id":2}}]'];
        yield 'oversized' => [str_repeat(' ', 16385)];
    }

    public function testInvalidUserIdIsRejectedBeforeDatabaseAccess(): void
    {
        $db = $this->createMock(PDO::class);
        $db->expects(self::never())->method('prepare');
        $this->expectException(\InvalidArgumentException::class);
        (new DashboardPreferences($db))->reset(0);
    }

    public function testResetTargetsOnlyTheSpecifiedUser(): void
    {
        $statement = $this->createMock(PDOStatement::class);
        $statement->expects(self::once())->method('execute')->with([9])->willReturn(true);
        $db = $this->createMock(PDO::class);
        $db->expects(self::once())->method('prepare')->with('DELETE FROM user_dashboard_preferences WHERE user_id = ?')->willReturn($statement);
        (new DashboardPreferences($db))->reset(9);
    }
}
