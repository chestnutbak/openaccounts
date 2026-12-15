<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class GlobalRecordTemplateTest extends TestCase
{
    /** @param array<string, mixed>|null $record
     * @param array<string, mixed> $additional
     */
    private function render(?array $record, string $mode = 'simple', string $template = 'base.twig', array $additional = []): string
    {
        $root = dirname(__DIR__, 2);
        $loader = new FilesystemLoader($root.'/templates');
        $loader->addPath($root.'/vendor/twbs/bootstrap-icons/icons', 'icons');
        $twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
        $catalog = require $root.'/translations/en.php';
        $twig->addFunction(new TwigFunction('t', static fn (string $key): string => $catalog[$key]));
        $twig->addFunction(new TwigFunction('url', static fn (string $path): string => $path));
        $twig->addFunction(new TwigFunction('asset', static fn (string $path): string => $path));
        $twig->addFunction(new TwigFunction('currency_symbol', static fn (string $currency): string => '$'));
        $twig->addFunction(new TwigFunction('date_input', static fn (string $name, string $value): string => '<input name="'.$name.'" value="'.$value.'">', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('money_category_visible', static fn (array $account): bool => true));
        $twig->addFilter(new TwigFilter('money', static fn (string $amount, string $currency): string => $amount));
        $twig->addFilter(new TwigFilter('display_date', static fn (string $date): string => $date));

        return $twig->render($template, $additional + [
            'language' => 'en', 'direction' => 'ltr', 'user' => ['name' => 'Volunteer', 'role' => $record ? 'accountant' : 'reader'],
            'company' => ['name' => 'Church', 'base_currency' => 'USD', 'experience_mode' => $mode],
            'record' => $record, 'csrf' => 'token', 'request_key' => 'key', 'current_path' => '/money',
            'today' => '2026-01-01', 'separator' => '.', 'notice' => null, 'updates' => null,
            'recovery_count' => 0, 'recovery_notice_enabled' => false, 'corrections_available' => false,
            'money_accounts' => $record['money_accounts'] ?? [], 'accounts' => $record['accounts'] ?? [],
            'fund_report' => $record['fund_report'] ?? null, 'fund_transfers_available' => true,
            'account_funds_available' => true, 'history' => [], 'journal' => null,
            'base_fraction_digits' => 2, 'receipt_available' => false, 'corrections_enabled' => false,
        ]);
    }

    /** @return array<string, mixed> */
    private function record(): array
    {
        return [
            'money_accounts' => [
                ['id' => 1, 'name' => 'Bank', 'active' => true, 'account_type' => 'bank', 'balance' => '10', 'current_balance' => '10'],
                ['id' => 2, 'name' => 'Cash', 'active' => true, 'account_type' => 'cash', 'balance' => '0', 'current_balance' => '0'],
            ],
            'accounts' => [['id' => 3, 'name' => 'Income', 'code' => '4000', 'active' => true, 'is_group' => false, 'currency' => null, 'category' => 'income']],
            'fund_report' => ['funds' => []], 'fund_transfers_available' => true, 'account_funds_available' => true,
            'base_fraction_digits' => 2,
        ];
    }

    public function testGlobalActionsAndFullModeJournalAreRenderedOnce(): void
    {
        $simple = $this->render($this->record(), 'simple', 'money.twig');
        foreach (['money-in', 'money-out', 'money-transfer'] as $id) {
            self::assertSame(1, substr_count($simple, 'id="'.$id.'"'));
            self::assertStringContainsString('data-open-dialog="'.$id.'"', $simple);
        }
        self::assertStringNotContainsString('id="global-journal"', $simple);
        $full = $this->render($this->record(), 'full');
        self::assertStringContainsString('id="global-journal"', $full);
        self::assertStringContainsString('action="/journals/new"', $full);
        self::assertStringContainsString('action="/money"', $full);
    }

    public function testReadOnlyPagesDoNotExposeRecordActions(): void
    {
        $html = $this->render(null, 'full');
        self::assertStringNotContainsString('class="action-menu record-menu"', $html);
        self::assertStringNotContainsString('id="money-in"', $html);
        self::assertStringNotContainsString('id="global-journal"', $html);
    }

    public function testJournalPageKeepsItsOwnFormAlongsideTheGlobalForm(): void
    {
        $html = $this->render($this->record(), 'full', 'journal.twig');
        self::assertSame(2, substr_count($html, 'data-journal-form'));
        self::assertSame(2, substr_count($html, 'action="/journals/new"'));
        self::assertStringContainsString('data-journal-template', $html);
    }

    public function testDataEntryUsesScopedRecordAndDashboardDialogsWithFallbacks(): void
    {
        $html = $this->render(null, 'simple', 'data_entry_home.twig', [
            'entry_options' => ['accounts' => [], 'funds' => [], 'categories' => []],
            'entry_dashboard_available' => true, 'entry_preferences_invalid' => false,
            'entry_widgets' => [['type' => 'summary', 'visible' => true], ['type' => 'recent', 'visible' => true]],
            'posted_count' => 0, 'notice' => ['type' => 'success', 'message' => 'Saved.'],
            'recent' => [['id' => 1, 'entry_date' => '2026-01-03', 'description' => 'Offering', 'status' => 'posted']],
            'period' => 'custom', 'start' => '2026-01-01', 'end' => '2026-01-31',
        ]);
        self::assertStringContainsString('id="entry-dashboard-dialog"', $html);
        self::assertStringContainsString('data-entry-editor-open', $html);
        self::assertStringContainsString('action="/entry/dashboard?period=custom&amp;start=2026-01-01&amp;end=2026-01-31"', $html);
        self::assertStringContainsString('data-entry-period', $html);
        self::assertStringContainsString('class="amount-input"', $html);
        self::assertStringContainsString('action="/entry"', $html);
        self::assertStringContainsString('data-entry-dismiss', $html);
        self::assertStringContainsString('(Posted)', $html);
        self::assertStringNotContainsString('href="/reports"', $html);
    }
}
