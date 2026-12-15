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

    public function testDirectoryPdfIncludesSummaryAndAdditionalDetailsWithoutControls(): void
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
        self::assertStringContainsString('Additional financial details', $html);
        self::assertStringContainsString('Balance sheet', $html);
        self::assertStringNotContainsString('<form', $html);
        self::assertStringNotContainsString('<details', $html);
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
            'company' => ['name' => 'Church', 'base_currency' => 'USD'], 'report_view' => 'cash-flow',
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
            'company' => ['name' => 'Church', 'base_currency' => 'USD'], 'report_view' => 'balance-sheet',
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
