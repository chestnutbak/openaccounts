<?php

declare(strict_types=1);

namespace OpenAccounts\Infrastructure;

use OpenAccounts\Accounting\AccountingError;
use PDO;

final class FundAssignments
{
    public function __construct(private PDO $db)
    {
    }

    /** @return list<int> */
    public static function parse(mixed $input): array
    {
        if (!is_array($input) || !array_is_list($input) || count($input) > 1000) {
            throw new AccountingError('Invalid fund assignments.');
        }
        $ids = [];
        foreach ($input as $value) {
            if (!is_string($value) || !preg_match('/^[1-9][0-9]*$/D', $value)
                || ($id = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]])) === false
                || isset($ids[$id])) {
                throw new AccountingError('Invalid fund assignments.');
            }
            $ids[$id] = $id;
        }
        sort($ids, SORT_NUMERIC);
        return $ids;
    }

    /** @param list<int> $fundIds
     * @param list<int> $expenseFundIds
     */
    public function replace(int $actor, int $userId, array $fundIds, array $expenseFundIds = []): void
    {
        $fundIds = self::parse(array_map(static fn (int $id): string => (string) $id, $fundIds));
        $expenseFundIds = self::parse(array_map(static fn (int $id): string => (string) $id, $expenseFundIds));
        if (array_diff($expenseFundIds, $fundIds) !== []) {
            throw new AccountingError('Expense permission must be limited to assigned funds.');
        }
        Database::transaction($this->db, function () use ($actor, $userId, $fundIds, $expenseFundIds): void {
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $user = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $user->execute([$actor]);
            if ($user->fetchColumn() !== 'admin') {
                throw new AccountingError('You do not have permission to change this data.');
            }
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 16) {
                throw new AccountingError('Fund assignments require a database update.');
            }
            $target = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $target->execute([$userId]);
            $targetRole = $target->fetchColumn();
            if ($targetRole === false) {
                throw new AccountingError('User does not exist.');
            }
            if (!in_array($targetRole, ['fund_lead', 'board_viewer'], true)
                || ($targetRole !== 'fund_lead' && $expenseFundIds !== [])) {
                throw new AccountingError('Assignments are available only for scoped fund roles.');
            }
            $fund = $this->db->prepare('SELECT id FROM funds WHERE id = ? AND is_default = 0 AND account_id IS NOT NULL FOR UPDATE');
            foreach ($fundIds as $id) {
                $fund->execute([$id]);
                if ($fund->fetchColumn() === false) {
                    throw new AccountingError('Choose an eligible designated fund.');
                }
            }
            $existing = $this->db->prepare('SELECT fund_id, can_create_expense FROM user_fund_access WHERE user_id = ? ORDER BY fund_id FOR UPDATE');
            $existing->execute([$userId]);
            $before = $existing->fetchAll();
            $oldIds = array_map(static fn (array $row): int => (int) $row['fund_id'], $before);
            $oldExpenseIds = array_map(static fn (array $row): int => (bool) $row['can_create_expense'] ? (int) $row['fund_id'] : 0, $before);
            $oldExpenseIds = array_values(array_filter($oldExpenseIds));
            if ($oldIds === $fundIds && $oldExpenseIds === $expenseFundIds) {
                return;
            }
            $this->db->prepare('DELETE FROM user_fund_access WHERE user_id = ?')->execute([$userId]);
            $insert = $this->db->prepare('INSERT INTO user_fund_access (user_id, fund_id, can_create_expense) VALUES (?, ?, ?)');
            foreach ($fundIds as $id) {
                $insert->execute([$userId, $id, (int) in_array($id, $expenseFundIds, true)]);
            }
            Database::audit($this->db, $actor, 'user.fund_assignments', [
                'user' => $userId, 'before' => $oldIds, 'after' => $fundIds,
                'expense_before' => $oldExpenseIds, 'expense_after' => $expenseFundIds,
            ]);
        });
    }
}
