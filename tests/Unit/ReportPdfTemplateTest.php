<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class ReportPdfTemplateTest extends TestCase
{
    private function twig(): Environment
    {
        $catalog = require dirname(__DIR__, 2).'/translations/en.php';
        $files = new FilesystemLoader(dirname(__DIR__, 2).'/templates');
        $files->addPath(dirname(__DIR__, 2).'/vendor/twbs/bootstrap-icons/icons', 'icons');
        $twig = new Environment(new ChainLoader([new ArrayLoader(['base.twig' => '{% block content %}{% endblock %}']), $files]), ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('t', static fn (string $key): string => $catalog[$key]));
        $twig->addFunction(new TwigFunction('url', static fn (string $path): string => $path));
        $twig->addFunction(new TwigFunction('date_input', static fn (): string => 'date input', ['is_safe' => ['html']]));
        foreach (['money', 'display_date', 'display_month'] as $name) {
            $twig->addFilter(new TwigFilter($name, static fn (string $value): string => $value));
        }
        return $twig;
    }

    public function testFilteredReportUsesStandaloneContentAndLimitations(): void
    {
        $html = $this->twig()->render('report_view.twig', [
            'pdf' => true, 'language' => 'en', 'direction' => 'ltr', 'company' => ['name' => 'Church', 'base_currency' => 'USD'],
            'report_view' => 'income-expense', 'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom',
            'selected_account' => '', 'selected_fund' => '2', 'accounts' => [], 'money_accounts' => [],
            'fund_report' => ['funds' => [['id' => 2, 'name' => 'Missions', 'account' => 'Checking'], ['id' => 3, 'name' => 'Other fund', 'account' => 'Checking']]],
            'fund_activity' => null, 'statement' => ['unassigned' => 1], 'register' => null, 'ledgers' => [],
            'rows' => [['Category', 'Code', 'Account', 'Amount'], ['income', '4000', '<Gift>', '42.00']],
        ]);
        self::assertStringContainsString('Missions', $html);
        self::assertStringNotContainsString('Other fund', $html);
        self::assertStringContainsString('2026-01-01', $html);
        self::assertStringContainsString('&lt;Gift&gt;', $html);
        self::assertStringContainsString('42.00', $html);
        self::assertStringContainsString('Unattributed journals excluded', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('<nav', $html);
    }

    public function testDirectoryPdfIncludesSummaryWithoutDuplicateDetailsOrControls(): void
    {
        $html = $this->twig()->render('reports.twig', [
            'pdf' => true, 'language' => 'en', 'direction' => 'ltr', 'company' => ['name' => 'Church', 'base_currency' => 'USD', 'experience_mode' => 'simple'],
            'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom',
            'accounts' => [], 'selected_account' => '', 'ledger' => null, 'fund_report' => null, 'fund_activity' => null,
            'cash' => '42.00', 'cash_change' => '2.00', 'general_cash' => '0', 'designated_cash' => '0',
            'report' => ['income' => '2.00', 'expenses' => '0', 'profit' => '2.00', 'assets' => '42.00', 'liabilities' => '0', 'equity' => '40.00', 'unclosed_earnings' => '2.00', 'equation' => '0'],
        ]);
        self::assertStringContainsString('Financial Reports', $html);
        self::assertStringContainsString('42.00', $html);
        self::assertStringNotContainsString('Additional financial details', $html);
        self::assertStringContainsString('Balance sheet', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('<details', $html);
    }

    public function testSimpleModeCanExpandStandardAccountingReports(): void
    {
        $html = $this->twig()->render('reports.twig', [
            'pdf' => false, 'language' => 'en', 'direction' => 'ltr', 'company' => ['name' => 'Church', 'base_currency' => 'USD', 'experience_mode' => 'simple'],
            'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom',
            'accounts' => [], 'selected_account' => '', 'ledger' => null, 'fund_report' => null,
            'fund_activity' => [
                'funds' => [['id' => 6, 'name' => 'Missions', 'account' => 'Checking', 'opening' => '10.00', 'income' => '5.00', 'expenses' => '2.00', 'net' => '3.00', 'ending' => '13.00', 'adjustments' => '0.00']],
                'totals' => ['opening' => '10.00', 'income' => '5.00', 'expenses' => '2.00', 'net' => '3.00', 'ending' => '13.00', 'adjustments' => '0.00'],
            ],
            'cash' => '42.00', 'cash_change' => '2.00', 'general_cash' => '0', 'designated_cash' => '0',
            'report' => ['income' => '2.00', 'expenses' => '0', 'profit' => '2.00', 'assets' => '42.00', 'liabilities' => '0', 'equity' => '40.00', 'unclosed_earnings' => '2.00', 'equation' => '0'],
        ]);
        self::assertStringContainsString('<details class="reports-accounting">', $html);
        self::assertStringContainsString('Standard Accounting Reports', $html);
        self::assertStringContainsString('General ledger', $html);
        self::assertStringContainsString('class="status-pill"', $html);
        self::assertSame(12, preg_match_all('/<th(?:\s|>)/', $html));
        self::assertStringContainsString('Income (In)', $html);
        self::assertStringContainsString('Expenses (Out)', $html);
        self::assertStringContainsString('Current balance', $html);
        self::assertStringNotContainsString('Transfers &amp; adjustments', $html);
        self::assertStringContainsString('fund=6', $html);
        self::assertStringContainsString('<small class="row-hint">Checking</small>', $html);
        self::assertStringNotContainsString('Additional financial details', $html);
    }

    public function testIncomeStatementGroupsCategoriesAndHidesCodesInSimpleMode(): void
    {
        $data = [
            'pdf' => true, 'language' => 'en', 'direction' => 'ltr', 'company' => ['name' => 'Church', 'base_currency' => 'USD', 'experience_mode' => 'simple'],
            'report_view' => 'income-expense', 'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom',
            'selected_account' => '', 'selected_fund' => '', 'accounts' => [], 'money_accounts' => [], 'fund_report' => null,
            'statement' => ['rows' => [
                ['category' => 'expense', 'code' => '5100', 'name' => 'Utilities', 'amount' => '3'],
                ['category' => 'income', 'code' => '4000', 'name' => 'Offerings', 'amount' => '8'],
            ], 'income' => '8', 'expenses' => '3', 'net' => '5', 'unassigned' => 0],
            'rows' => [['Category', 'Code', 'Account', 'Amount'], ['income', '4000', 'Offerings', '8']],
        ];
        $simple = $this->twig()->render('report_view.twig', $data);
        self::assertLessThan(strpos($simple, 'Utilities'), strpos($simple, 'Offerings'));
        self::assertStringNotContainsString('4000', $simple);
        self::assertStringContainsString('report-net-positive', $simple);
        $data['company']['experience_mode'] = 'full';
        self::assertStringContainsString('4000', $this->twig()->render('report_view.twig', $data));
    }

    public function testReconciliationShowsIndividualAccountAndFundBalances(): void
    {
        $html = $this->twig()->render('report_view.twig', [
            'pdf' => true, 'language' => 'en', 'direction' => 'ltr', 'company' => ['name' => 'Church', 'base_currency' => 'USD'],
            'report_view' => 'reconciliation', 'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom',
            'selected_account' => '', 'selected_fund' => '', 'accounts' => [],
            'money_accounts' => [['id' => 3, 'name' => 'Checking', 'balance' => '50']],
            'fund_report' => ['funds' => [['id' => 6, 'name' => 'Missions', 'account' => 'Checking', 'balance' => '50']], 'bank_total' => '50', 'fund_total' => '50', 'difference' => '0'],
            'rows' => [['Measure', 'Amount'], ['Difference', '0']],
        ]);
        self::assertStringContainsString('Checking', $html);
        self::assertStringContainsString('Missions', $html);
        self::assertStringContainsString('Balanced (0)', $html);
        self::assertStringContainsString('account=3', $html);
        self::assertStringContainsString('fund=6', $html);
    }

    public function testReceiptPreviewAndActionsRespectPermissions(): void
    {
        $data = [
            'company' => ['base_currency' => 'USD'], 'user' => ['role' => 'admin'], 'csrf' => 'fixture',
            'transaction' => ['description' => 'Expense', 'amount' => '7', 'entry_date' => '2026-01-01', 'account' => 'Bank', 'fund' => 'General', 'category' => 'Supplies', 'can_undo' => true],
            'transaction_type' => 'journal', 'transaction_id' => 3, 'receipt_available' => true, 'receipt_removal_available' => true,
            'receipts' => [['id' => 4, 'media_type' => 'image/png', 'size_bytes' => 2150], ['id' => 5, 'media_type' => 'application/pdf', 'size_bytes' => 14]],
            'can_add_receipt' => false, 'can_edit_transaction' => true, 'corrections_enabled' => true, 'request_key' => 'fixture', 'today' => '2026-01-01',
        ];
        $admin = $this->twig()->render('transaction_detail.twig', $data);
        self::assertStringContainsString('receipt-preview-container', $admin);
        self::assertStringContainsString('Receipt 1', $admin);
        self::assertStringContainsString('PNG · 2.1 KB', $admin);
        self::assertStringContainsString('PDF · 14 B', $admin);
        self::assertStringContainsString('<summary class="button-danger-outline">Remove</summary>', $admin);
        self::assertStringContainsString('<span class="status-pill status-pill-default">General</span>', $admin);
        self::assertSame(2, substr_count($admin, 'transaction-column-header'));
        self::assertStringContainsString('receipt-pdf', $admin);
        self::assertStringContainsString('role="radiogroup"', $admin);
        self::assertStringContainsString('id="receipt-choice-4" checked', $admin);
        self::assertStringContainsString('for="receipt-choice-5"', $admin);
        self::assertStringContainsString('Remove this receipt?', $admin);
        self::assertStringContainsString('data-transaction-correction', $admin);
        self::assertStringContainsString('undo-action', $admin);
        self::assertStringNotContainsString('<iframe', $admin);
        $data['user']['role'] = 'reader';
        $reader = $this->twig()->render('transaction_detail.twig', $data);
        self::assertStringNotContainsString('receipt-remove', $reader);
        self::assertStringNotContainsString('data-transaction-correction', $reader);
        self::assertStringNotContainsString('undo-action', $reader);
        $data['user']['role'] = 'admin';
        $data['receipts'] = [];
        $data['can_add_receipt'] = true;
        $empty = $this->twig()->render('transaction_detail.twig', $data);
        self::assertStringContainsString('No receipt attached yet', $empty);
        self::assertMatchesRegularExpression('/file-dropzone.*?bi-upload.*?Click to upload or drag a file here/s', $empty);
        self::assertMatchesRegularExpression('/transaction-metadata.*data-receipt-upload.*transaction-receipts.*receipt-empty/s', $empty);
        self::assertStringNotContainsString('role="radiogroup"', $empty);
        $data['transaction']['fund'] = null;
        $data['receipts'] = [['id' => 6, 'media_type' => 'image/jpeg', 'size_bytes' => 2202009]];
        $single = $this->twig()->render('transaction_detail.twig', $data);
        self::assertStringContainsString('JPEG · 2.1 MB', $single);
        self::assertStringNotContainsString('status-pill-default', $single);
    }

    public function testCashFlowPdfIncludesUnclassifiedDetailsWithoutAdminControls(): void
    {
        $html = $this->twig()->render('report_view.twig', [
            'pdf' => true, 'language' => 'en', 'direction' => 'ltr', 'company' => ['name' => 'Church', 'base_currency' => 'USD'],
            'report_view' => 'cash-flow', 'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom',
            'selected_account' => '', 'selected_fund' => '', 'accounts' => [], 'money_accounts' => [],
            'fund_report' => null, 'fund_activity' => null, 'statement' => null, 'register' => null, 'ledgers' => [],
            'cash_flow_classification_available' => true, 'cash_flow_accounts' => [],
            'cash_flow' => ['unclassified' => [['id' => 42, 'entry_date' => '2026-01-10', 'description' => 'Mixed journal', 'movement' => '7.00']]],
            'rows' => [['Measure', 'Money in', 'Money out', 'Net change'], ['Unclassified', '7.00', '0', '7.00']],
        ]);
        self::assertStringContainsString('Mixed journal', $html);
        self::assertStringContainsString('7.00', $html);
        self::assertStringContainsString('without guessing an allocation', $html);
        self::assertStringNotContainsString('Manage cash-flow classifications', $html);
    }

    public function testCashFlowAdminCanSeeClassificationFormAndReadOnlyTable(): void
    {
        $html = $this->twig()->render('report_view.twig', [
            'language' => 'en', 'direction' => 'ltr', 'user' => ['role' => 'admin'], 'csrf' => 'fixture-csrf',
            'company' => ['name' => 'Church', 'base_currency' => 'USD', 'experience_mode' => 'full'], 'report_view' => 'cash-flow',
            'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom', 'selected_account' => '', 'selected_fund' => '',
            'accounts' => [], 'money_accounts' => [], 'fund_report' => null, 'fund_activity' => null, 'statement' => null,
            'register' => null, 'ledgers' => [], 'cash_flow_classification_available' => true,
            'cash_flow_accounts' => [['id' => 3, 'code' => '4000', 'name' => 'Gifts', 'active' => true, 'classification' => null]],
            'cash_flow' => ['unclassified' => []], 'rows' => [['Measure', 'Money in', 'Money out', 'Net change'], ['Operating', '7', '0', '7']],
        ]);
        self::assertStringContainsString('name="classification"', $html);
        self::assertStringContainsString('4000 Gifts', $html);
        self::assertStringContainsString('Unclassified</td>', $html);
        self::assertStringContainsString('arrow-left', $html);
        self::assertStringNotContainsString('&larr;', $html);
    }

    public function testBalanceSheetClassificationControlsAreAdminOnlyAndAbsentFromPdf(): void
    {
        $data = [
            'language' => 'en', 'direction' => 'ltr', 'user' => ['role' => 'admin'], 'csrf' => 'fixture-csrf',
            'company' => ['name' => 'Church', 'base_currency' => 'USD', 'experience_mode' => 'full'], 'report_view' => 'balance-sheet',
            'start' => '2026-01-01', 'end' => '2026-01-31', 'period' => 'custom', 'selected_account' => '', 'selected_fund' => '',
            'accounts' => [], 'money_accounts' => [], 'fund_report' => null, 'fund_activity' => null,
            'equity_classification_available' => true,
            'equity_accounts' => [['id' => 3, 'code' => '3000', 'name' => 'Opening equity', 'category' => 'equity', 'active' => false, 'classification' => null]],
            'rows' => [['Category', 'Code', 'Account', 'Balance'], ['', '', 'Total net assets', '40']],
        ];
        $admin = $this->twig()->render('report_view.twig', $data);
        self::assertStringContainsString('Manage equity classifications', $admin);
        self::assertStringContainsString('Opening equity', $admin);
        self::assertStringContainsString('not fund allocations', $admin);
        $data['user'] = ['role' => 'reader'];
        self::assertStringNotContainsString('Manage equity classifications', $this->twig()->render('report_view.twig', $data));
        $data['pdf'] = true;
        $pdf = $this->twig()->render('report_view.twig', $data);
        self::assertStringContainsString('Total net assets', $pdf);
        self::assertStringContainsString('not fund allocations', $pdf);
        self::assertStringNotContainsString('Manage equity classifications', $pdf);
        self::assertStringNotContainsString('<form', $pdf);
    }
}
