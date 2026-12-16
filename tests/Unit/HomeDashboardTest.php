<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Http\Application;
use OpenAccounts\Http\DashboardData;
use OpenAccounts\Infrastructure\Config;
use PDO;
use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class HomeDashboardTest extends TestCase
{
    private function application(): Application
    {
        $root = dirname(__DIR__, 2);
        return new Application($this->createMock(PDO::class), new Config([
            'dsn' => '', 'db_user' => '', 'db_password' => '', 'setup_token' => str_repeat('a', 64),
            'storage' => $root.'/storage', 'base_path' => '', 'production' => false, 'rewrite' => true,
        ], $root));
    }

    public function testFormParsingPreservesOrderFiltersAndEmptyConfiguration(): void
    {
        $method = new \ReflectionMethod(Application::class, 'dashboardInput');
        $app = $this->application();
        self::assertSame([], $method->invoke($app, []));
        self::assertSame([
            ['type' => 'spotlight', 'filters' => ['fund_id' => 3]],
            ['type' => 'spotlight', 'filters' => ['account_id' => 4]],
            ['type' => 'recent_activity', 'filters' => ['limit' => 10]],
        ], $method->invoke($app, ['widgets' => [
            5 => ['visible' => '1', 'type' => 'spotlight', 'target' => 'fund:3'],
            2 => ['visible' => '1', 'type' => 'spotlight', 'target' => 'account:4'],
            8 => ['type' => 'attention'],
            1 => ['visible' => '1', 'type' => 'recent_activity', 'target' => '', 'limit' => '10'],
        ]]));
    }

    public function testMalformedFiltersAreRejectedBeforePersistence(): void
    {
        $this->expectException(AccountingError::class);
        (new \ReflectionMethod(Application::class, 'dashboardInput'))->invoke($this->application(), ['widgets' => [
            ['visible' => '1', 'type' => 'recent_activity', 'target' => 'fund:1', 'limit' => '100'],
        ]]);
    }

    public function testUpcomingUsesTheRemainderOfTheSelectedPeriod(): void
    {
        self::assertSame('2024-02-29', DashboardData::upcomingPeriodEnd('month', '2024-02-01', '2024-02-15'));
        self::assertSame('2024-03-31', DashboardData::upcomingPeriodEnd('quarter', '2024-01-01', '2024-02-15'));
        self::assertSame('2024-12-31', DashboardData::upcomingPeriodEnd('year', '2024-01-01', '2024-02-15'));
        self::assertSame('2024-02-17', DashboardData::upcomingPeriodEnd('custom', '2024-02-01', '2024-02-17'));
    }

    public function testActiveRoleDefaultsAndRestrictedRoleGetsNoDefault(): void
    {
        $method = new \ReflectionMethod(Application::class, 'dashboardDefaults');
        $app = $this->application();
        $admin = $method->invoke($app, 'admin');
        $accountant = $method->invoke($app, 'accountant');
        $reader = $method->invoke($app, 'reader');
        self::assertSame($admin, $accountant);
        self::assertNotSame($admin, $reader);
        self::assertSame([], $method->invoke($app, 'fund_lead'));
    }

    public function testEditorAndWidgetsRenderWithStrictVariables(): void
    {
        $root = dirname(__DIR__, 2);
        $loader = new FilesystemLoader($root.'/templates');
        $loader->addPath($root.'/vendor/twbs/bootstrap-icons/icons', 'icons');
        $twig = new Environment($loader, ['strict_variables' => true]);
        $twig->addFunction(new TwigFunction('t', static fn (string $key): string => $key));
        $twig->addFunction(new TwigFunction('url', static fn (string $path): string => $path));
        foreach (['money', 'display_date'] as $name) {
            $twig->addFilter(new TwigFilter($name, static fn (string $value): string => $value));
        }
        $widgets = [
            ['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'period_income']]],
            ['type' => 'spotlight', 'filters' => ['fund_id' => 2], 'item' => ['name' => 'Special fund', 'active' => true, 'balance' => '3'], 'flows' => ['in' => '4', 'out' => '1']],
            ['type' => 'categories', 'filters' => ['direction' => 'expense', 'fund_id' => 2], 'categories' => [], 'total' => '0', 'unassigned' => 1, 'target' => ['name' => 'Special fund', 'account' => null]],
            ['type' => 'recent_activity', 'filters' => ['limit' => 5, 'fund_id' => 2], 'target' => ['name' => 'Special fund', 'account' => 'Checking'], 'journals' => []],
            ['type' => 'attention', 'filters' => [], 'missing_receipts' => [], 'past_due_dates' => []],
            ['type' => 'upcoming', 'filters' => [], 'upcoming' => ['transactions' => [], 'invoices' => []]],
        ];
        $context = [
            'widgets' => $widgets, 'all_dashboard_accounts' => [], 'all_dashboard_funds' => [['id' => 2, 'name' => 'Special fund', 'account' => null, 'active' => true]],
            'csrf' => 'test', 'period' => 'custom', 'summary_start' => '2026-01-01', 'summary_end' => '2026-01-31',
            'company' => ['base_currency' => 'USD'], 'user' => ['role' => 'reader'],
            'metrics' => ['cash_balance' => '0', 'period_income' => '3', 'bank_fund_sync' => '0'], 'negative_funds' => [], 'missing_receipt' => null,
            'income_change' => null, 'expense_change' => null,
        ];
        $editor = $twig->render('dashboard_editor.twig', $context);
        self::assertStringContainsString('<dialog class="modal dashboard-editor"', $editor);
        self::assertStringContainsString('data-close-dialog', $editor);
        self::assertStringContainsString('class="surface-card dashboard-editor-row"', $editor);
        self::assertStringContainsString('class="btn-icon btn-icon--danger"', $editor);
        self::assertStringContainsString('aria-label="dashboard_move_up"', $editor);
        self::assertStringContainsString('name="widgets[0][visible]" value="1"', $editor);
        self::assertStringContainsString('modal-footer-start', $editor);
        self::assertStringContainsString('modal-footer-end', $editor);
        self::assertStringNotContainsString('dashboard_show_widget', $editor);
        self::assertStringNotContainsString('<fieldset class="dashboard-editor-row"', $editor);
        self::assertStringContainsString('fund:2', $editor);
        self::assertStringContainsString('data-dashboard-template="spotlight"', $editor);
        foreach ($widgets as $widget) {
            $html = $twig->render('dashboard_widget.twig', $context + ['widget' => $widget]);
            self::assertNotSame('', $html);
        }
        $sync = ['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'bank_fund_sync']]];
        $html = $twig->render('dashboard_widget.twig', $context + ['widget' => $sync]);
        self::assertStringContainsString('dashboard_balanced', $html);
        $context['metrics']['bank_fund_sync'] = '5';
        $html = $twig->render('dashboard_widget.twig', $context + ['widget' => $sync]);
        self::assertStringContainsString('dashboard_unbalanced', $html);
        self::assertStringContainsString('amount-negative', $html);
    }
}
