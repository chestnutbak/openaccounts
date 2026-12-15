<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use Brick\Math\BigDecimal;
use OpenAccounts\Accounting\ExpenseReceipts;
use PDO;

final class DashboardData
{
    public function __construct(private PDO $db, private int $schema)
    {
    }

    public static function upcomingPeriodEnd(string $period, string $start, string $end): string
    {
        return match ($period) {
            'month' => (new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d'),
            'quarter' => (new \DateTimeImmutable($start))->modify('+3 months -1 day')->format('Y-m-d'),
            'year' => substr($start, 0, 4).'-12-31',
            'custom' => $end,
            default => throw new \InvalidArgumentException('Choose a valid dashboard period.'),
        };
    }

    /** @return array{in: string, out: string} */
    public function cashFlows(string $start, string $end, ?int $accountId, ?int $fundId): array
    {
        if (($accountId === null) === ($fundId === null)) {
            throw new \InvalidArgumentException('Choose exactly one account or fund.');
        }
        $join = '';
        $condition = 'l.account_id = ?';
        if ($fundId !== null) {
            if ($this->schema >= 8) {
                $join = 'LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id LEFT JOIN funds df ON df.account_id = l.account_id AND df.is_default = 1';
                $condition = 'COALESCE(jaf.fund_id, df.id) = ?';
            } else {
                $join = 'LEFT JOIN journal_funds jf ON jf.journal_id = j.id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of';
                $condition = 'COALESCE(jf.fund_id, original.fund_id, 1) = ?';
            }
        }
        $query = $this->db->prepare("SELECT SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END) AS movement
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id
            $join WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? AND $condition GROUP BY j.id");
        $query->execute([$start, $end, $accountId ?? $fundId]);
        $in = BigDecimal::zero();
        $out = BigDecimal::zero();
        foreach ($query as $row) {
            $movement = BigDecimal::of((string) $row['movement']);
            if ($movement->isPositive()) {
                $in = $in->plus($movement);
            } else {
                $out = $out->minus($movement);
            }
        }
        if ($fundId !== null && $this->schema >= 7) {
            $transfers = $this->db->prepare('SELECT from_fund_id, to_fund_id, amount FROM fund_transfers WHERE transfer_date BETWEEN ? AND ? AND (from_fund_id = ? OR to_fund_id = ?)');
            $transfers->execute([$start, $end, $fundId, $fundId]);
            foreach ($transfers as $transfer) {
                if ((int) $transfer['to_fund_id'] === $fundId) {
                    $in = $in->plus($transfer['amount']);
                } else {
                    $out = $out->plus($transfer['amount']);
                }
            }
        }
        return ['in' => (string) $in, 'out' => (string) $out];
    }

    /** @return array{transactions: list<array<string, mixed>>, invoices: list<array<string, mixed>>} */
    public function upcoming(string $start, string $end, string $today, bool $invoicesEnabled): array
    {
        $lastDay = (new \DateTimeImmutable($today))->modify('+30 days')->format('Y-m-d');
        $first = max($start, $today);
        $last = min($end, $lastDay);
        $result = ['transactions' => [], 'invoices' => []];
        if ($first > $last) {
            return $result;
        }
        $journals = $this->db->prepare("SELECT id, entry_date AS date, description, 'journal' AS activity_type FROM journals WHERE status = 'posted' AND entry_date > ? AND entry_date BETWEEN ? AND ? ORDER BY entry_date, id");
        $journals->execute([$today, $first, $last]);
        $result['transactions'] = $journals->fetchAll();
        if ($this->schema >= 7) {
            $transfers = $this->db->prepare("SELECT id, transfer_date AS date, description, 'fund_transfer' AS activity_type FROM fund_transfers WHERE transfer_date > ? AND transfer_date BETWEEN ? AND ? ORDER BY transfer_date, id");
            $transfers->execute([$today, $first, $last]);
            $result['transactions'] = array_merge($result['transactions'], $transfers->fetchAll());
        }
        usort($result['transactions'], static fn (array $a, array $b): int => [$a['date'], $a['activity_type'], (int) $a['id']] <=> [$b['date'], $b['activity_type'], (int) $b['id']]);
        if ($this->schema >= 2 && $invoicesEnabled) {
            $invoices = $this->db->prepare('SELECT id, number, customer, due_date FROM invoices WHERE due_date BETWEEN ? AND ? ORDER BY due_date, id');
            $invoices->execute([$first, $last]);
            $result['invoices'] = $invoices->fetchAll();
        }
        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function missingReceipts(string $start, string $end): array
    {
        if ($this->schema < 9) {
            return [];
        }
        $query = $this->db->prepare("SELECT j.id, j.entry_date, j.description
            FROM journals j WHERE j.status = 'posted' AND j.kind <> 'reversal' AND j.entry_date BETWEEN ? AND ?
            AND NOT EXISTS (SELECT 1 FROM journals r WHERE r.reversal_of = j.id AND r.status = 'posted')
            AND EXISTS (SELECT 1 FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.journal_id = j.id AND l.side = 'debit' AND a.category = 'expense')
            AND EXISTS (SELECT 1 FROM journal_lines l JOIN money_accounts m ON m.account_id = l.account_id WHERE l.journal_id = j.id AND l.side = 'credit')
            ORDER BY j.entry_date DESC, j.id DESC");
        $query->execute([$start, $end]);
        $receipts = new ExpenseReceipts($this->db);
        $result = [];
        foreach ($query as $journal) {
            if ($receipts->forJournal((int) $journal['id']) === []) {
                $result[] = $journal;
            }
        }
        return $result;
    }

    /** @return list<array<string, mixed>> */
    public function pastDueDates(string $start, string $end, string $today, bool $invoicesEnabled): array
    {
        if ($this->schema < 2 || !$invoicesEnabled) {
            return [];
        }
        $query = $this->db->prepare('SELECT id, number, customer, due_date FROM invoices WHERE due_date BETWEEN ? AND ? AND due_date < ? ORDER BY due_date, id');
        $query->execute([$start, $end, $today]);
        return $query->fetchAll();
    }
}
