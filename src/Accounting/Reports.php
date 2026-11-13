<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

use Brick\Math\BigDecimal;
use PDO;

final class Reports
{
    public function __construct(private PDO $db)
    {
    }

    /** @return array{accounts: list<array<string, mixed>>, assets: string, liabilities: string, equity: string, unclosed_earnings: string, income: string, expenses: string, profit: string, equation: string} */
    public function financial(string $start, string $end): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($start > $end) {
            throw new AccountingError('Report end precedes its start.');
        }
        $sql = "SELECT a.id, a.code, a.name, a.category, a.currency,
            COALESCE(SUM(CASE WHEN j.entry_date < ? THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END), 0) AS opening,
            COALESCE(SUM(CASE WHEN j.entry_date >= ? THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END), 0) AS movement,
            COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END), 0) AS closing
            FROM accounts a
            LEFT JOIN (journal_lines l JOIN journals j ON j.id = l.journal_id AND j.status = 'posted' AND j.entry_date <= ?) ON l.account_id = a.id
            GROUP BY a.id, a.code, a.name, a.category, a.currency ORDER BY a.code";
        $statement = $this->db->prepare($sql);
        $statement->execute([$start, $start, $end]);
        $rows = $statement->fetchAll();
        $totals = array_fill_keys(['asset', 'liability', 'equity', 'income', 'expense'], BigDecimal::zero());
        $period = $totals;
        foreach ($rows as $row) {
            $totals[$row['category']] = $totals[$row['category']]->plus($row['closing']);
            $period[$row['category']] = $period[$row['category']]->plus($row['movement']);
        }
        $earnings = $totals['income']->plus($totals['expense'])->negated();
        return [
            'accounts' => $rows, 'assets' => (string) $totals['asset'],
            'liabilities' => (string) $totals['liability']->negated(),
            'equity' => (string) $totals['equity']->negated(),
            'unclosed_earnings' => (string) $earnings,
            'income' => (string) $period['income']->negated(),
            'expenses' => (string) $period['expense'],
            'profit' => (string) $period['income']->plus($period['expense'])->negated(),
            'equation' => (string) $totals['asset']->plus($totals['liability'])->plus($totals['equity'])->minus($earnings),
        ];
    }

    /** @return array{opening: string, lines: list<array<string, mixed>>} */
    public function generalLedger(string $start, string $end, int $account): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($account < 1 || $start > $end) {
            throw new AccountingError('Choose an account and a valid date range.');
        }
        $opening = $this->db->prepare("SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END), 0) FROM journal_lines l JOIN journals j ON j.id = l.journal_id WHERE l.account_id = ? AND j.status = 'posted' AND j.entry_date < ?");
        $opening->execute([$account, $start]);
        $running = BigDecimal::of((string) $opening->fetchColumn());
        $result = ['opening' => (string) $running, 'lines' => []];
        $statement = $this->db->prepare("SELECT j.id AS journal_id, j.entry_date, j.description, j.kind, l.side, l.currency, l.amount, l.rate, l.base_amount, l.position_delta FROM journal_lines l JOIN journals j ON j.id = l.journal_id WHERE l.account_id = ? AND j.status = 'posted' AND j.entry_date BETWEEN ? AND ? ORDER BY j.entry_date, j.id, l.id");
        $statement->execute([$account, $start, $end]);
        foreach ($statement->fetchAll() as $line) {
            $value = BigDecimal::of($line['base_amount']);
            $running = $running->plus($line['side'] === 'debit' ? $value : $value->negated());
            $line['running'] = (string) $running;
            $result['lines'][] = $line;
        }
        return $result;
    }

    /** @param list<list<string>> $rows */
    public static function csv(array $rows): string
    {
        $stream = fopen('php://temp', 'w+');
        if ($stream === false) {
            throw new \RuntimeException('Cannot create CSV stream.');
        }
        foreach ($rows as $row) {
            $safe = array_map(static fn (string $cell): string => preg_match('/^[\s]*[=+@\-\t\r]/u', $cell) && !preg_match('/^-\d+(?:\.\d+)?$/D', $cell) ? "'".$cell : $cell, $row);
            if (fputcsv($stream, $safe, ',', '"', '', "\r\n") === false) {
                throw new \RuntimeException('Cannot write CSV.');
            }
        }
        rewind($stream);
        $csv = stream_get_contents($stream);
        fclose($stream);
        if ($csv === false) {
            throw new \RuntimeException('Cannot read CSV.');
        }
        return $csv;
    }
}
