<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

use Brick\Math\BigDecimal;
use OpenAccounts\Infrastructure\Database;
use PDO;

final class EquityClassification
{
    public function __construct(private PDO $db)
    {
    }

    /** @return list<array<string, mixed>> */
    public function classifications(): array
    {
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($version < 20) {
            return [];
        }
        $unmerged = $version >= 22 ? 'AND NOT EXISTS (SELECT 1 FROM category_merges cm WHERE cm.source_id = a.id)' : '';
        return $this->db->query("SELECT a.id, a.code, a.name, a.category, a.active, c.classification
            FROM accounts a LEFT JOIN equity_classifications c ON c.account_id = a.id
            WHERE a.category IN ('equity', 'income', 'expense') AND a.is_group = 0 $unmerged ORDER BY a.code, a.id")->fetchAll();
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
            if ($version < 20) {
                throw new AccountingError('Equity classifications need a database update.');
            }
            if (!in_array($classification, ['', 'unrestricted', 'designated'], true)) {
                throw new AccountingError('Choose a valid equity classification.');
            }
            $unmerged = $version >= 22 ? 'AND NOT EXISTS (SELECT 1 FROM category_merges cm WHERE cm.source_id = a.id)' : '';
            $query = $this->db->prepare("SELECT a.id, c.classification FROM accounts a LEFT JOIN equity_classifications c ON c.account_id = a.id WHERE a.id = ? AND a.category IN ('equity', 'income', 'expense') AND a.is_group = 0 $unmerged");
            $query->execute([$account]);
            $row = $query->fetch();
            if (!$row) {
                throw new AccountingError('Choose an equity, income, or expense posting account.');
            }
            $before = $row['classification'];
            $after = $classification === '' ? null : $classification;
            if ($before === $after) {
                return;
            }
            if ($after === null) {
                $this->db->prepare('DELETE FROM equity_classifications WHERE account_id = ?')->execute([$account]);
            } else {
                $this->db->prepare('INSERT INTO equity_classifications (account_id, classification) VALUES (?, ?) ON DUPLICATE KEY UPDATE classification = VALUES(classification)')->execute([$account, $after]);
            }
            Database::audit($this->db, $actor, 'report.equity_classification', ['account' => $account, 'before' => $before, 'after' => $after]);
        });
    }

    /**
     * @param array{accounts: list<array<string, mixed>>, equity: string, unclosed_earnings: string} $financial
     * @return array{account_classes: array<int, string>, buckets: array<string, string>, earnings_buckets: array<string, string>, unclosed_earnings: string, net_assets: string, difference: string}
     */
    public function breakdown(array $financial): array
    {
        $classes = [];
        foreach ($this->classifications() as $account) {
            if ($account['classification'] !== null) {
                $classes[(int) $account['id']] = $account['classification'];
            }
        }
        $buckets = array_fill_keys(['unrestricted', 'designated', 'unclassified'], BigDecimal::zero());
        $earningsBuckets = $buckets;
        $accountClasses = [];
        foreach ($financial['accounts'] as $account) {
            if (!in_array($account['category'], ['equity', 'income', 'expense'], true)) {
                continue;
            }
            $id = (int) $account['id'];
            $class = $classes[$id] ?? 'unclassified';
            if (!isset($buckets[$class])) {
                throw new \RuntimeException('Invalid stored equity classification.');
            }
            if ($account['category'] === 'equity') {
                $accountClasses[$id] = $class;
                $buckets[$class] = $buckets[$class]->minus((string) $account['closing']);
            } else {
                $earningsBuckets[$class] = $earningsBuckets[$class]->minus((string) $account['closing']);
            }
        }
        $earnings = BigDecimal::of($financial['unclosed_earnings']);
        $netAssets = BigDecimal::of($financial['equity'])->plus($earnings);
        $classifiedTotal = BigDecimal::zero();
        foreach ($buckets as $amount) {
            $classifiedTotal = $classifiedTotal->plus($amount);
        }
        foreach ($earningsBuckets as $amount) {
            $classifiedTotal = $classifiedTotal->plus($amount);
        }
        return ['account_classes' => $accountClasses, 'buckets' => array_map(static fn (BigDecimal $value): string => (string) $value, $buckets),
            'earnings_buckets' => array_map(static fn (BigDecimal $value): string => (string) $value, $earningsBuckets),
            'unclosed_earnings' => (string) $earnings, 'net_assets' => (string) $netAssets, 'difference' => (string) $classifiedTotal->minus($netAssets)];
    }
}
