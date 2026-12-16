<?php

declare(strict_types=1);

namespace OpenAccounts\Authorization;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Amounts;
use OpenAccounts\Accounting\Reports;
use Brick\Math\BigDecimal;
use PDO;

final class ScopedFundAccess
{
    public function __construct(private PDO $db)
    {
    }

    /** @return array<int, bool> */
    public function assignments(int $userId): array
    {
        $query = $this->db->prepare('SELECT fund_id, can_create_expense FROM user_fund_access WHERE user_id = ? ORDER BY fund_id');
        $query->execute([$userId]);
        $assignments = [];
        foreach ($query as $row) {
            $assignments[(int) $row['fund_id']] = (bool) $row['can_create_expense'];
        }
        return $assignments;
    }

    /** @return list<array<string, mixed>> */
    public function funds(int $userId, string $end): array
    {
        $assignments = $this->assignments($userId);
        $funds = (new Reports($this->db))->fundBalances($end);
        return array_values(array_filter(
            $funds,
            static fn (array $fund): bool =>
            isset($assignments[$fund['id']]) && $fund['active'] && !$fund['is_default']
            && $fund['account_id'] !== null
        ));
    }

    /**
     * Only simple, fully attributable cash transactions are exposed. A mixed
     * or multi-account journal is deliberately omitted rather than partially
     * disclosing its lines.
     *
     * @return list<array<string, mixed>>
     */
    public function activity(int $userId, int $fundId, string $start, string $end, int $limit = 20): array
    {
        Amounts::date($start);
        Amounts::date($end);
        if ($start > $end || $limit < 1 || $limit > 100) {
            throw new AccountingError('Choose a valid fund activity period.');
        }
        $assignments = $this->assignments($userId);
        if (!array_key_exists($fundId, $assignments)) {
            throw new AccountingError('Choose an assigned fund.');
        }

        $allocation = 'COALESCE(jaf.fund_id, default_fund.id)';
        $merged = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 22;
        $mergeJoin = $merged ? 'LEFT JOIN category_merges cm ON cm.source_id = l.account_id' : '';
        $accountId = $merged ? 'COALESCE(cm.target_id, l.account_id)' : 'l.account_id';
        $query = $this->db->prepare("SELECT j.id, j.entry_date, j.description,
                MAX(CASE WHEN m.account_id IS NOT NULL THEN l.side END) AS cash_side,
                MAX(CASE WHEN m.account_id IS NOT NULL THEN l.base_amount END) AS cash_amount,
                MAX(CASE WHEN m.account_id IS NULL AND a.category IN ('income', 'expense') THEN a.name END) AS category,
                COUNT(l.id) AS line_count,
                SUM(m.account_id IS NOT NULL) AS cash_count,
                SUM(m.account_id IS NULL AND a.category IN ('income', 'expense')) AS category_count,
                SUM(m.account_id IS NULL AND a.category NOT IN ('income', 'expense')) AS other_count,
                COUNT(DISTINCT CASE WHEN m.account_id IS NOT NULL THEN $allocation END) AS fund_count,
                MAX(CASE WHEN m.account_id IS NOT NULL THEN $allocation END) AS allocated_fund,
                SUM(CASE WHEN m.account_id IS NOT NULL THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS cash_movement,
                SUM(CASE WHEN m.account_id IS NULL AND a.category = 'income' THEN CASE WHEN l.side = 'credit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END)
                  - SUM(CASE WHEN m.account_id IS NULL AND a.category = 'expense' THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS category_movement
            FROM journals j
            JOIN journal_lines l ON l.journal_id = j.id
            $mergeJoin JOIN accounts a ON a.id = $accountId
            LEFT JOIN money_accounts m ON m.account_id = l.account_id
            LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id
            LEFT JOIN funds default_fund ON default_fund.account_id = l.account_id AND default_fund.is_default = 1
            WHERE j.status = 'posted' AND j.kind IN ('normal', 'reversal') AND j.entry_date BETWEEN ? AND ?
            GROUP BY j.id, j.entry_date, j.description
            HAVING line_count = 2 AND cash_count = 1 AND category_count = 1 AND other_count = 0
                AND fund_count = 1 AND allocated_fund = ? AND cash_movement = category_movement
            ORDER BY j.entry_date DESC, j.id DESC LIMIT ".(int) $limit);
        $query->execute([$start, $end, $fundId]);
        $items = $query->fetchAll();
        foreach ($items as &$item) {
            $item['amount'] = $item['cash_side'] === 'debit' ? $item['cash_amount'] : '-'.$item['cash_amount'];
            $item['activity_type'] = 'journal';
            $item['has_receipt'] = false;
        }
        unset($item);

        $transfers = $this->db->prepare("SELECT t.id, t.transfer_date AS entry_date, t.description, t.amount,
                src.name AS source_fund, dst.name AS destination_fund, t.from_fund_id, t.to_fund_id
            FROM fund_transfers t
            JOIN funds src ON src.id = t.from_fund_id
            JOIN funds dst ON dst.id = t.to_fund_id
            WHERE t.transfer_date BETWEEN ? AND ? AND (t.from_fund_id = ? OR t.to_fund_id = ?)
            ORDER BY t.transfer_date DESC, t.id DESC");
        $transfers->execute([$start, $end, $fundId, $fundId]);
        foreach ($transfers as $transfer) {
            if (!isset($assignments[(int) $transfer['from_fund_id']], $assignments[(int) $transfer['to_fund_id']])) {
                continue;
            }
            $transfer['fund'] = $transfer['source_fund'].' → '.$transfer['destination_fund'];
            $transfer['amount'] = (int) $transfer['to_fund_id'] === $fundId ? $transfer['amount'] : '-'.$transfer['amount'];
            $transfer['activity_type'] = 'fund_transfer';
            $transfer['has_receipt'] = false;
            $items[] = $transfer;
        }
        usort($items, static fn (array $a, array $b): int => [$b['entry_date'], (int) $b['id']] <=> [$a['entry_date'], (int) $a['id']]);
        return array_slice($items, 0, $limit);
    }

    public function fundForJournal(int $userId, int $journalId): ?int
    {
        $assignments = $this->assignments($userId);
        $scope = $this->journalScope($journalId);
        if ($scope === null || !isset($assignments[$scope['fund_id']])) {
            return null;
        }
        $policy = new Policy();
        $user = $this->db->prepare('SELECT role FROM users WHERE id = ?');
        $user->execute([$userId]);
        $role = $user->fetchColumn();
        if (!is_string($role) || !$policy->canViewJournal($role, [$scope['fund_id']], $assignments, true, containsSensitiveGeneralDetails: false)) {
            return null;
        }
        return $scope['fund_id'];
    }

    public function fundForReceipt(int $userId, int $receiptId): ?int
    {
        $query = $this->db->prepare('SELECT journal_id FROM expense_receipts WHERE id = ? AND removed_at IS NULL');
        $query->execute([$receiptId]);
        $journal = $query->fetchColumn();
        return $journal === false ? null : $this->fundForJournal($userId, (int) $journal);
    }

    public function canViewFundTransfer(int $userId, int $transferId): bool
    {
        $query = $this->db->prepare('SELECT from_fund_id, to_fund_id FROM fund_transfers WHERE id = ?');
        $query->execute([$transferId]);
        $transfer = $query->fetch();
        if (!$transfer) {
            return false;
        }
        $assignments = $this->assignments($userId);
        $role = $this->db->prepare('SELECT role FROM users WHERE id = ?');
        $role->execute([$userId]);
        $roleValue = $role->fetchColumn();
        $policy = new Policy();
        return is_string($roleValue)
            && $policy->allows($roleValue, 'view_fund', (int) $transfer['from_fund_id'], $assignments)
            && $policy->allows($roleValue, 'view_fund', (int) $transfer['to_fund_id'], $assignments);
    }

    public function canCreateExpenseOnJournal(int $userId, int $journalId): bool
    {
        $fund = $this->fundForJournal($userId, $journalId);
        $assignments = $this->assignments($userId);
        if ($fund === null || !isset($assignments[$fund]) || !$assignments[$fund]) {
            return false;
        }
        $query = $this->db->prepare("SELECT 1 FROM journals j
            JOIN journal_lines l ON l.journal_id = j.id
            JOIN accounts a ON a.id = l.account_id
            WHERE j.id = ? AND a.category = 'expense' LIMIT 1");
        $query->execute([$journalId]);
        return (bool) $query->fetchColumn();
    }

    /** @return ?array{fund_id: int, kind: string, reversal_of: ?int} */
    private function journalScope(int $journalId, int $depth = 0): ?array
    {
        if ($journalId < 1 || $depth > 1) {
            return null;
        }
        $allocation = 'COALESCE(jaf.fund_id, default_fund.id)';
        $query = $this->db->prepare("SELECT j.kind, j.reversal_of,
                COUNT(l.id) AS line_count,
                SUM(m.account_id IS NOT NULL) AS cash_count,
                SUM(m.account_id IS NULL AND a.category IN ('income', 'expense')) AS category_count,
                SUM(m.account_id IS NULL AND a.category NOT IN ('income', 'expense')) AS other_count,
                COUNT(DISTINCT CASE WHEN m.account_id IS NOT NULL THEN $allocation END) AS fund_count,
                MAX(CASE WHEN m.account_id IS NOT NULL THEN $allocation END) AS fund_id,
                SUM(CASE WHEN m.account_id IS NOT NULL THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS cash_movement,
                SUM(CASE WHEN m.account_id IS NULL AND a.category = 'income' THEN CASE WHEN l.side = 'credit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END)
                  - SUM(CASE WHEN m.account_id IS NULL AND a.category = 'expense' THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END) AS category_movement
            FROM journals j
            JOIN journal_lines l ON l.journal_id = j.id
            JOIN accounts a ON a.id = l.account_id
            LEFT JOIN money_accounts m ON m.account_id = l.account_id
            LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id
            LEFT JOIN funds default_fund ON default_fund.account_id = l.account_id AND default_fund.is_default = 1
            WHERE j.id = ? AND j.status = 'posted'
            GROUP BY j.id, j.kind, j.reversal_of");
        $query->execute([$journalId]);
        $row = $query->fetch();
        if (!$row || !in_array($row['kind'], ['normal', 'reversal'], true)
            || (int) $row['line_count'] !== 2 || (int) $row['cash_count'] !== 1
            || (int) $row['category_count'] !== 1 || (int) $row['other_count'] !== 0
            || (int) $row['fund_count'] !== 1 || $row['fund_id'] === null
            || !BigDecimal::of((string) $row['cash_movement'])->isEqualTo((string) $row['category_movement'])) {
            return null;
        }
        $scope = ['fund_id' => (int) $row['fund_id'], 'kind' => $row['kind'], 'reversal_of' => $row['reversal_of'] === null ? null : (int) $row['reversal_of']];
        if ($scope['kind'] === 'reversal') {
            $original = $scope['reversal_of'] === null ? null : $this->journalScope($scope['reversal_of'], $depth + 1);
            if ($original === null || $original['fund_id'] !== $scope['fund_id']) {
                return null;
            }
        }
        return $scope;
    }
}
