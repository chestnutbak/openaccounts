<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

use Brick\Math\BigDecimal;
use OpenAccounts\Infrastructure\Database;
use PDO;

final class CashFlow
{
    public function __construct(private PDO $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function classifications(): array
    {
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($version < 18) {
            return [];
        }
        $unmerged = $version >= 22 ? 'AND NOT EXISTS (SELECT 1 FROM category_merges cm WHERE cm.source_id = a.id)' : '';
        return $this->db->query("SELECT a.id, a.code, a.name, a.category, a.active, c.classification
            FROM accounts a LEFT JOIN money_accounts m ON m.account_id = a.id
            LEFT JOIN cash_flow_classifications c ON c.account_id = a.id
            WHERE a.is_group = 0 AND m.account_id IS NULL $unmerged ORDER BY a.code, a.id")->fetchAll();
    }

    public function classify(int $actor, int $account, string $classification): void
    {
        Database::transaction($this->db, function () use ($actor, $account, $classification): void {
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $user = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $user->execute([$actor]);
            if ($user->fetchColumn() !== 'admin') {
                throw new AccountingError('You do not have permission to change this data.');
            }
            $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($version < 18) {
                throw new AccountingError('Cash-flow classifications need a database update.');
            }
            if (!in_array($classification, ['', 'operating', 'investing', 'financing'], true)) {
                throw new AccountingError('Choose a valid cash-flow classification.');
            }
            $unmerged = $version >= 22 ? 'AND NOT EXISTS (SELECT 1 FROM category_merges cm WHERE cm.source_id = a.id)' : '';
            $query = $this->db->prepare("SELECT a.id, c.classification FROM accounts a LEFT JOIN money_accounts m ON m.account_id = a.id LEFT JOIN cash_flow_classifications c ON c.account_id = a.id WHERE a.id = ? AND a.is_group = 0 AND m.account_id IS NULL $unmerged");
            $query->execute([$account]);
            $row = $query->fetch();
            if (!$row) {
                throw new AccountingError('Choose a valid non-cash posting account.');
            }
            $before = $row['classification'];
            $after = $classification === '' ? null : $classification;
            if ($before === $after) {
                return;
            }
            if ($after === null) {
                $this->db->prepare('DELETE FROM cash_flow_classifications WHERE account_id = ?')->execute([$account]);
            } else {
                $this->db->prepare('INSERT INTO cash_flow_classifications (account_id, classification) VALUES (?, ?) ON DUPLICATE KEY UPDATE classification = VALUES(classification)')->execute([$account, $after]);
            }
            Database::audit($this->db, $actor, 'report.cash_flow_classification', ['account' => $account, 'before' => $before, 'after' => $after]);
        });
    }

    /** @return array{opening: string, ending: string, difference: string, buckets: array<string, array{in: string, out: string, net: string}>, unclassified: list<array<string, mixed>>} */
    public function report(string $start, string $end): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($start > $end) {
            throw new AccountingError('Report end precedes its start.');
        }
        return Database::transaction($this->db, fn (): array => $this->buildReport($start, $end));
    }

    /** @return array{opening: string, ending: string, difference: string, buckets: array<string, array{in: string, out: string, net: string}>, unclassified: list<array<string, mixed>>} */
    private function buildReport(string $start, string $end): array
    {
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($version < 3) {
            throw new AccountingError('Cash-flow reports need a database update.');
        }
        $balances = $this->db->prepare("SELECT
            COALESCE(SUM(CASE WHEN j.entry_date < ? THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END), 0) AS opening,
            COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END), 0) AS ending
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id
            WHERE j.status = 'posted' AND j.entry_date <= ?");
        $balances->execute([$start, $end]);
        $balance = $balances->fetch();
        $mergeJoin = $version >= 22 ? 'LEFT JOIN category_merges cm ON cm.source_id = l.account_id' : '';
        $classificationAccount = $version >= 22 ? 'COALESCE(cm.target_id, l.account_id)' : 'l.account_id';
        $join = $version >= 18 ? "$mergeJoin LEFT JOIN cash_flow_classifications c ON c.account_id = $classificationAccount" : '';
        $classification = $version >= 18 ? 'c.classification' : 'NULL';
        $journals = $this->db->prepare("SELECT j.id, j.entry_date, j.description,
            SUM(CASE WHEN m.account_id IS NOT NULL THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS movement,
            COUNT(DISTINCT CASE WHEN m.account_id IS NOT NULL THEN l.side END) AS cash_directions,
            SUM(CASE WHEN m.account_id IS NULL THEN 1 ELSE 0 END) AS counter_count,
            SUM(CASE WHEN m.account_id IS NULL AND $classification IS NULL THEN 1 ELSE 0 END) AS unknown_count,
            COUNT(DISTINCT CASE WHEN m.account_id IS NULL THEN $classification END) AS class_count,
            MIN(CASE WHEN m.account_id IS NULL THEN $classification END) AS classification
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id
            LEFT JOIN money_accounts m ON m.account_id = l.account_id $join
            WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ?
            GROUP BY j.id, j.entry_date, j.description
            HAVING SUM(CASE WHEN m.account_id IS NOT NULL THEN 1 ELSE 0 END) > 0
            ORDER BY j.entry_date, j.id");
        $journals->execute([$start, $end]);
        $buckets = [];
        foreach (['operating', 'investing', 'financing', 'unclassified'] as $key) {
            $buckets[$key] = ['in' => BigDecimal::zero(), 'out' => BigDecimal::zero(), 'net' => BigDecimal::zero()];
        }
        $unclassified = [];
        foreach ($journals as $journal) {
            $movement = BigDecimal::of((string) $journal['movement']);
            if ((int) $journal['counter_count'] === 0 && $movement->isZero()) {
                continue;
            }
            $key = (int) $journal['counter_count'] > 0 && (int) $journal['cash_directions'] === 1 && (int) $journal['unknown_count'] === 0 && (int) $journal['class_count'] === 1
                ? $journal['classification'] : 'unclassified';
            $buckets[$key]['net'] = $buckets[$key]['net']->plus($movement);
            if ($movement->isPositive()) {
                $buckets[$key]['in'] = $buckets[$key]['in']->plus($movement);
            } elseif ($movement->isNegative()) {
                $buckets[$key]['out'] = $buckets[$key]['out']->plus($movement->negated());
            }
            if ($key === 'unclassified') {
                $unclassified[] = ['id' => (int) $journal['id'], 'entry_date' => $journal['entry_date'], 'description' => $journal['description'], 'movement' => (string) $movement];
            }
        }
        $net = BigDecimal::zero();
        foreach ($buckets as &$bucket) {
            $net = $net->plus($bucket['net']);
            $bucket = array_map(static fn (BigDecimal $value): string => (string) $value, $bucket);
        }
        unset($bucket);
        return ['opening' => (string) $balance['opening'], 'ending' => (string) $balance['ending'],
            'difference' => (string) BigDecimal::of((string) $balance['ending'])->minus((string) $balance['opening'])->minus($net),
            'buckets' => $buckets, 'unclassified' => $unclassified];
    }
}
