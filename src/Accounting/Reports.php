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
        $merged = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 22;
        $mergeJoin = $merged ? 'LEFT JOIN category_merges cm ON cm.source_id = l.account_id' : '';
        $accountId = $merged ? 'COALESCE(cm.target_id, l.account_id)' : 'l.account_id';
        $excludeMerged = $merged ? 'WHERE NOT EXISTS (SELECT 1 FROM category_merges hidden WHERE hidden.source_id = a.id)' : '';
        $sql = "SELECT a.id, a.code, a.name, a.category, a.currency,
            COALESCE(SUM(CASE WHEN j.entry_date < ? THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END), 0) AS opening,
            COALESCE(SUM(CASE WHEN j.entry_date >= ? THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END), 0) AS movement,
            COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END), 0) AS closing
            FROM accounts a
            LEFT JOIN (journal_lines l JOIN journals j ON j.id = l.journal_id AND j.status = 'posted' AND j.entry_date <= ? $mergeJoin) ON $accountId = a.id
            $excludeMerged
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
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($version >= 22) {
            $destination = $this->db->prepare('SELECT target_id FROM category_merges WHERE source_id = ?');
            $destination->execute([$account]);
            $mergedInto = $destination->fetchColumn();
            if ($mergedInto !== false) {
                $account = (int) $mergedInto;
            }
        }
        $mergeJoin = $version >= 22 ? 'LEFT JOIN category_merges cm ON cm.source_id = l.account_id' : '';
        $accountId = $version >= 22 ? 'COALESCE(cm.target_id, l.account_id)' : 'l.account_id';
        $opening = $this->db->prepare("SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END), 0) FROM journal_lines l JOIN journals j ON j.id = l.journal_id $mergeJoin WHERE $accountId = ? AND j.status = 'posted' AND j.entry_date < ?");
        $opening->execute([$account, $start]);
        $running = BigDecimal::of((string) $opening->fetchColumn());
        $result = ['opening' => (string) $running, 'lines' => []];
        $funds = $version >= 8
            ? '(SELECT GROUP_CONCAT(DISTINCT f.name ORDER BY f.name SEPARATOR \', \') FROM journal_account_funds af JOIN funds f ON f.id = af.fund_id WHERE af.journal_id = j.id)'
            : ($version >= 5 ? '(SELECT f.name FROM journal_funds jf JOIN funds f ON f.id = jf.fund_id WHERE jf.journal_id = COALESCE(j.reversal_of, j.id))' : 'NULL');
        $statement = $this->db->prepare("SELECT j.id AS journal_id, j.entry_date, j.description, j.kind, l.side, l.currency, l.amount, l.rate, l.base_amount, l.position_delta, $funds AS funds FROM journal_lines l JOIN journals j ON j.id = l.journal_id $mergeJoin WHERE $accountId = ? AND j.status = 'posted' AND j.entry_date BETWEEN ? AND ? ORDER BY j.entry_date, j.id, l.id");
        $statement->execute([$account, $start, $end]);
        foreach ($statement->fetchAll() as $line) {
            $value = BigDecimal::of($line['base_amount']);
            $running = $running->plus($line['side'] === 'debit' ? $value : $value->negated());
            $line['running'] = (string) $running;
            $result['lines'][] = $line;
        }
        return $result;
    }

    /**
     * Fund attribution is possible only when the journal has one cash fund and
     * its cash movement equals its income less expenses.
     *
     * @return array{rows: list<array<string, mixed>>, income: string, expenses: string, unassigned: int}
     */
    public function categoryStatement(string $start, string $end, ?int $fund = null): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($start > $end || ($fund !== null && $fund < 1)) {
            throw new AccountingError('Choose a valid report filter and date range.');
        }
        $allowed = [];
        $unassigned = 0;
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($fund !== null) {
            if ($version < 5) {
                throw new AccountingError('Fund reports need a database update.');
            }
            $exists = $this->db->prepare('SELECT COUNT(*) FROM funds WHERE id = ?');
            $exists->execute([$fund]);
            if (!(int) $exists->fetchColumn()) {
                throw new AccountingError('Choose a valid fund.');
            }
            $allocation = $version >= 8 ? 'COALESCE(jaf.fund_id, df.id)' : 'COALESCE(jf.fund_id, original.fund_id, 1)';
            $join = $version >= 8
                ? 'LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id LEFT JOIN funds df ON df.account_id = l.account_id AND df.is_default = 1'
                : 'LEFT JOIN journal_funds jf ON jf.journal_id = j.id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of';
            $cashQuery = $this->db->prepare("SELECT j.id, $allocation AS fund_id, COUNT(DISTINCT l.account_id) AS account_count, SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END) AS movement
                FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id $join
                WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? GROUP BY j.id, $allocation");
            $cashQuery->execute([$start, $end]);
            $cash = [];
            foreach ($cashQuery as $row) {
                $cash[(int) $row['id']][] = $row;
            }
            $journalQuery = $this->db->prepare("SELECT j.id, SUM(CASE WHEN a.category IN ('income', 'expense') THEN CASE WHEN l.side = 'debit' THEN -l.base_amount ELSE l.base_amount END ELSE 0 END) AS net,
                SUM(CASE WHEN a.category NOT IN ('income', 'expense') AND m.account_id IS NULL THEN 1 ELSE 0 END) AS other_lines
                FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN accounts a ON a.id = l.account_id LEFT JOIN money_accounts m ON m.account_id = l.account_id
                WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? GROUP BY j.id HAVING SUM(a.category IN ('income', 'expense')) > 0");
            $journalQuery->execute([$start, $end]);
            foreach ($journalQuery as $journal) {
                $parts = $cash[(int) $journal['id']] ?? [];
                if (count($parts) !== 1 || $parts[0]['fund_id'] === null || (int) $parts[0]['account_count'] !== 1 || (int) $journal['other_lines'] !== 0 || !BigDecimal::of((string) $parts[0]['movement'])->isEqualTo((string) $journal['net'])) {
                    ++$unassigned;
                } elseif ((int) $parts[0]['fund_id'] === $fund) {
                    $allowed[(int) $journal['id']] = true;
                }
            }
        }
        $mergeJoin = $version >= 22 ? 'LEFT JOIN category_merges cm ON cm.source_id = l.account_id' : '';
        $accountId = $version >= 22 ? 'COALESCE(cm.target_id, l.account_id)' : 'l.account_id';
        $statement = $this->db->prepare("SELECT j.id AS journal_id, a.id, a.code, a.name, a.category, l.side, l.base_amount
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id $mergeJoin JOIN accounts a ON a.id = $accountId
            WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? AND a.category IN ('income', 'expense') ORDER BY a.category, a.code, a.id");
        $statement->execute([$start, $end]);
        $rows = [];
        $totals = ['income' => BigDecimal::zero(), 'expense' => BigDecimal::zero()];
        foreach ($statement as $line) {
            if ($fund !== null && !isset($allowed[(int) $line['journal_id']])) {
                continue;
            }
            $category = $line['category'];
            $amount = BigDecimal::of((string) $line['base_amount']);
            if (($category === 'income' && $line['side'] === 'debit') || ($category === 'expense' && $line['side'] === 'credit')) {
                $amount = $amount->negated();
            }
            $id = (int) $line['id'];
            if (!isset($rows[$id])) {
                $rows[$id] = ['code' => $line['code'], 'name' => $line['name'], 'category' => $category, 'amount' => BigDecimal::zero()];
            }
            $rows[$id]['amount'] = $rows[$id]['amount']->plus($amount);
            $totals[$category] = $totals[$category]->plus($amount);
        }
        foreach ($rows as &$row) {
            $row['amount'] = (string) $row['amount'];
        }
        unset($row);
        return ['rows' => array_values($rows), 'income' => (string) $totals['income'], 'expenses' => (string) $totals['expense'], 'unassigned' => $unassigned];
    }

    /** @return array{opening: string, lines: list<array<string, mixed>>, closing: string} */
    public function register(string $start, string $end, ?int $account, ?int $fund): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($start > $end || (($account === null) === ($fund === null))) {
            throw new AccountingError('Choose one account or fund and a valid date range.');
        }
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        $openingDate = $start === '1000-01-01' ? null : (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $join = '';
        if ($fund !== null) {
            if ($version < 5 || $fund < 1) {
                throw new AccountingError('Choose a valid fund.');
            }
            $funds = array_column($this->fundBalances($openingDate ?? $end), null, 'id');
            if (!isset($funds[$fund])) {
                throw new AccountingError('Choose a valid fund.');
            }
            $opening = $openingDate === null ? '0' : $funds[$fund]['balance'];
            $join = $version >= 8
                ? 'LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id LEFT JOIN funds df ON df.account_id = l.account_id AND df.is_default = 1'
                : 'LEFT JOIN journal_funds jf ON jf.journal_id = j.id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of';
            $filter = $version >= 8 ? 'COALESCE(jaf.fund_id, df.id) = ?' : 'COALESCE(jf.fund_id, original.fund_id, 1) = ?';
            $selected = $fund;
        } else {
            $check = $this->db->prepare('SELECT COUNT(*) FROM money_accounts WHERE account_id = ?');
            $check->execute([$account]);
            if (!(int) $check->fetchColumn()) {
                throw new AccountingError('Choose a valid account.');
            }
            $opening = $this->generalLedger($start, $end, $account)['opening'];
            $filter = 'l.account_id = ?';
            $selected = $account;
        }
        $categoryMerge = $version >= 22 ? 'LEFT JOIN category_merges cm ON cm.source_id = x.account_id' : '';
        $categoryAccount = $version >= 22 ? 'COALESCE(cm.target_id, x.account_id)' : 'x.account_id';
        $statement = $this->db->prepare("SELECT j.id AS journal_id, l.id AS line_id, j.entry_date, j.description, l.side, l.base_amount,
            (SELECT GROUP_CONCAT(DISTINCT a.name ORDER BY a.code SEPARATOR ', ') FROM journal_lines x $categoryMerge JOIN accounts a ON a.id = $categoryAccount WHERE x.journal_id = j.id AND a.category IN ('income', 'expense')) AS category
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id $join
            WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? AND $filter ORDER BY j.entry_date, j.id, l.id");
        $statement->execute([$start, $end, $selected]);
        $lines = $statement->fetchAll();
        foreach ($lines as &$line) {
            $line['sort'] = '0-'.str_pad((string) $line['journal_id'], 20, '0', STR_PAD_LEFT).'-'.str_pad((string) $line['line_id'], 20, '0', STR_PAD_LEFT);
        }
        unset($line);
        if ($fund !== null && $version >= 7) {
            $transfers = $this->db->prepare('SELECT id, transfer_date AS entry_date, description, from_fund_id, amount FROM fund_transfers WHERE transfer_date BETWEEN ? AND ? AND (from_fund_id = ? OR to_fund_id = ?)');
            $transfers->execute([$start, $end, $fund, $fund]);
            foreach ($transfers as $transfer) {
                $lines[] = ['journal_id' => null, 'entry_date' => $transfer['entry_date'], 'description' => $transfer['description'], 'side' => (int) $transfer['from_fund_id'] === $fund ? 'credit' : 'debit', 'base_amount' => $transfer['amount'], 'category' => null, 'sort' => '1-'.str_pad((string) $transfer['id'], 20, '0', STR_PAD_LEFT)];
            }
        }
        usort($lines, static fn (array $a, array $b): int => [$a['entry_date'], $a['sort']] <=> [$b['entry_date'], $b['sort']]);
        $running = BigDecimal::of((string) $opening);
        foreach ($lines as &$line) {
            $amount = BigDecimal::of((string) $line['base_amount']);
            $running = $line['side'] === 'debit' ? $running->plus($amount) : $running->minus($amount);
            $line['running'] = (string) $running;
        }
        unset($line);
        return ['opening' => (string) $opening, 'lines' => $lines, 'closing' => (string) $running];
    }

    /** @return list<array{id: int, name: string, active: bool, balance: string, empty: bool, account_id: ?int, account: ?string, is_default: bool}> */
    public function fundBalances(string $end): array
    {
        Amounts::date($end);
        $balances = [];
        $funds = [];
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        $active = $version >= 7 ? 'f.active' : '1 AS active';
        $owner = $version >= 8 ? 'f.account_id, a.name AS account, f.is_default' : 'NULL AS account_id, NULL AS account, (f.id = 1) AS is_default';
        $join = $version >= 8 ? ' LEFT JOIN accounts a ON a.id = f.account_id' : '';
        foreach ($this->db->query('SELECT f.id, f.name, '.$active.', '.$owner.' FROM funds f'.$join.' ORDER BY f.name, f.id')->fetchAll() as $fund) {
            $balances[(int) $fund['id']] = BigDecimal::zero();
            $funds[] = ['id' => (int) $fund['id'], 'name' => $fund['name'], 'active' => (bool) $fund['active'], 'account_id' => $fund['account_id'] === null ? null : (int) $fund['account_id'], 'account' => $fund['account'], 'is_default' => (bool) $fund['is_default']];
        }
        $allocation = $version >= 8 ? 'COALESCE(jaf.fund_id, default_fund.id)' : 'COALESCE(jf.fund_id, original.fund_id, 1)';
        $allocationJoin = $version >= 8 ? 'LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id LEFT JOIN funds default_fund ON default_fund.account_id = l.account_id AND default_fund.is_default = 1' : 'LEFT JOIN journal_funds jf ON jf.journal_id = j.id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of';
        $statement = $this->db->prepare("SELECT $allocation AS fund_id, SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END) AS balance
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id
            $allocationJoin
            WHERE j.status = 'posted' AND j.entry_date <= ? GROUP BY $allocation");
        $statement->execute([$end]);
        foreach ($statement->fetchAll() as $row) {
            $id = (int) $row['fund_id'];
            if (!isset($balances[$id])) {
                throw new AccountingError('A transaction refers to a missing fund.');
            }
            $balances[$id] = BigDecimal::of($row['balance']);
        }
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 7) {
            $transfers = $this->db->prepare('SELECT from_fund_id, to_fund_id, SUM(amount) AS amount FROM fund_transfers WHERE transfer_date <= ? GROUP BY from_fund_id, to_fund_id');
            $transfers->execute([$end]);
            foreach ($transfers->fetchAll() as $transfer) {
                $from = (int) $transfer['from_fund_id'];
                $to = (int) $transfer['to_fund_id'];
                if (!isset($balances[$from], $balances[$to])) {
                    throw new AccountingError('A transfer refers to a missing fund.');
                }
                $balances[$from] = $balances[$from]->minus($transfer['amount']);
                $balances[$to] = $balances[$to]->plus($transfer['amount']);
            }
        }
        foreach ($funds as &$fund) {
            $balance = $balances[$fund['id']];
            $fund['balance'] = (string) $balance;
            $fund['empty'] = $balance->isZero();
        }
        unset($fund);
        return $funds;
    }

    /** @return array{funds: list<array<string, mixed>>, totals: array<string, string>} */
    public function fundActivity(string $start, string $end): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($start > $end) {
            throw new AccountingError('Report end precedes its start.');
        }
        $openingDate = $start === '1000-01-01' ? null : (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
        $opening = $openingDate === null ? [] : array_column($this->fundBalances($openingDate), 'balance', 'id');
        $ending = $this->fundBalances($end);
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        $activeAccounts = $version >= 8 ? array_map('intval', $this->db->query('SELECT m.account_id FROM money_accounts m JOIN accounts a ON a.id = m.account_id WHERE a.active = 1')->fetchAll(PDO::FETCH_COLUMN)) : [];
        $allocation = $version >= 8 ? 'COALESCE(jaf.fund_id, default_fund.id)' : 'COALESCE(jf.fund_id, original.fund_id, 1)';
        $join = $version >= 8
            ? 'LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id LEFT JOIN funds default_fund ON default_fund.account_id = l.account_id AND default_fund.is_default = 1'
            : 'LEFT JOIN journal_funds jf ON jf.journal_id = j.id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of';
        $query = $this->db->prepare("SELECT j.id, $allocation AS fund_id, COUNT(DISTINCT l.account_id) AS account_count,
            SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END) AS movement
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id
            $join WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? GROUP BY j.id, $allocation");
        $query->execute([$start, $end]);
        $cash = [];
        $cashAccounts = [];
        foreach ($query as $row) {
            if ($row['fund_id'] === null) {
                throw new AccountingError('A transaction refers to a missing fund.');
            }
            $cash[(int) $row['id']][(int) $row['fund_id']] = BigDecimal::of((string) $row['movement']);
            $cashAccounts[(int) $row['id']][(int) $row['fund_id']] = (int) $row['account_count'];
        }
        $query = $this->db->prepare("SELECT j.id,
            SUM(CASE WHEN a.category = 'income' THEN CASE WHEN l.side = 'credit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS income,
            SUM(CASE WHEN a.category = 'expense' THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS expense,
            SUM(CASE WHEN a.category NOT IN ('income', 'expense') AND m.account_id IS NULL THEN 1 ELSE 0 END) AS other_lines
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN accounts a ON a.id = l.account_id LEFT JOIN money_accounts m ON m.account_id = l.account_id
            WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? GROUP BY j.id");
        $query->execute([$start, $end]);
        $income = $expenses = [];
        foreach ($query as $row) {
            $funds = $cash[(int) $row['id']] ?? [];
            if (count($funds) !== 1 || (int) $row['other_lines'] !== 0) {
                continue;
            }
            $fund = (int) array_key_first($funds);
            if ($cashAccounts[(int) $row['id']][$fund] !== 1) {
                continue;
            }
            $in = BigDecimal::of((string) $row['income']);
            $out = BigDecimal::of((string) $row['expense']);
            if (!$funds[$fund]->isEqualTo($in->minus($out))) {
                continue;
            }
            $income[$fund] = ($income[$fund] ?? BigDecimal::zero())->plus($in);
            $expenses[$fund] = ($expenses[$fund] ?? BigDecimal::zero())->plus($out);
        }
        $totals = array_fill_keys(['opening', 'income', 'expenses', 'adjustments', 'net', 'ending'], BigDecimal::zero());
        $funds = [];
        foreach ($ending as $fund) {
            if (!$fund['active'] || ($version >= 8 && ($fund['account_id'] === null || !in_array($fund['account_id'], $activeAccounts, true)))) {
                continue;
            }
            $id = $fund['id'];
            $begin = BigDecimal::of($openingDate === null ? '0' : (string) $opening[$id]);
            $endBalance = BigDecimal::of($fund['balance']);
            $in = $income[$id] ?? BigDecimal::zero();
            $out = $expenses[$id] ?? BigDecimal::zero();
            $net = $endBalance->minus($begin);
            $values = ['opening' => $begin, 'income' => $in, 'expenses' => $out,
                'adjustments' => $net->minus($in)->plus($out), 'net' => $net, 'ending' => $endBalance];
            foreach ($values as $key => $value) {
                $totals[$key] = $totals[$key]->plus($value);
                $fund[$key] = (string) $value;
            }
            $funds[] = $fund;
        }
        return ['funds' => $funds, 'totals' => array_map(static fn (BigDecimal $value): string => (string) $value, $totals)];
    }

    /** @return array{funds: list<array{id: int, name: string, active: bool, balance: string, empty: bool, account_id: ?int, account: ?string, is_default: bool}>, months: list<array<string, mixed>>, bank_total: string, fund_total: string, difference: string} */
    public function funds(string $start, string $end): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($start > $end) {
            throw new AccountingError('Report end precedes its start.');
        }
        $funds = $this->fundBalances($end);
        $fundTotal = BigDecimal::zero();
        foreach ($funds as $fund) {
            $fundTotal = $fundTotal->plus($fund['balance']);
        }
        $bank = $this->db->prepare("SELECT COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END), 0)
            FROM money_accounts m JOIN journal_lines l ON l.account_id = m.account_id JOIN journals j ON j.id = l.journal_id
            WHERE j.status = 'posted' AND j.entry_date <= ?");
        $bank->execute([$end]);
        $bankTotal = BigDecimal::of((string) $bank->fetchColumn());
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        $cashFund = $version >= 8 ? 'COALESCE(ja.fund_id, df.id)' : 'COALESCE(jf.fund_id, original.fund_id, 1)';
        $cashJoin = $version >= 8 ? 'LEFT JOIN journal_account_funds ja ON ja.journal_id = j.id AND ja.account_id = cl.account_id LEFT JOIN funds df ON df.account_id = cl.account_id AND df.is_default = 1' : '';
        $cashFrom = "FROM journal_lines cl JOIN money_accounts cm ON cm.account_id = cl.account_id $cashJoin WHERE cl.journal_id = j.id";
        $monthlyFund = "CASE WHEN (SELECT COUNT(DISTINCT $cashFund) $cashFrom) = 1
            AND (SELECT COUNT(DISTINCT cl.account_id) $cashFrom) = 1
            AND (SELECT COUNT(*) $cashFrom) = (SELECT COUNT($cashFund) $cashFrom)
            AND NOT EXISTS (SELECT 1 FROM journal_lines ol JOIN accounts oa ON oa.id = ol.account_id LEFT JOIN money_accounts om ON om.account_id = ol.account_id WHERE ol.journal_id = j.id AND oa.category NOT IN ('income', 'expense') AND om.account_id IS NULL)
            AND (SELECT SUM(CASE WHEN cl.side = 'debit' THEN cl.base_amount ELSE -cl.base_amount END) $cashFrom)
                = (SELECT SUM(CASE WHEN il.side = 'credit' THEN il.base_amount ELSE -il.base_amount END) FROM journal_lines il JOIN accounts ia ON ia.id = il.account_id WHERE il.journal_id = j.id AND ia.category IN ('income', 'expense'))
            THEN (SELECT MIN($cashFund) $cashFrom) ELSE NULL END";
        $fundAccount = $version >= 8 ? 'fa.name' : 'NULL';
        $fundAccountJoin = $version >= 8 ? 'LEFT JOIN accounts fa ON fa.id = f.account_id' : '';
        $monthly = $this->db->prepare("SELECT DATE_FORMAT(j.entry_date, '%Y-%m') AS month, f.id AS fund_id, COALESCE(f.name, 'Unassigned (ambiguous or non-cash)') AS fund, $fundAccount AS fund_account,
            SUM(CASE WHEN a.category = 'income' THEN CASE WHEN l.side = 'credit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS income,
            SUM(CASE WHEN a.category = 'expense' THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS expenses
            FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN accounts a ON a.id = l.account_id
            LEFT JOIN journal_funds jf ON jf.journal_id = j.id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of
            LEFT JOIN funds f ON f.id = $monthlyFund
            $fundAccountJoin
            WHERE j.status = 'posted' AND j.entry_date BETWEEN ? AND ? AND a.category IN ('income', 'expense')
            GROUP BY DATE_FORMAT(j.entry_date, '%Y-%m'), f.id, f.name".($version >= 8 ? ', fa.name' : '').' ORDER BY month DESC, f.name, f.id');
        $monthly->execute([$start, $end]);
        return [
            'funds' => $funds, 'months' => $monthly->fetchAll(), 'bank_total' => (string) $bankTotal,
            'fund_total' => (string) $fundTotal, 'difference' => (string) $bankTotal->minus($fundTotal),
        ];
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
