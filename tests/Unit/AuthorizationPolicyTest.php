<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Authorization\Policy;
use PHPUnit\Framework\TestCase;

final class AuthorizationPolicyTest extends TestCase
{
    public function testRolesAndPermissionsAreExplicit(): void
    {
        $policy = new Policy();
        self::assertTrue($policy->allows('admin', 'create_expense'));
        self::assertTrue($policy->allows('accountant', 'create_expense'));
        self::assertTrue($policy->allows('reader', 'view_fund', allFunds: true));
        self::assertTrue($policy->canViewJournal('reader', [], allFunds: true));
        self::assertFalse($policy->allows('reader', 'create_expense'));
        self::assertFalse($policy->allows('admin', 'unknown'));
        self::assertFalse($policy->allows('unknown', 'view_fund', 1, [1 => true]));
        self::assertFalse($policy->canViewJournal('unknown', [1], [1 => true], true));
        self::assertTrue($policy->allows('data_entry', 'create_income'));
        self::assertTrue($policy->allows('data_entry', 'create_expense'));
        self::assertFalse($policy->allows('data_entry', 'view_fund'));
        self::assertTrue($policy->canViewJournal('data_entry', [], actorId: 7, createdBy: 7));
        self::assertFalse($policy->canViewJournal('data_entry', [], actorId: 7, createdBy: 8));
        self::assertFalse($policy->canViewJournal('data_entry', [], actorId: 0, createdBy: 0));
        self::assertFalse($policy->canViewJournal('data_entry', []));
        self::assertFalse($policy->allows('reader', 'view_fund'));
        self::assertTrue($policy->allows('reader', 'view_fund', 1, [1 => false]));
        self::assertFalse($policy->allows('reader', 'view_fund', 2, [1 => false]));
        self::assertTrue($policy->canViewJournal('reader', [1], [1 => false], true));
        self::assertFalse($policy->canViewJournal('reader', [1, 2], [1 => false], true));
        self::assertFalse($policy->canViewJournal('reader', [], [1 => false], true));
    }

    public function testFundAssignmentsAndOptionalExpenseGrant(): void
    {
        $policy = new Policy();
        self::assertTrue($policy->allows('fund_lead', 'view_fund', 1, [1 => false]));
        self::assertFalse($policy->allows('fund_lead', 'create_income', 1, [1 => true]));
        self::assertFalse($policy->allows('fund_lead', 'view_journal', 1, [1 => true]));
        self::assertFalse($policy->allows('fund_lead', 'create_expense', 1, [1 => false, 2 => true]));
        self::assertTrue($policy->allows('fund_lead', 'create_expense', 2, [1 => false, 2 => true]));
        self::assertFalse($policy->allows('fund_lead', 'view_fund', 2, [1 => true]));
        self::assertFalse($policy->allows('fund_lead', 'view_fund', 0, [0 => true]));
        self::assertFalse($policy->allows('fund_lead', 'view_fund'));
        self::assertFalse($policy->allows('fund_lead', 'create_expense', 1, [1 => 1]));
        self::assertFalse($policy->allows('fund_viewer', 'view_fund', 1, [1 => true]));
        self::assertFalse($policy->allows('fund_contributor', 'create_expense', 1, [1 => true]));
        self::assertTrue($policy->allows('board_viewer', 'view_fund', 1, [1 => false]));
        self::assertFalse($policy->allows('board_viewer', 'create_expense', 1, [1 => true]));
        self::assertFalse($policy->allows('board_viewer', 'view_fund', 2, [1 => false]));
    }

    public function testJournalRequiresCompleteNonemptyFullyAssignedScope(): void
    {
        $policy = new Policy();
        self::assertFalse($policy->canViewJournal('fund_lead', [1], [1 => false], containsSensitiveGeneralDetails: false));
        self::assertFalse($policy->canViewJournal('fund_lead', [], [1 => false], true, containsSensitiveGeneralDetails: false));
        self::assertFalse($policy->canViewJournal('fund_lead', [1, 2], [1 => false], true, containsSensitiveGeneralDetails: false));
        self::assertFalse($policy->canViewJournal('fund_lead', [1, 2], [1 => false, 2 => false], true));
        self::assertTrue($policy->canViewJournal('fund_lead', [1, 2], [1 => false, 2 => false], true, containsSensitiveGeneralDetails: false));
        self::assertFalse($policy->canViewJournal('fund_lead', [1, 0], [1 => false, 0 => false], true, containsSensitiveGeneralDetails: false));
        self::assertFalse($policy->canViewJournal('fund_viewer', [1], [1 => true], true));
        self::assertTrue($policy->canViewJournal('board_viewer', [1], [1 => false], true, containsSensitiveGeneralDetails: false));
        self::assertFalse($policy->canViewJournal('board_viewer', [1], [1 => false], true));
    }
}
