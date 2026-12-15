<?php

declare(strict_types=1);

namespace OpenAccounts\Authorization;

/**
 * Policies fail closed unless assignments and journal scopes come from the
 * current database state.
 *
 * Assignments, actor IDs, journal creators, and fund IDs must come from trusted,
 * current database state, not request parameters. Journal scope is complete
 * only after every relevant allocation has been resolved. Sensitive general
 * fund details remain hidden unless their classification is known. Legacy
 * readers retain organization-wide access; scoped roles never do.
 */
final class Policy
{
    /**
     * @param array<int, mixed> $assignments Fund IDs mapped to boolean expense grants
     */
    public function allows(string $role, string $permission, ?int $fundId = null, array $assignments = [], bool $allFunds = false): bool
    {
        if (!in_array($permission, ['view_fund', 'view_journal', 'create_income', 'create_expense'], true)) {
            return false;
        }
        if (in_array($role, ['admin', 'accountant'], true)) {
            return true;
        }
        if ($role === 'reader') {
            if ($permission === 'view_journal') {
                return $allFunds;
            }
            return $permission === 'view_fund' && ($allFunds || ($fundId !== null && $fundId > 0 && array_key_exists($fundId, $assignments) && is_bool($assignments[$fundId])));
        }
        if ($role === 'data_entry') {
            return in_array($permission, ['create_income', 'create_expense'], true);
        }
        if (!in_array($role, ['fund_lead', 'board_viewer'], true) || $fundId === null || $fundId < 1 || !array_key_exists($fundId, $assignments) || !is_bool($assignments[$fundId])) {
            return false;
        }
        if ($permission === 'view_journal' || $permission === 'create_income') {
            return false;
        }
        if ($role === 'board_viewer') {
            return $permission === 'view_fund';
        }
        if ($permission === 'create_expense') {
            return $assignments[$fundId];
        }
        return true;
    }

    /**
     * Empty, unknown or incomplete scopes never grant restricted access.
     *
     * @param array<mixed> $journalFundIds All funds affecting the journal
     * @param array<int, mixed> $assignments
     */
    public function canViewJournal(string $role, array $journalFundIds, array $assignments = [], bool $scopeComplete = false, ?int $actorId = null, ?int $createdBy = null, bool $containsSensitiveGeneralDetails = true, bool $allFunds = false): bool
    {
        if (in_array($role, ['admin', 'accountant'], true) || ($role === 'reader' && $allFunds)) {
            return true;
        }
        if ($role === 'data_entry') {
            return $actorId !== null && $actorId > 0 && $actorId === $createdBy;
        }
        if (!in_array($role, ['fund_lead', 'board_viewer', 'reader'], true) || !$scopeComplete || (in_array($role, ['fund_lead', 'board_viewer'], true) && $containsSensitiveGeneralDetails) || !array_is_list($journalFundIds) || $journalFundIds === []) {
            return false;
        }
        foreach ($journalFundIds as $fundId) {
            if (!is_int($fundId) || !$this->allows($role, 'view_fund', $fundId, $assignments)) {
                return false;
            }
        }
        return true;
    }
}
