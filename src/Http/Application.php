<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use Brick\Math\BigDecimal;
use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Amounts;
use OpenAccounts\Accounting\CashFlow;
use OpenAccounts\Accounting\EquityClassification;
use OpenAccounts\Accounting\ExpenseReceipts;
use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Accounting\Reports;
use OpenAccounts\Accounting\SpreadsheetImport;
use OpenAccounts\Authorization\ScopedFundAccess;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\DataEntryPreferences;
use OpenAccounts\Infrastructure\DashboardPreferences;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Infrastructure\FundAssignments;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\ReleaseChecker;
use OpenAccounts\Updates\Updater;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\UploadedFileInterface;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class Application
{
    private Ledger $ledger;
    private Reports $reports;
    private Auth $auth;
    private Installer $installer;
    private Environment $twig;
    private Locale $locale;
    private DateFormat $dateFormat;
    private string $currentPath = '/';
    private bool $notifyOnRedirect = false;
    /** @var ?array{installed: string, latest: ?string, available: bool, error: bool} */
    private ?array $updateStatus = null;
    /** @var array<string, mixed> */
    private array $company = [];
    /** @var ?array{id: int, name: string, email: string, role: string, interface_language: string} */
    private ?array $user = null;
    private string $language = 'en';
    /** @var array<string, array<string, string>> */
    private array $catalogs;

    /** @param resource|null $maintenanceLock */
    public function __construct(private PDO $db, private Config $config, private $maintenanceLock = null)
    {
        $this->ledger = new Ledger($db);
        $this->reports = new Reports($db);
        $this->auth = new Auth($db);
        $this->installer = new Installer($db, $config->root.'/database/migrations/001_initial.sql', $config->string('setup_token'));
        $this->locale = new Locale('en');
        $this->dateFormat = new DateFormat('ymd', '24h', 'UTC');
        $loader = new FilesystemLoader($config->root.'/templates');
        $loader->addPath($config->root.'/vendor/twbs/bootstrap-icons/icons', 'icons');
        $this->twig = new Environment($loader, ['autoescape' => 'html', 'strict_variables' => true]);
        $this->catalogs = ['en' => require $config->root.'/translations/en.php', 'th' => require $config->root.'/translations/th.php'];
        $this->twig->addFunction(new TwigFunction('t', fn (string $key): string => $this->translate($key)));
        $this->twig->addFunction(new TwigFunction('url', fn (string $path): string => $this->url($path)));
        $this->twig->addFunction(new TwigFunction('asset', fn (string $path): string => $this->config->string('base_path').$path));
        $this->twig->addFilter(new TwigFilter('money', fn (string $value, string $currency): string => $this->locale->format($value, $currency)));
        $this->twig->addFilter(new TwigFilter('display_date', fn (string $value): string => $this->dateFormat->date($value)));
        $this->twig->addFilter(new TwigFilter('display_timestamp', fn (string $value): string => $this->dateFormat->timestamp($value)));
        $this->twig->addFilter(new TwigFilter('display_month', fn (string $value): string => $this->dateFormat->month($value)));
        $this->twig->addFunction(new TwigFunction('date_input', fn (string $name, string $value = '', bool $required = true, bool $bulk = false): string => $this->twig->render('date_input.twig', [
            'name' => $name, 'value' => $value,
            'format' => $this->company['date_format'] ?? 'ymd', 'required' => $required, 'bulk' => $bulk,
        ]), ['is_safe' => ['html']]));
        $this->twig->addFunction(new TwigFunction('currency_symbol', fn (string $currency): string => $this->locale->currencySymbol($currency)));
        $this->twig->addFunction(new TwigFunction('money_category_visible', fn (array $account): bool => ($this->company['experience_mode'] ?? 'simple') !== 'simple' || !in_array($account['code'], ['4100', '4200', '5100', '5200', '5300'], true)));
    }

    private function translate(string $key): string
    {
        if (!isset($this->catalogs['en'][$key], $this->catalogs[$this->language][$key])) {
            throw new \RuntimeException('Missing translation key: '.$key.' ('.$this->language.')');
        }
        return $this->catalogs[$this->language][$key];
    }

    private function translateError(string $message): string
    {
        if ($this->language !== 'th') {
            return $message;
        }
        $catalog = require $this->config->root.'/translations/th_errors.php';
        if (isset($catalog[$message])) {
            return $catalog[$message];
        }
        if (str_starts_with($message, 'Invalid form field: ')) {
            return str_replace('%field%', substr($message, strlen('Invalid form field: ')), $this->translate('error_invalid_field'));
        }
        if (preg_match('/^Choose a valid ([a-z_]+)\.$/D', $message, $parts)) {
            $fields = ['other' => 'category', 'from' => 'from_fund', 'to' => 'to_fund', 'destination' => 'destination_account', 'receivable' => 'receivable_account', 'receipt_id' => 'expense_view_receipt'];
            $key = $fields[$parts[1]] ?? $parts[1];
            $field = isset($this->catalogs[$this->language][$key]) ? $this->translate($key) : $parts[1];
            return str_replace('%field%', $field, $this->translate('error_choose_valid'));
        }
        if (preg_match('/^Row ([0-9]+) is invalid\.$/D', $message, $parts)) {
            return str_replace('%row%', $parts[1], $this->translate('error_row_invalid'));
        }
        if (preg_match('/^(?:(.*?) row |Row )([0-9]+): (.+)$/usD', $message, $parts)) {
            $row = str_replace('%row%', $parts[2], $this->translate('error_row'));
            return ($parts[1] !== '' ? $parts[1].' ' : '').$row.': '.$this->translateError($parts[3]);
        }
        if (preg_match('/^(.*?): (.+)$/usD', $message, $parts) && isset($catalog[$parts[2]])) {
            return $parts[1].': '.$catalog[$parts[2]];
        }
        return $message;
    }

    public function url(string $path): string
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new \RuntimeException('Invalid local URL.');
        }
        if ($this->config->boolean('rewrite')) {
            return $this->config->string('base_path').$path;
        }
        [$route, $query] = array_pad(explode('?', $path, 2), 2, '');
        return $this->config->string('base_path').'/index.php?route='.rawurlencode($route).($query !== '' ? '&'.$query : '');
    }

    /** @param array<string, mixed> $data */
    private function view(Response $response, string $template, array $data = [], int $status = 200): Response
    {
        $_SESSION['csrf'] ??= bin2hex(random_bytes(32));
        $notice = $_SESSION['notice'] ?? null;
        unset($_SESSION['notice']);
        if (isset($data['error']) && is_string($data['error'])) {
            $data['error'] = $this->translateError($data['error']);
        }
        if (is_array($notice) && isset($notice['message']) && is_string($notice['message'])) {
            $notice['message'] = $this->translateError($notice['message']);
        }
        $recoveryCount = 0;
        $schema = $this->user !== null ? (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() : 0;
        $entryOptions = $this->user !== null && $this->user['role'] === 'data_entry' && $schema >= 17 ? (new DataEntry($this->db))->options() : null;
        if ($this->user !== null && $schema >= 6) {
            $recovery = $this->db->prepare('SELECT COUNT(*) FROM money_drafts WHERE user_id = ?');
            $recovery->execute([$this->user['id']]);
            $recoveryCount = (int) $recovery->fetchColumn();
        }
        $record = null;
        if ($this->user !== null && $schema >= 3 && in_array($this->user['role'], ['admin', 'accountant'], true)) {
            $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'] ?? 'UTC')))->format('Y-m-d');
            $moneyAccounts = array_values(array_filter($this->ledger->moneyAccounts(), static fn (array $account): bool => (bool) $account['active']));
            $activeIds = array_map('intval', array_column($moneyAccounts, 'id'));
            $accountBalances = array_column($this->ledger->moneyAccounts($today), 'balance', 'id');
            foreach ($moneyAccounts as &$moneyAccount) {
                $moneyAccount['current_balance'] = $accountBalances[$moneyAccount['id']];
            }
            unset($moneyAccount);
            $fundReport = null;
            if ($schema >= 5) {
                $funds = array_values(array_filter($this->reports->fundBalances($today), static fn (array $fund): bool => $fund['active'] && ($schema < 8 || ($fund['account_id'] !== null && in_array((int) $fund['account_id'], $activeIds, true)))));
                foreach ($funds as &$fund) {
                    $fund['current_balance'] = $fund['balance'];
                }
                unset($fund);
                $fundReport = ['funds' => $funds];
            }
            $record = [
                'money_accounts' => $moneyAccounts, 'accounts' => $this->ledger->accounts(), 'fund_report' => $fundReport,
                'fund_transfers_available' => $schema >= 7, 'account_funds_available' => $schema >= 8,
                'base_fraction_digits' => Amounts::currency($this->company['base_currency'])->getDefaultFractionDigits(),
            ];
        }
        if ($this->user !== null && $this->user['role'] === 'admin' && ($this->config->values['updates_enabled'] ?? true) === true && $this->updateStatus === null) {
            $this->updateStatus = $this->checkUpdates();
        }
        $response->getBody()->write($this->twig->render($template.'.twig', $data + [
            'user' => $this->user, 'company' => $this->company, 'csrf' => $_SESSION['csrf'], 'language' => $this->language,
            'request_key' => bin2hex(random_bytes(32)), 'direction' => (new Locale($this->language))->direction(), 'current_path' => $this->currentPath,
            'separator' => $this->locale->separator(), 'today' => (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'] ?? 'UTC')))->format('Y-m-d'),
            'date_placeholder' => $this->dateFormat->placeholder(),
            'updates' => $this->updateStatus,
            'notice' => $notice,
            'recovery_count' => $recoveryCount,
            'recovery_notice_enabled' => $this->config->values['recovery_notice_enabled'] ?? true,
            'corrections_available' => $schema >= 10,
            'corrections_enabled' => $schema >= 13 && (bool) ($this->company['corrections_enabled'] ?? false),
            'record' => $record,
            'entry_options' => $entryOptions,
        ]));
        return $response->withStatus($status)->withHeader('Content-Type', 'text/html; charset=utf-8');
    }

    /** @return array{installed: string, latest: ?string, available: bool, error: bool} */
    private function checkUpdates(bool $force = false): array
    {
        $versionFile = file_get_contents($this->config->root.'/VERSION');
        if ($versionFile === false) {
            throw new \RuntimeException('Cannot read the installed application version.');
        }
        $installed = trim($versionFile);
        if ($installed !== 'development' && ReleaseChecker::version($installed) === null) {
            throw new \RuntimeException('Installed application version is invalid.');
        }
        try {
            if (!$force && ($_SESSION['update_check_retry_after'] ?? 0) > time()) {
                return ['installed' => $installed, 'latest' => null, 'available' => false, 'error' => true];
            }
            $token = $this->config->values['github_token'] ?? '';
            if (!is_string($token)) {
                throw new \RuntimeException('GitHub token configuration must be a string.');
            }
            $result = (new ReleaseChecker($this->config->string('storage'), null, $token))->check($force);
            unset($_SESSION['update_check_retry_after']);
            $latest = $result['latest'];
            return ['installed' => $installed, 'latest' => $latest, 'available' => $latest !== null && ($installed === 'development' || ReleaseChecker::compare($latest, $installed) > 0), 'error' => false];
        } catch (\RuntimeException|\JsonException|\InvalidArgumentException $e) {
            error_log('Update check failed: '.$e->getMessage());
            $_SESSION['update_check_retry_after'] = time() + 300;
            return ['installed' => $installed, 'latest' => null, 'available' => false, 'error' => true];
        }
    }

    private function redirect(Response $response, string $path): Response
    {
        if ($this->notifyOnRedirect) {
            $_SESSION['notice'] = ['type' => 'success', 'message' => $this->translate('saved_notice')];
        }
        return $response->withStatus(303)->withHeader('Location', $this->url($path));
    }

    private function fiscalStart(\DateTimeImmutable $today): string
    {
        $start = $today->format('Y').'-'.$this->company['fiscal_start'];
        return $start > $today->format('Y-m-d')
            ? ((int) $today->format('Y') - 1).'-'.$this->company['fiscal_start']
            : $start;
    }

    /** @return list<array{type: string, filters: array<string, mixed>}> */
    private function dashboardDefaults(string $role): array
    {
        $snapshot = ['type' => 'snapshot', 'filters' => ['metric_keys' => ['cash_balance', 'general_fund_available', 'period_income', 'period_expenses']]];
        $funds = ['type' => 'funds_accounts', 'filters' => []];
        $categories = ['type' => 'categories', 'filters' => ['direction' => 'expense']];
        $activity = ['type' => 'recent_activity', 'filters' => []];
        $attention = ['type' => 'attention', 'filters' => []];
        return match ($role) {
            'admin', 'accountant' => [$snapshot, $attention, $funds, $categories, $activity],
            'reader' => [$snapshot, $funds, $categories],
            default => [],
        };
    }

    /** @param array<string, mixed> $input
     * @return list<array{type: string, filters: array<string, mixed>}>
     */
    private function dashboardInput(array $input): array
    {
        $rows = $input['widgets'] ?? [];
        if (!is_array($rows) || count($rows) > 24) {
            throw new AccountingError($this->translate('dashboard_invalid'));
        }
        $result = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['type']) || !is_string($row['type'])) {
                throw new AccountingError($this->translate('dashboard_invalid'));
            }
            if (!isset($row['visible'])) {
                continue;
            }
            $type = $row['type'];
            $allowed = match ($type) {
                'snapshot' => ['metrics'], 'spotlight' => ['target'],
                'categories' => ['direction', 'fund_id'], 'recent_activity' => ['target', 'limit'],
                'funds_accounts', 'attention', 'upcoming' => [],
                default => throw new AccountingError($this->translate('dashboard_invalid')),
            };
            if ($row['visible'] !== '1' || array_diff(array_keys($row), array_merge(['type', 'visible'], $allowed)) !== []) {
                throw new AccountingError($this->translate('dashboard_invalid'));
            }
            $filters = [];
            if ($type === 'recent_activity') {
                $limit = $row['limit'] ?? '';
                if (!is_string($limit) || !preg_match('/^(?:[5-9]|10)$/D', $limit)) {
                    throw new AccountingError($this->translate('dashboard_invalid'));
                }
                $filters['limit'] = (int) $limit;
            }
            if ($type === 'snapshot') {
                $filters['metric_keys'] = $row['metrics'] ?? [];
            } elseif ($type === 'categories') {
                $filters['direction'] = $row['direction'] ?? null;
                if (($row['fund_id'] ?? '') !== '') {
                    $filters['fund_id'] = $this->id($row, 'fund_id');
                }
            } elseif (in_array($type, ['spotlight', 'recent_activity'], true)) {
                $target = $row['target'] ?? '';
                if (!is_string($target) || ($target !== '' && !preg_match('/^(account|fund):([1-9][0-9]{0,17})$/D', $target, $matches))) {
                    throw new AccountingError($this->translate('dashboard_invalid'));
                }
                if ($target !== '') {
                    $filters[$matches[1].'_id'] = (int) $matches[2];
                }
            }
            $result[] = ['type' => $type, 'filters' => $filters];
        }
        return $result;
    }

    /** @param array<string, mixed> $input */
    private function text(array $input, string $key): string
    {
        $value = $input[$key] ?? '';
        if (!is_string($value)) {
            throw new AccountingError('Invalid form field: '.$key);
        }
        return $value;
    }

    /** @param array<string, mixed> $input */
    private function id(array $input, string $key): int
    {
        $value = $this->text($input, $key);
        if (!preg_match('/^[1-9]\d{0,17}$/D', $value)) {
            throw new AccountingError('Choose a valid '.$key.'.');
        }
        return (int) $value;
    }

    /** @return array{string, int, string} */
    private function importFile(Request $request): array
    {
        $file = $request->getUploadedFiles()['workbook'] ?? null;
        if (!$file instanceof UploadedFileInterface || $file->getError() !== UPLOAD_ERR_OK || $file->getSize() === null
            || $file->getSize() < 1 || $file->getSize() > 5 * 1024 * 1024) {
            throw new AccountingError('Choose an Excel workbook no larger than 5 MB.');
        }
        $path = $file->getStream()->getMetadata('uri');
        if (!is_string($path) || !is_file($path)) {
            throw new AccountingError('The uploaded workbook could not be read.');
        }
        $hash = hash_file('sha256', $path);
        if ($hash === false) {
            throw new AccountingError('The uploaded workbook could not be read.');
        }
        return [$path, $file->getSize(), $hash];
    }

    /**
     * @param list<array{date: string, description: string, kind: string, amount: string}> $rows
     * @return list<int>
     */
    private function importDuplicates(array $rows, int $account, int $fund): array
    {
        $journal = $this->db->prepare("SELECT 1 FROM journals j
            JOIN journal_lines cash ON cash.journal_id = j.id
            JOIN journal_account_funds allocation ON allocation.journal_id = j.id AND allocation.account_id = cash.account_id
            WHERE j.status = 'posted' AND j.entry_date = ? AND j.description = ? AND cash.account_id = ?
              AND allocation.fund_id = ? AND cash.base_amount = ? AND (? = 'transfer' OR cash.side = ?)
              AND EXISTS (SELECT 1 FROM journal_lines other JOIN accounts a ON a.id = other.account_id
                  WHERE other.journal_id = j.id AND other.account_id <> cash.account_id
                  AND ((? = 'transfer' AND EXISTS (SELECT 1 FROM money_accounts m WHERE m.account_id = other.account_id))
                    OR (? <> 'transfer' AND a.category = ?)))
            LIMIT 1");
        $transfer = $this->db->prepare('SELECT 1 FROM fund_transfers WHERE transfer_date = ? AND description = ? AND amount = ? AND (from_fund_id = ? OR to_fund_id = ?) LIMIT 1');
        $seen = [];
        $duplicates = [];
        foreach ($rows as $index => $row) {
            $identity = json_encode([$row['date'], mb_strtolower($row['description']), $row['kind'], $row['amount']], JSON_THROW_ON_ERROR);
            $category = $row['kind'] === 'in' ? 'income' : 'expense';
            $journal->execute([$row['date'], $row['description'], $account, $fund, $row['amount'], $row['kind'], $row['kind'] === 'in' ? 'debit' : 'credit', $row['kind'], $row['kind'], $category]);
            $exists = (bool) $journal->fetchColumn();
            if ($row['kind'] === 'transfer' && !$exists) {
                $transfer->execute([$row['date'], $row['description'], $row['amount'], $fund, $fund]);
                $exists = (bool) $transfer->fetchColumn();
            }
            if ($exists || isset($seen[$identity])) {
                $duplicates[] = $index;
            }
            $seen[$identity] = true;
        }
        return $duplicates;
    }

    /** @param array<string, mixed> $input */
    private function spreadsheetImport(Request $request, Response $response, array $input, int $actor): Response
    {
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 8) {
            throw new AccountingError('Excel import needs a database update.');
        }
        $action = $request->getMethod() === 'POST' ? $this->text($input, 'action') : '';
        if ($action === '') {
            return $this->view($response, 'money_import', ['stage' => 'upload']);
        }
        [$path, $size, $fileHash] = $this->importFile($request);
        $import = SpreadsheetImport::open($path, $size);
        if ($action === 'inspect') {
            $accounts = array_values(array_filter($this->ledger->moneyAccounts(), static fn (array $account): bool => (bool) $account['active']));
            $ids = array_map('intval', array_column($accounts, 'id'));
            $funds = array_values(array_filter($this->reports->fundBalances('9999-12-31'), static fn (array $fund): bool => $fund['active'] && $fund['account_id'] !== null && in_array((int) $fund['account_id'], $ids, true)));
            return $this->view($response, 'money_import', ['stage' => 'mapping', 'sheets' => $import->sheets(), 'file_hash' => $fileHash, 'money_accounts' => $accounts, 'funds' => $funds, 'categories' => $this->ledger->accounts()]);
        }
        if (!in_array($action, ['preview', 'commit'], true) || !hash_equals($this->text($input, 'file_hash'), $fileHash)) {
            throw new AccountingError('Choose the same workbook that was inspected.');
        }
        $mapping = $input['map'] ?? null;
        if (!is_array($mapping)) {
            throw new AccountingError('Map the worksheet columns.');
        }
        $account = $this->id($input, 'account');
        $fund = $this->id($input, 'fund');
        $income = $this->text($input, 'income');
        $expense = $this->text($input, 'expense');
        $dateFormat = $this->text($input, 'date_format');
        $signPreview = fn (array $checks): string => hash_hmac('sha256', json_encode(['spreadsheet-preview-v2', $fileHash, $mapping, $account, $fund, $income, $expense, $dateFormat, $checks], JSON_THROW_ON_ERROR), $this->config->string('setup_token').':'.$_SESSION['csrf']);
        $transferChecks = $input['transfer_checks'] ?? [];
        if ($action === 'commit' && (!is_array($transferChecks) || !hash_equals($signPreview($transferChecks), $this->text($input, 'preview_signature')))) {
            throw new AccountingError('The import settings changed or the balance checks did not pass. Preview the workbook again.');
        }
        $rows = $import->rows($mapping, $this->company['base_currency'], $dateFormat, $action === 'preview');
        $moneyAccounts = array_values(array_filter($this->ledger->moneyAccounts(), static fn (array $item): bool => (bool) $item['active']));
        $activeAccounts = array_map('intval', array_column($moneyAccounts, 'id'));
        $funds = array_values(array_filter($this->reports->fundBalances('9999-12-31'), static fn (array $item): bool => $item['active'] && $item['account_id'] !== null && in_array((int) $item['account_id'], $activeAccounts, true)));
        $fundAccounts = [];
        $fundNames = [];
        foreach ($funds as $item) {
            $fundAccounts[(int) $item['id']] = (int) $item['account_id'];
            $fundNames[(int) $item['id']] = $item['name'];
        }
        if (($fundAccounts[$fund] ?? null) !== $account) {
            throw new AccountingError('Choose an active fund belonging to the selected account.');
        }
        $categories = [];
        $categoryNames = [];
        foreach ($this->ledger->accounts() as $item) {
            if ($item['active'] && !$item['is_group'] && $item['currency'] === null) {
                $categories[(int) $item['id']] = $item['category'];
                $categoryNames[(int) $item['id']] = $item['name'];
            }
        }
        foreach ($rows as $row) {
            $category = $row['kind'] === 'in' ? $income : ($row['kind'] === 'out' ? $expense : '');
            if ($category !== '' && (!preg_match('/^[1-9]\d{0,17}$/D', $category) || ($categories[(int) $category] ?? null) !== ($row['kind'] === 'in' ? 'income' : 'expense'))) {
                throw new AccountingError('Choose an active category for each transaction type.');
            }
            if ($category === '' && $row['kind'] !== 'transfer') {
                throw new AccountingError('Choose an income and/or expense category for the transactions in this workbook.');
            }
        }
        if ($action === 'preview') {
            $transferChecks = [];
            foreach ($rows as $index => $row) {
                if (in_array($row['balance_status'], ['transfer_in', 'transfer_out'], true)) {
                    $transferChecks[$index] = substr($row['balance_status'], 9);
                }
            }
            $signature = $import->hasBalanceErrors() ? '' : $signPreview($transferChecks);
            $accountNames = array_column($moneyAccounts, 'name', 'id');
            return $this->view($response, 'money_import', ['stage' => 'preview', 'rows' => $rows, 'skipped' => $import->skipped(), 'balance_errors' => $import->hasBalanceErrors(), 'out_of_order' => $this->importOutOfOrder($rows), 'duplicates' => $this->importDuplicates($rows, $account, $fund), 'mapping' => $mapping, 'file_hash' => $fileHash, 'account' => $account, 'fund' => $fund, 'income' => $income, 'expense' => $expense, 'date_format' => $dateFormat, 'preview_signature' => $signature, 'funds' => $funds, 'account_name' => $accountNames[$account], 'fund_name' => $fundNames[$fund], 'income_name' => $categoryNames[(int) $income] ?? '', 'expense_name' => $categoryNames[(int) $expense] ?? '']);
        }
        if ($this->importOutOfOrder($rows) && $this->text($input, 'confirm_order') !== '1') {
            throw new AccountingError('Confirm that out-of-order rows will be posted in date order.');
        }
        $transfers = $input['transfers'] ?? [];
        if (!is_array($transfers)) {
            throw new AccountingError('Choose a direction and destination for each transfer.');
        }
        $batchKey = hash('sha256', json_encode(['spreadsheet-batch-v1', $fileHash, $account, $fund], JSON_THROW_ON_ERROR));
        $batchDigest = hash('sha256', json_encode([$mapping, $income, $expense, $dateFormat, $transfers], JSON_THROW_ON_ERROR));
        $confirmed = $this->text($input, 'confirm_duplicates') === '1';
        Database::transaction($this->db, function () use ($rows, $fileHash, $account, $fund, $fundAccounts, $income, $expense, $transfers, $transferChecks, $actor, $batchKey, $batchDigest, $confirmed): void {
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $existing = $this->db->prepare('SELECT created_by, request_digest FROM money_batches WHERE request_key = ?');
            $existing->execute([$batchKey]);
            $batch = $existing->fetch();
            if ($batch) {
                if ((int) $batch['created_by'] !== $actor || !hash_equals($batch['request_digest'], $batchDigest)) {
                    throw new AccountingError('This workbook was already imported to this account and fund with different settings or by another user.');
                }
                return;
            }
            if (!$confirmed && $this->importDuplicates($rows, $account, $fund) !== []) {
                throw new AccountingError('Possible duplicates were found. Preview the workbook again and confirm before importing.');
            }
            $order = array_keys($rows);
            usort($order, static fn (int $a, int $b): int => [$rows[$a]['date'], $a] <=> [$rows[$b]['date'], $b]);
            foreach ($order as $index) {
                $row = $rows[$index];
                $key = hash('sha256', json_encode(['spreadsheet-v1', $fileHash, $account, $fund, $row['sheet'], $row['row']], JSON_THROW_ON_ERROR));
                try {
                    if ($row['kind'] !== 'transfer') {
                        $this->ledger->recordMoney($actor, $row['kind'], $account, (int) ($row['kind'] === 'in' ? $income : $expense), $row['date'], $row['description'], $row['amount'], $key, $fund);
                        continue;
                    }
                    $transfer = $transfers[$index] ?? null;
                    if (!is_array($transfer) || !in_array($transfer['direction'] ?? null, ['in', 'out'], true)) {
                        throw new AccountingError('Choose the transfer direction.');
                    }
                    if (isset($transferChecks[$index]) && $transferChecks[$index] !== $transfer['direction']) {
                        throw new AccountingError('The transfer direction does not match the checked preview.');
                    }
                    $otherFund = $this->id($transfer, 'fund');
                    if (!isset($fundAccounts[$otherFund]) || $otherFund === $fund) {
                        throw new AccountingError('Choose a different active fund for the transfer.');
                    }
                    $fromFund = $transfer['direction'] === 'out' ? $fund : $otherFund;
                    $toFund = $transfer['direction'] === 'out' ? $otherFund : $fund;
                    $fromAccount = $fundAccounts[$fromFund];
                    $toAccount = $fundAccounts[$toFund];
                    if ($fromAccount === $toAccount) {
                        $this->ledger->transferFunds($actor, $fromFund, $toFund, $row['date'], $row['description'], $row['amount'], $key);
                    } else {
                        $this->ledger->recordMoney($actor, 'transfer', $fromAccount, $toAccount, $row['date'], $row['description'], $row['amount'], $key, $fromFund, $toFund);
                    }
                } catch (AccountingError $e) {
                    throw new AccountingError($row['sheet'].' row '.$row['row'].': '.$e->getMessage(), 0, $e);
                }
            }
            $this->db->prepare('INSERT INTO money_batches (request_key, request_digest, created_by, row_count) VALUES (?, ?, ?, ?)')->execute([$batchKey, $batchDigest, $actor, count($rows)]);
            Database::audit($this->db, $actor, 'money.imported', ['batch' => (int) $this->db->lastInsertId(), 'count' => count($rows)]);
        });
        return $this->redirect($response, '/money');
    }

    /** @param list<array{date: string}> $rows */
    private function importOutOfOrder(array $rows): bool
    {
        $previous = null;
        foreach ($rows as $row) {
            if ($previous !== null && $row['date'] < $previous) {
                return true;
            }
            $previous = $row['date'];
        }
        return false;
    }

    private function activityReceiptIds(int $schema): string
    {
        if ($schema < 9) {
            return 'SELECT NULL WHERE 1 = 0';
        }
        $active = $schema >= 11 ? ' WHERE removed_at IS NULL' : '';
        $receipts = 'SELECT journal_id FROM expense_receipts'.$active;
        if ($schema < 10) {
            return $receipts;
        }
        return "WITH RECURSIVE receipt_chain (journal_id) AS ($receipts UNION DISTINCT
            SELECT c.replacement_id FROM correction_requests c JOIN receipt_chain r ON c.target_id = r.journal_id
            WHERE c.target_type = 'journal' AND c.status = 'approved' AND c.replacement_id IS NOT NULL)
            SELECT journal_id FROM receipt_chain";
    }

    private function activityQuery(int $schema, bool $moneyOnly = false, ?string $start = null, ?string $end = null, ?int $accountId = null, ?int $fundId = null, string $search = '', string $receiptStatus = ''): string
    {
        $filter = $moneyOnly ? ' AND EXISTS (SELECT 1 FROM journal_lines cash JOIN money_accounts m ON m.account_id = cash.account_id WHERE cash.journal_id = j.id)' : '';
        $journalDates = ($start !== null ? ' AND j.entry_date >= '.$this->db->quote($start) : '').($end !== null ? ' AND j.entry_date <= '.$this->db->quote($end) : '');
        $transferFilter = ($start !== null ? ' AND t.transfer_date >= '.$this->db->quote($start) : '').($end !== null ? ' AND t.transfer_date <= '.$this->db->quote($end) : '');
        if ($accountId !== null || $fundId !== null) {
            if ($schema >= 8) {
                $filter .= ' AND EXISTS (SELECT 1 FROM journal_account_funds selected WHERE selected.journal_id = j.id'
                    .($accountId !== null ? ' AND selected.account_id = '.$accountId : '')
                    .($fundId !== null ? ' AND selected.fund_id = '.$fundId : '').')';
            } else {
                if ($accountId !== null) {
                    $filter .= ' AND EXISTS (SELECT 1 FROM journal_lines selected WHERE selected.journal_id = j.id AND selected.account_id = '.$accountId.')';
                }
                if ($fundId !== null) {
                    $filter .= ' AND COALESCE((SELECT fund_id FROM journal_funds WHERE journal_id = j.id), (SELECT fund_id FROM journal_funds WHERE journal_id = j.reversal_of), 1) = '.$fundId;
                }
            }
            if ($accountId !== null) {
                $transferFilter .= $schema >= 8 ? ' AND src.account_id = '.$accountId : ' AND 1 = 0';
            }
            if ($fundId !== null) {
                $transferFilter .= ' AND (t.from_fund_id = '.$fundId.' OR t.to_fund_id = '.$fundId.')';
            }
        }
        if ($search !== '') {
            $term = $this->db->quote($search);
            $filter .= ' AND (LOCATE('.$term.', j.description) > 0 OR EXISTS (SELECT 1 FROM journal_lines search_line JOIN accounts search_account ON search_account.id = search_line.account_id WHERE search_line.journal_id = j.id AND LOCATE('.$term.', search_account.name) > 0)';
            if ($schema >= 8) {
                $filter .= ' OR EXISTS (SELECT 1 FROM journal_account_funds search_allocation JOIN funds search_fund ON search_fund.id = search_allocation.fund_id WHERE search_allocation.journal_id = j.id AND LOCATE('.$term.', search_fund.name) > 0)';
            }
            if ($schema >= 3) {
                $amountJoin = $schema >= 8 && $fundId !== null ? ' LEFT JOIN journal_account_funds search_fund ON search_fund.journal_id = x.journal_id AND search_fund.account_id = x.account_id' : '';
                $amountFilter = ($accountId !== null ? ' AND x.account_id = '.$accountId : '').($fundId !== null && $schema >= 8 ? ' AND search_fund.fund_id = '.$fundId : '');
                $debit = "SUM(CASE WHEN x.side = 'debit' THEN x.base_amount ELSE 0 END)";
                $credit = "SUM(CASE WHEN x.side = 'credit' THEN x.base_amount ELSE 0 END)";
                $amount = $accountId !== null || $fundId !== null ? "$debit - $credit"
                    : "CASE WHEN COUNT(DISTINCT x.account_id) > 1 AND $debit > 0 AND $credit > 0 THEN GREATEST($debit, $credit) ELSE $debit - $credit END";
                $filter .= " OR LOCATE($term, CAST(COALESCE((SELECT $amount FROM journal_lines x JOIN money_accounts xm ON xm.account_id = x.account_id $amountJoin WHERE x.journal_id = j.id $amountFilter), (SELECT SUM(CASE WHEN x.side = 'debit' THEN x.base_amount ELSE 0 END) FROM journal_lines x WHERE x.journal_id = j.id)) AS CHAR)) > 0";
            }
            $filter .= ')';
            $transferFilter .= ' AND (LOCATE('.$term.', t.description) > 0 OR LOCATE('.$term.', src.name) > 0 OR LOCATE('.$term.', dst.name) > 0 OR LOCATE('.$term.', CAST(t.amount AS CHAR)) > 0'.($schema >= 8 ? ' OR LOCATE('.$term.', a.name) > 0' : '').')';
        }
        if ($receiptStatus !== '') {
            $filter .= ' AND j.id '.($receiptStatus === 'with' ? 'IN' : 'NOT IN').' ('.$this->activityReceiptIds($schema).')';
            if ($receiptStatus === 'with') {
                $transferFilter .= ' AND 1 = 0';
            }
        }
        $query = "SELECT j.id, j.entry_date, j.description, 'journal' AS activity_type, NULL AS account, NULL AS fund, NULL AS amount FROM journals j WHERE j.status = 'posted'".$filter.$journalDates;
        if ($schema >= 7) {
            $account = $schema >= 8 ? 'a.name' : 'NULL';
            $accountJoin = $schema >= 8 ? 'LEFT JOIN accounts a ON a.id = src.account_id' : '';
            $amount = $fundId === null ? 't.amount' : 'CASE WHEN t.to_fund_id = '.$fundId.' THEN t.amount ELSE -t.amount END';
            $query .= " UNION ALL SELECT t.id, t.transfer_date, t.description, 'fund_transfer', $account, CONCAT(src.name, ' → ', dst.name), $amount
                FROM fund_transfers t JOIN funds src ON src.id = t.from_fund_id JOIN funds dst ON dst.id = t.to_fund_id $accountJoin WHERE 1 = 1".$transferFilter;
        }
        return $query;
    }

    /** @return list<array<string, mixed>> */
    private function recentActivity(int $schema, int $limit, bool $moneyOnly = false, int $offset = 0, ?string $monthStart = null, ?string $monthEnd = null, ?int $accountId = null, ?int $fundId = null, string $search = '', string $receiptStatus = ''): array
    {
        $query = $this->activityQuery($schema, $moneyOnly, $monthStart, $monthEnd, $accountId, $fundId, $search, $receiptStatus);
        $items = $this->db->query($query.' ORDER BY entry_date DESC, id DESC, activity_type DESC LIMIT '.(int) $limit.' OFFSET '.(int) $offset)->fetchAll();
        $ids = array_column(array_values(array_filter($items, static fn (array $item): bool => $item['activity_type'] === 'journal')), 'id');
        if ($schema < 3 || $ids === []) {
            return $items;
        }
        $fundJoin = '';
        $fund = 'NULL';
        if ($schema >= 8) {
            $fundJoin = 'LEFT JOIN journal_account_funds ja ON ja.journal_id = l.journal_id AND ja.account_id = l.account_id LEFT JOIN funds f ON f.id = ja.fund_id';
            $fund = 'f.name';
        } elseif ($schema >= 5) {
            $fundJoin = 'LEFT JOIN journal_funds jf ON jf.journal_id = l.journal_id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of LEFT JOIN funds f ON f.id = COALESCE(jf.fund_id, original.fund_id, 1)';
            $fund = 'f.name';
        }
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $fundIdExpression = $schema >= 8 ? 'ja.fund_id' : ($schema >= 5 ? 'COALESCE(jf.fund_id, original.fund_id, 1)' : 'NULL');
        $statement = $this->db->prepare("SELECT l.journal_id, l.side, l.base_amount, a.id AS account_id, a.name AS account, $fund AS fund, $fundIdExpression AS fund_id
            FROM journal_lines l JOIN journals j ON j.id = l.journal_id JOIN money_accounts m ON m.account_id = l.account_id
            JOIN accounts a ON a.id = l.account_id $fundJoin WHERE l.journal_id IN ($placeholders) ORDER BY l.id");
        $statement->execute($ids);
        $details = [];
        foreach ($statement->fetchAll() as $line) {
            $id = (int) $line['journal_id'];
            $details[$id] ??= ['accounts' => [], 'funds' => [], 'debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero(), 'selected' => BigDecimal::zero()];
            $details[$id]['accounts'][(int) $line['account_id']] = $line['account'];
            if ($line['fund'] !== null) {
                $details[$id]['funds'][$line['fund']] = true;
            }
            $details[$id][$line['side']] = $details[$id][$line['side']]->plus($line['base_amount']);
            if (($accountId === null || (int) $line['account_id'] === $accountId) && ($fundId === null || (int) $line['fund_id'] === $fundId)) {
                $amount = BigDecimal::of((string) $line['base_amount']);
                $details[$id]['selected'] = $details[$id]['selected']->plus($line['side'] === 'debit' ? $amount : $amount->negated());
            }
        }
        $withoutMoney = array_values(array_diff($ids, array_keys($details)));
        if ($withoutMoney !== []) {
            $placeholders = implode(',', array_fill(0, count($withoutMoney), '?'));
            $statement = $this->db->prepare("SELECT l.journal_id, l.side, l.base_amount, a.id AS account_id, a.name AS account
                FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.journal_id IN ($placeholders) ORDER BY l.id");
            $statement->execute($withoutMoney);
            foreach ($statement->fetchAll() as $line) {
                $id = (int) $line['journal_id'];
                $details[$id] ??= ['accounts' => [], 'funds' => [], 'debit' => BigDecimal::zero(), 'credit' => BigDecimal::zero(), 'general' => true];
                $details[$id]['accounts'][(int) $line['account_id']] = $line['account'];
                $details[$id][$line['side']] = $details[$id][$line['side']]->plus($line['base_amount']);
            }
        }
        foreach ($items as &$item) {
            $detail = $item['activity_type'] === 'journal' ? ($details[(int) $item['id']] ?? null) : null;
            if ($detail === null) {
                continue;
            }
            $item['account'] = implode(', ', array_values($detail['accounts']));
            $item['fund'] = implode(', ', array_keys($detail['funds']));
            $isTransfer = count($detail['accounts']) > 1 && !$detail['debit']->isZero() && !$detail['credit']->isZero();
            $item['kind'] = !empty($detail['general']) ? 'journal' : ($isTransfer ? 'transfer' : ($detail['debit']->isGreaterThanOrEqualTo($detail['credit']) ? 'money_in' : 'money_out'));
            $item['amount'] = (string) (($accountId !== null || $fundId !== null) && empty($detail['general']) ? $detail['selected'] : (!empty($detail['general']) ? $detail['debit'] : ($isTransfer
                ? ($detail['debit']->isGreaterThan($detail['credit']) ? $detail['debit'] : $detail['credit'])
                : $detail['debit']->minus($detail['credit']))));
        }
        unset($item);
        return $items;
    }

    private function latestActivityDate(int $schema, ?string $before = null, ?int $accountId = null, ?int $fundId = null, string $search = '', string $receiptStatus = ''): ?string
    {
        $end = $before === null ? null : (new \DateTimeImmutable($before))->modify('-1 day')->format('Y-m-d');
        $query = $this->activityQuery($schema, false, null, $end, $accountId, $fundId, $search, $receiptStatus);
        $date = $this->db->query('SELECT MAX(entry_date) FROM ('.$query.') dates')->fetchColumn();
        return is_string($date) ? $date : null;
    }

    /** @return array{in: string, out: string, net: string} */
    private function activitySummary(int $schema, ?string $start, ?string $end, ?int $accountId, ?int $fundId, string $search, string $receiptStatus = ''): array
    {
        if ($schema < 3) {
            return ['in' => '0', 'out' => '0', 'net' => '0'];
        }
        $matching = $this->activityQuery($schema, false, $start, $end, $accountId, $fundId, $search, $receiptStatus);
        $allocationJoin = $schema >= 8 ? ' LEFT JOIN journal_account_funds allocation ON allocation.journal_id = l.journal_id AND allocation.account_id = l.account_id' : '';
        $lineFilter = $accountId === null ? '' : ' AND l.account_id = '.$accountId;
        if ($fundId !== null && $schema >= 8) {
            $lineFilter .= ' AND allocation.fund_id = '.$fundId;
        }
        $impacts = "SELECT SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END) AS impact
            FROM ($matching) selected JOIN journal_lines l ON selected.activity_type = 'journal' AND l.journal_id = selected.id
            JOIN money_accounts m ON m.account_id = l.account_id $allocationJoin WHERE 1 = 1 $lineFilter GROUP BY l.journal_id";
        if ($schema >= 7 && $fundId !== null) {
            $impacts .= " UNION ALL SELECT CASE WHEN t.to_fund_id = $fundId THEN t.amount ELSE -t.amount END
                FROM ($matching) selected JOIN fund_transfers t ON selected.activity_type = 'fund_transfer' AND t.id = selected.id";
        }
        $totals = $this->db->query("SELECT COALESCE(SUM(CASE WHEN impact > 0 THEN impact ELSE 0 END), 0) AS money_in,
            COALESCE(SUM(CASE WHEN impact < 0 THEN -impact ELSE 0 END), 0) AS money_out FROM ($impacts) impacts")->fetch();
        $in = BigDecimal::of((string) $totals['money_in']);
        $out = BigDecimal::of((string) $totals['money_out']);
        return ['in' => (string) $in, 'out' => (string) $out, 'net' => (string) $in->minus($out)];
    }

    /** @param list<array<string, mixed>> $items
     * @return list<array<string, mixed>>
     */
    private function activityPageDetails(array $items, int $schema, ?string $start, ?string $end, ?int $accountId, ?int $fundId, bool $full): array
    {
        $ids = array_column(array_values(array_filter($items, static fn (array $item): bool => $item['activity_type'] === 'journal')), 'id');
        $receiptIds = [];
        $categories = [];
        if ($ids !== []) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            if ($schema >= 9) {
                $query = $this->db->prepare('SELECT id FROM journals WHERE id IN ('.$placeholders.') AND id IN ('.$this->activityReceiptIds($schema).')');
                $query->execute($ids);
                $receiptIds = array_fill_keys(array_map('intval', $query->fetchAll(PDO::FETCH_COLUMN)), true);
            }
            if ($full && $schema >= 3) {
                $merge = $schema >= 22 ? 'LEFT JOIN category_merges cm ON cm.source_id = l.account_id' : '';
                $category = $schema >= 22 ? 'COALESCE(cm.target_id, l.account_id)' : 'l.account_id';
                $query = $this->db->prepare("SELECT l.journal_id, GROUP_CONCAT(DISTINCT CONCAT(a.code, ' ', a.name) ORDER BY a.code SEPARATOR ', ') AS category
                    FROM journal_lines l $merge JOIN accounts a ON a.id = $category
                    LEFT JOIN money_accounts m ON m.account_id = l.account_id
                    WHERE l.journal_id IN ($placeholders) AND m.account_id IS NULL GROUP BY l.journal_id");
                $query->execute($ids);
                $categories = array_column($query->fetchAll(), 'category', 'journal_id');
            }
        }
        $balances = [];
        if ($full && ($accountId !== null || $fundId !== null)) {
            $join = '';
            $filter = $accountId === null ? '' : ' AND l.account_id = '.$accountId;
            if ($fundId !== null) {
                $join = $schema >= 8
                    ? ' LEFT JOIN journal_account_funds jaf ON jaf.journal_id = j.id AND jaf.account_id = l.account_id LEFT JOIN funds df ON df.account_id = l.account_id AND df.is_default = 1'
                    : ' LEFT JOIN journal_funds jf ON jf.journal_id = j.id LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of';
                $filter .= $schema >= 8 ? ' AND COALESCE(jaf.fund_id, df.id) = '.$fundId : ' AND COALESCE(jf.fund_id, original.fund_id, 1) = '.$fundId;
            }
            $journalEnd = $end === null ? '' : ' AND j.entry_date <= '.$this->db->quote($end);
            $transferEnd = $end === null ? '' : ' AND t.transfer_date <= '.$this->db->quote($end);
            $movements = "SELECT j.id, j.entry_date, 'journal' AS activity_type, SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END) AS impact
                FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id $join
                WHERE j.status = 'posted' $journalEnd $filter GROUP BY j.id, j.entry_date";
            if ($fundId !== null && $schema >= 7) {
                $accountFilter = $accountId !== null && $schema >= 8 ? ' AND f.account_id = '.$accountId : ($accountId !== null ? ' AND 1 = 0' : '');
                $movements .= " UNION ALL SELECT t.id, t.transfer_date, 'fund_transfer', CASE WHEN t.to_fund_id = $fundId THEN t.amount ELSE -t.amount END
                    FROM fund_transfers t JOIN funds f ON f.id = t.from_fund_id
                    WHERE (t.from_fund_id = $fundId OR t.to_fund_id = $fundId) $transferEnd $accountFilter";
            } elseif ($fundId === null && $schema >= 8) {
                $movements .= " UNION ALL SELECT t.id, t.transfer_date, 'fund_transfer', 0 FROM fund_transfers t JOIN funds f ON f.id = t.from_fund_id
                    WHERE f.account_id = $accountId $transferEnd";
            }
            $query = $this->db->query("SELECT id, activity_type, balance FROM (
                SELECT id, entry_date, activity_type, SUM(impact) OVER (ORDER BY entry_date, id, activity_type ROWS UNBOUNDED PRECEDING) AS balance FROM ($movements) movements
                ) running".($start === null ? '' : ' WHERE entry_date >= '.$this->db->quote($start)));
            foreach ($query->fetchAll() as $row) {
                $balances[$row['activity_type'].':'.$row['id']] = (string) $row['balance'];
            }
        }
        foreach ($items as &$item) {
            $id = (int) $item['id'];
            $item['has_receipt'] = $item['activity_type'] === 'journal' && isset($receiptIds[$id]);
            $item['category_codes'] = $item['activity_type'] === 'journal' ? ($categories[$id] ?? '') : '';
            $item['running_balance'] = $balances[$item['activity_type'].':'.$id] ?? null;
        }
        unset($item);
        return $items;
    }

    /** @param array<string, mixed> $query
     * @return array{period: string, month: string, year: int, start: ?string, end: ?string, params: array<string, string>}
     */
    private function activityPeriod(array $query, string $defaultDate): array
    {
        $period = $this->text($query, 'period') ?: 'month';
        if (!in_array($period, ['month', 'calendar', 'fiscal', 'all', 'custom'], true)) {
            throw new AccountingError('Choose a valid activity period.');
        }
        $month = $this->text($query, 'month') ?: ($this->text($query, 'anchor') ?: substr($defaultDate, 0, 7));
        if (!preg_match('/^(\d{4})-(\d{2})$/D', $month, $parts) || (int) $parts[1] < 1000 || !checkdate((int) $parts[2], 1, (int) $parts[1])) {
            throw new AccountingError('Choose a valid activity month.');
        }
        $year = (int) $parts[1];
        $fiscalStart = $this->company['fiscal_start'] ?? '01-01';
        Amounts::date('2001-'.$fiscalStart);
        $anchorDay = $month === substr($defaultDate, 0, 7) ? substr($defaultDate, 5) : substr($month, 5).'-01';
        if ($period === 'fiscal' && $anchorDay < $fiscalStart) {
            $year = max(1000, $year - 1);
        }
        $hasYear = array_key_exists('year_choice', $query) || array_key_exists('year', $query);
        $selectedYear = array_key_exists('year_choice', $query) ? $this->text($query, 'year_choice') : $this->text($query, 'year');
        if ($hasYear) {
            if (!preg_match('/^[0-9]{4}$/D', $selectedYear) || (int) $selectedYear < 1000) {
                throw new AccountingError('Choose a valid activity year.');
            }
            $year = (int) $selectedYear;
        }
        if ($period === 'month') {
            $monthChoice = array_key_exists('month_choice', $query) ? $this->text($query, 'month_choice') : $parts[2];
            $month = sprintf('%04d-%s', $year, $monthChoice);
            if (!preg_match('/^\d{4}-(\d{2})$/D', $month, $monthParts) || !checkdate((int) $monthParts[1], 1, $year)) {
                throw new AccountingError('Choose a valid activity month.');
            }
            $start = $month.'-01';
            $end = (new \DateTimeImmutable($start))->modify('last day of this month')->format('Y-m-d');
            $params = ['month' => $month];
        } elseif ($period === 'calendar' || $period === 'fiscal') {
            $start = sprintf('%04d-', $year).($period === 'fiscal' ? $fiscalStart : '01-01');
            $end = $year === 9999 ? '9999-12-31' : (new \DateTimeImmutable($start))->modify('+1 year -1 day')->format('Y-m-d');
            $month = substr($start, 0, 7);
            $params = ['period' => $period, 'year' => (string) $year];
        } elseif ($period === 'custom') {
            $hasDates = array_key_exists('start', $query) || array_key_exists('end', $query);
            $start = $this->dateFormat->parse($hasDates ? $this->text($query, 'start') : $month.'-01', 'start');
            $end = $this->dateFormat->parse($hasDates ? $this->text($query, 'end') : (new \DateTimeImmutable($month.'-01'))->modify('last day of this month')->format('Y-m-d'), 'end');
            if ($start > $end) {
                throw new AccountingError('Report end precedes its start.');
            }
            $month = substr($start, 0, 7);
            $params = ['period' => 'custom', 'start' => $start, 'end' => $end];
        } else {
            $start = $end = null;
            $params = ['period' => 'all'];
        }
        return ['period' => $period, 'month' => $month, 'year' => $year, 'start' => $start, 'end' => $end, 'params' => $params];
    }

    /** @return array<string, mixed> */
    private function transactionDetails(string $type, int $id, int $schema): array
    {
        if ($type === 'fund_transfer') {
            if ($schema < 7) {
                throw new AccountingError('Fund transfers need a database update.');
            }
            $account = $schema >= 8 ? 'a.name' : 'NULL';
            $join = $schema >= 8 ? 'LEFT JOIN accounts a ON a.id = src.account_id' : '';
            $query = $this->db->prepare("SELECT t.transfer_date AS entry_date, t.description, t.amount, $account AS account,
                CONCAT(src.name, ' → ', dst.name) AS fund FROM fund_transfers t
                JOIN funds src ON src.id = t.from_fund_id JOIN funds dst ON dst.id = t.to_fund_id $join WHERE t.id = ?");
            $query->execute([$id]);
            $details = $query->fetch();
            if (!$details) {
                throw new AccountingError('The fund transfer was not found.');
            }
            return $details + ['category' => 'Transfer', 'can_undo' => false];
        }
        $journal = $this->ledger->journal($id);
        if ($journal['status'] !== 'posted') {
            throw new AccountingError('Only posted transactions can be viewed here.');
        }
        $money = $schema >= 3 ? array_map('intval', $this->db->query('SELECT account_id FROM money_accounts')->fetchAll(PDO::FETCH_COLUMN)) : [];
        $funds = [];
        if ($schema >= 8) {
            $query = $this->db->prepare('SELECT f.name FROM journal_account_funds ja JOIN funds f ON f.id = ja.fund_id WHERE ja.journal_id = ? ORDER BY ja.account_id');
            $query->execute([$id]);
            $funds = $query->fetchAll(PDO::FETCH_COLUMN);
        } elseif ($schema >= 5) {
            $query = $this->db->prepare('SELECT f.name FROM funds f WHERE f.id = COALESCE((SELECT fund_id FROM journal_funds WHERE journal_id = ?), (SELECT fund_id FROM journal_funds WHERE journal_id = ?), 1)');
            $query->execute([$id, $journal['reversal_of']]);
            $funds = $query->fetchAll(PDO::FETCH_COLUMN);
        }
        $accounts = [];
        $categories = [];
        $debit = BigDecimal::zero();
        $credit = BigDecimal::zero();
        $moneyCount = 0;
        foreach ($journal['lines'] as $line) {
            if (in_array((int) $line['account_id'], $money, true)) {
                $accounts[(int) $line['account_id']] = $line['name'];
                ++$moneyCount;
                if ($line['side'] === 'debit') {
                    $debit = $debit->plus($line['base_amount']);
                } else {
                    $credit = $credit->plus($line['base_amount']);
                }
            } else {
                $categories[(int) $line['account_id']] = $line['name'];
            }
        }
        if ($moneyCount === 0) {
            foreach ($journal['lines'] as $line) {
                if ($line['side'] === 'debit') {
                    $debit = $debit->plus($line['base_amount']);
                }
            }
        }
        $reversed = $this->db->prepare("SELECT 1 FROM journals WHERE reversal_of = ? AND status = 'posted'");
        $reversed->execute([$id]);
        return [
            'entry_date' => $journal['entry_date'], 'description' => $journal['description'],
            'amount' => (string) ($moneyCount > 1 && !$debit->isZero() && !$credit->isZero() ? ($debit->isGreaterThan($credit) ? $debit : $credit) : $debit->minus($credit)),
            'account' => implode(', ', $accounts), 'fund' => implode(', ', array_unique($funds)),
            'category' => $categories === [] && $moneyCount > 1 ? 'Transfer' : implode(', ', $categories),
            'can_undo' => $journal['kind'] !== 'reversal' && !$reversed->fetchColumn(),
        ];
    }

    /** @param array<string, mixed> $query
     * @return array{period: string, start: string, end: string}
     */
    private function dashboardPeriod(array $query): array
    {
        $today = new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone']));
        $period = $this->text($query, 'period') ?: 'month';
        if (!in_array($period, ['month', 'quarter', 'year', 'custom'], true)) {
            throw new AccountingError('Choose a valid dashboard period.');
        }
        $start = match ($period) {
            'month' => $today->format('Y-m-01'),
            'quarter' => $today->format('Y-').sprintf('%02d', 1 + 3 * intdiv((int) $today->format('n') - 1, 3)).'-01',
            'year' => $today->format('Y-01-01'),
            'custom' => $this->dateFormat->parse($this->text($query, 'start') ?: $today->format('Y-m-01'), 'start'),
        };
        $end = $period === 'custom' ? $this->dateFormat->parse($this->text($query, 'end') ?: $today->format('Y-m-d'), 'end') : $today->format('Y-m-d');
        if ($start > $end) {
            throw new AccountingError('Report end precedes its start.');
        }
        return ['period' => $period, 'start' => $start, 'end' => $end];
    }

    /** @param array<string, mixed> $input */
    private function dataEntryRoute(Request $request, Response $response, string $path, array $input): Response
    {
        $actor = $this->user['id'] ?? throw new \LogicException('Authentication is required.');
        $method = $request->getMethod();
        $entries = new DataEntry($this->db);
        if ($method === 'GET' && $path === '/') {
            $kind = $this->text($request->getQueryParams(), 'entry_kind');
            $range = $this->dashboardPeriod($request->getQueryParams());
            $available = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 19;
            $widgets = DataEntryPreferences::defaults();
            $invalid = false;
            if ($available) {
                try {
                    $widgets = (new DataEntryPreferences($this->db))->load($actor) ?? $widgets;
                } catch (\UnexpectedValueException) {
                    $invalid = true;
                }
            }
            return $this->view($response, 'data_entry_home', $entries->dashboard($actor, $range['start'], $range['end']) + ['entry_kind' => $kind === 'out' ? 'out' : 'in', 'entry_widgets' => $widgets, 'entry_preferences_invalid' => $invalid, 'entry_dashboard_available' => $available] + $range);
        }
        if ($method === 'GET' && $path === '/entry.js') {
            $script = file_get_contents(__DIR__.'/entry.js');
            if ($script === false) {
                throw new \RuntimeException('Cannot read the entry interface script.');
            }
            $response->getBody()->write($script);
            return $response->withHeader('Content-Type', 'application/javascript; charset=utf-8');
        }
        if ($method === 'GET' && $path === '/entry/new') {
            $kind = $this->text($request->getQueryParams(), 'entry_kind');
            return $this->view($response, 'data_entry_new', ['entry_kind' => $kind === 'out' ? 'out' : 'in']);
        }
        if ($path === '/entry/dashboard' && in_array($method, ['GET', 'POST'], true)) {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 19) {
                throw new AccountingError('Dashboard preferences need a database update.');
            }
            $range = $this->dashboardPeriod($request->getQueryParams());
            $preferences = new DataEntryPreferences($this->db);
            if ($method === 'POST') {
                if ($this->text($input, 'action') === 'reset') {
                    if (array_diff(array_keys($input), ['csrf', 'action']) !== []) {
                        throw new AccountingError($this->translate('dashboard_invalid'));
                    }
                    $preferences->reset($actor);
                } elseif ($this->text($input, 'action') === 'save') {
                    try {
                        $preferences->save($actor, DataEntryPreferences::fromInput($input));
                    } catch (\InvalidArgumentException) {
                        throw new AccountingError($this->translate('dashboard_invalid'));
                    }
                } else {
                    throw new AccountingError($this->translate('dashboard_invalid'));
                }
                return $this->redirect($response, '/?period='.$range['period'].'&start='.$range['start'].'&end='.$range['end']);
            }
            try {
                $widgets = $preferences->load($actor) ?? DataEntryPreferences::defaults();
                $invalid = false;
            } catch (\UnexpectedValueException) {
                $widgets = DataEntryPreferences::defaults();
                $invalid = true;
            }
            return $this->view($response, 'data_entry_dashboard_editor', ['entry_widgets' => $widgets, 'entry_preferences_invalid' => $invalid] + $range);
        }
        if ($method === 'POST' && $path === '/entry') {
            $kind = $this->text($input, 'kind');
            if (!in_array($kind, ['in', 'out'], true)) {
                throw new AccountingError('Choose income or expense.');
            }
            $upload = $request->getUploadedFiles()['receipt'] ?? null;
            if ($upload !== null && !$upload instanceof UploadedFileInterface) {
                throw new AccountingError('Choose a JPEG, PNG, or PDF receipt.');
            }
            $key = $this->text($input, 'request_key');
            $journal = Database::transaction($this->db, function () use ($actor, $kind, $input, $upload, $key): int {
                $journal = $this->ledger->recordMoney($actor, $kind, $this->id($input, 'account'), $this->id($input, 'other'), $this->text($input, 'date'), $this->text($input, 'description'), $this->locale->parse($this->text($input, 'amount')), $key, $this->id($input, 'fund'));
                if ($upload instanceof UploadedFileInterface && $upload->getError() !== UPLOAD_ERR_NO_FILE) {
                    (new ExpenseReceipts($this->db))->add($actor, $journal, $upload, hash('sha256', 'receipt:'.$key));
                }
                return $journal;
            });
            return $this->redirect($response, '/entry/'.$journal);
        }
        if (preg_match('#^/entry/([1-9][0-9]{0,17})$#D', $path, $match)) {
            $id = (int) $match[1];
            $data = $entries->journal($actor, $id);
            if ($method === 'GET') {
                return $this->view($response, 'data_entry_detail', $data);
            }
            if ($method === 'POST') {
                $upload = $request->getUploadedFiles()['receipt'] ?? null;
                if (!$upload instanceof UploadedFileInterface || $upload->getError() === UPLOAD_ERR_NO_FILE) {
                    throw new AccountingError('Choose a JPEG, PNG, or PDF receipt.');
                }
                (new ExpenseReceipts($this->db))->add($actor, $id, $upload, $this->text($input, 'request_key'));
                return $this->redirect($response, '/entry/'.$id);
            }
        }
        if ($method === 'GET' && preg_match('#^/entry/receipts/([1-9][0-9]{0,17})$#D', $path, $match)) {
            $receipt = (new ExpenseReceipts($this->db))->imageForCreator($actor, (int) $match[1]);
            if (!in_array($receipt['media_type'], ['image/jpeg', 'image/png', 'application/pdf'], true)) {
                throw new \RuntimeException('Stored receipt has an unsupported media type.');
            }
            $response->getBody()->write($receipt['image_data']);
            $extension = match ($receipt['media_type']) {
                'image/png' => '.png',
                'application/pdf' => '.pdf',
                default => '.jpg',
            };
            return $response->withHeader('Content-Type', $receipt['media_type'])
                ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'; frame-ancestors 'self'")
                ->withHeader('Content-Disposition', 'inline; filename="receipt-'.$match[1].$extension.'"');
        }
        return $this->view($response, 'data_entry_error', ['error' => $this->translate('permission_denied')], 403);
    }

    /** @param array<string, mixed> $input */
    private function scopedFundRoute(Request $request, Response $response, string $path, array $input): ?Response
    {
        $user = $this->user ?? throw new \LogicException('Authentication is required.');
        $actor = $user['id'];
        $method = $request->getMethod();
        $scope = new ScopedFundAccess($this->db);

        if ($path === '/profile') {
            return null;
        }
        if ($path === '/' || $path === '/reports') {
            return $this->redirect($response, '/my-funds');
        }
        if (preg_match('#^/receipts/([1-9]\d*)$#D', $path, $match) && $method === 'GET') {
            if ($scope->fundForReceipt($actor, (int) $match[1]) === null) {
                return $this->view($response, 'error', ['error' => $this->translate('permission_denied')], 403);
            }
            $receipt = (new ExpenseReceipts($this->db))->image((int) $match[1]);
            if (!in_array($receipt['media_type'], ['image/jpeg', 'image/png', 'application/pdf'], true)) {
                throw new \RuntimeException('Stored receipt has an unsupported media type.');
            }
            $response->getBody()->write($receipt['image_data']);
            $extension = match ($receipt['media_type']) {
                'image/png' => '.png',
                'application/pdf' => '.pdf',
                default => '.jpg',
            };
            return $response->withHeader('Content-Type', $receipt['media_type'])
                ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'; frame-ancestors 'self'")
                ->withHeader('Content-Disposition', 'inline; filename="receipt-'.$match[1].$extension.'"');
        }
        if (preg_match('#^/transactions/(journal|fund_transfer)/([1-9]\d*)$#D', $path, $match)) {
            $type = $match[1];
            $id = (int) $match[2];
            $allowed = $type === 'journal' ? $scope->fundForJournal($actor, $id) !== null : $scope->canViewFundTransfer($actor, $id);
            if (!$allowed) {
                return $this->view($response, 'error', ['error' => $this->translate('permission_denied')], 403);
            }
            if ($method === 'POST' && ($user['role'] !== 'fund_lead'
                || $type !== 'journal'
                || $this->text($input, 'action') !== 'add_receipt'
                || !$scope->canCreateExpenseOnJournal($actor, $id))) {
                return $this->view($response, 'error', ['error' => $this->translate('permission_denied')], 403);
            }
            return null;
        }
        if ($path !== '/my-funds' || !in_array($method, ['GET', 'POST'], true)) {
            return $this->view($response, 'error', ['error' => $this->translate('permission_denied')], 403);
        }
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 21) {
            return $this->view($response, 'error', ['error' => $this->translate('role_unavailable')], 403);
        }
        if ($method === 'POST') {
            if ($user['role'] !== 'fund_lead' || $this->text($input, 'action') !== 'record_expense'
                || array_diff(array_keys($input), ['csrf', 'action', 'fund', 'account', 'category', 'date', 'description', 'amount', 'request_key', 'period', 'start', 'end']) !== []) {
                return $this->view($response, 'error', ['error' => $this->translate('permission_denied')], 403);
            }
            $journal = $this->ledger->recordFundLeadExpense(
                $actor,
                $this->id($input, 'fund'),
                $this->id($input, 'account'),
                $this->id($input, 'category'),
                $this->text($input, 'date'),
                $this->text($input, 'description'),
                $this->locale->parse($this->text($input, 'amount')),
                $this->text($input, 'request_key'),
            );
            $return = ['period' => $this->text($input, 'period')];
            if ($return['period'] === 'custom') {
                $return['start'] = $this->text($input, 'start');
                $return['end'] = $this->text($input, 'end');
            }
            $return['fund'] = (string) $this->id($input, 'fund');
            return $this->redirect($response, '/my-funds?'.http_build_query($return, '', '&', PHP_QUERY_RFC3986));
        }

        $query = $request->getQueryParams();
        $range = $this->dashboardPeriod($query);
        $assignments = $scope->assignments($actor);
        $funds = $scope->funds($actor, $range['end']);
        foreach ($funds as &$fundItem) {
            $fundItem['can_create_expense'] = $assignments[$fundItem['id']] ?? false;
        }
        unset($fundItem);
        $selectedId = $this->text($query, 'fund') === '' ? null : $this->id($query, 'fund');
        if ($selectedId === null && $funds !== []) {
            $selectedId = (int) $funds[0]['id'];
        }
        $selected = null;
        foreach ($funds as $fundItem) {
            if ((int) $fundItem['id'] === $selectedId) {
                $selected = $fundItem;
                break;
            }
        }
        if ($selectedId !== null && $selected === null) {
            throw new AccountingError('Choose an assigned fund.');
        }
        $statement = ['rows' => [], 'income' => '0', 'expenses' => '0'];
        $activities = [];
        $opening = '0';
        $periodRows = [];
        $openingRows = [];
        if ($range['start'] !== '1000-01-01') {
            $openingRows = array_column(
                $this->reports->fundBalances((new \DateTimeImmutable($range['start']))->modify('-1 day')->format('Y-m-d')),
                'balance',
                'id',
            );
        }
        if ($selected !== null) {
            $statement = $this->reports->categoryStatement($range['start'], $range['end'], $selectedId);
            $opening = (string) ($openingRows[$selectedId] ?? '0');
            $activities = $scope->activity($actor, $selectedId, $range['start'], $range['end']);
            $receiptQuery = $this->db->prepare('SELECT COUNT(*) FROM expense_receipts WHERE journal_id = ? AND removed_at IS NULL');
            foreach ($activities as &$activity) {
                if ($activity['activity_type'] === 'journal') {
                    $receiptQuery->execute([(int) $activity['id']]);
                    $activity['has_receipt'] = (int) $receiptQuery->fetchColumn() > 0;
                }
            }
            unset($activity);
        }
        foreach ($funds as $fundItem) {
            $activity = $this->reports->categoryStatement($range['start'], $range['end'], (int) $fundItem['id']);
            $fundItem['income'] = $activity['income'];
            $fundItem['expenses'] = $activity['expenses'];
            $periodRows[] = $fundItem;
        }
        $rows = [['Fund', 'Account', 'Opening', 'Income', 'Expenses', 'Transfers and adjustments', 'Net change', 'Ending', 'Cash share']];
        $periodRowsTotal = ['opening' => '0', 'income' => '0', 'expenses' => '0', 'adjustments' => '0', 'net' => '0', 'ending' => '0'];
        foreach ($periodRows as $fundItem) {
            $fundOpening = (string) ($openingRows[$fundItem['id']] ?? '0');
            $net = BigDecimal::of($fundItem['balance'])->minus($fundOpening);
            $adjustments = $net->minus($fundItem['income'])->plus($fundItem['expenses']);
            $rows[] = [$fundItem['name'], $fundItem['account'] ?? '', $fundOpening, $fundItem['income'], $fundItem['expenses'], (string) $adjustments, (string) $net, $fundItem['balance'], ''];
            foreach (['opening' => $fundOpening, 'income' => $fundItem['income'], 'expenses' => $fundItem['expenses'], 'adjustments' => (string) $adjustments, 'net' => (string) $net, 'ending' => $fundItem['balance']] as $key => $value) {
                $periodRowsTotal[$key] = (string) BigDecimal::of($periodRowsTotal[$key])->plus($value);
            }
        }
        $rows[] = ['Total', '', $periodRowsTotal['opening'], $periodRowsTotal['income'], $periodRowsTotal['expenses'], $periodRowsTotal['adjustments'], $periodRowsTotal['net'], $periodRowsTotal['ending'], ''];
        $export = $this->text($query, 'export');
        if ($export === 'csv') {
            $metadata = [['Report', 'Assigned fund summary'], ['Period start', $range['start']], ['Period end', $range['end']], ['Currency', $this->company['base_currency']]];
            $response->getBody()->write(Reports::csv(array_merge($metadata, [[]], $rows)));
            return $response->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', 'attachment; filename="assigned-fund-summary.csv"');
        }
        if ($export === 'pdf') {
            $html = $this->twig->render('report_view.twig', [
                'pdf' => true, 'report_view' => 'fund-summary', 'start' => $range['start'], 'end' => $range['end'],
                'period' => $range['period'], 'rows' => $rows, 'fund_activity' => ['funds' => $periodRows, 'totals' => $periodRowsTotal],
                'fund_report' => ['funds' => $funds], 'selected_fund' => $selectedId, 'accounts' => [], 'money_accounts' => [],
                'selected_account' => null, 'statement' => $statement, 'company' => $this->company,
                'language' => $this->language, 'direction' => (new Locale($this->language))->direction(),
            ]);
            $response->getBody()->write(ReportPdf::render($html, $this->config->string('storage')));
            return $response->withHeader('Content-Type', 'application/pdf')
                ->withHeader('Content-Disposition', 'attachment; filename="assigned-fund-summary.pdf"')
                ->withHeader('Cache-Control', 'private, no-store');
        }
        if ($export !== '') {
            throw new AccountingError('Choose CSV or PDF export.');
        }

        $expenseCategories = [];
        if ($selected !== null && $user['role'] === 'fund_lead' && $selected['can_create_expense']) {
            $expenseCategories = array_values(array_filter((new DataEntry($this->db))->options()['categories'], static fn (array $category): bool => $category['category'] === 'expense'));
        }
        return $this->view($response, 'scoped_funds', [
            'funds' => $funds, 'selected_fund' => $selected, 'selected_fund_id' => $selectedId,
            'statement' => $statement, 'activities' => $activities, 'opening' => $opening,
            'expense_categories' => $expenseCategories,
        ] + $range);
    }

    public function handle(Request $request, Response $response): Response
    {
        try {
            $response = $this->dispatch($request, $response);
        } catch (AccountingError $e) {
            $message = $this->translateError($e->getMessage());
            if ($request->getHeaderLine('X-OpenAccounts-Fetch') === '1' && $request->getMethod() === 'POST') {
                $response->getBody()->write(json_encode(['error' => $message, 'field' => $e->field], JSON_THROW_ON_ERROR));
                $response = $response->withStatus(400)->withHeader('Content-Type', 'application/json; charset=utf-8');
            } else {
                if ($request->getMethod() === 'POST' && $this->user !== null) {
                    $_SESSION['notice'] = ['type' => 'error', 'message' => $message];
                }
                $response = $this->view($response, $this->user !== null && $this->user['role'] === 'data_entry' ? 'data_entry_error' : 'error', ['error' => $message], 400);
            }
        } catch (\Throwable $e) {
            $reference = bin2hex(random_bytes(8));
            error_log('['.$reference.'] '.get_class($e).': '.$e->getMessage());
            $response->getBody()->write(str_replace('%reference%', $reference, $this->translate('request_failed_reference')));
            $response = $response->withStatus(500)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        if (!$response->hasHeader('Content-Security-Policy')) {
            $response = $response->withHeader('Content-Security-Policy', "default-src 'self'; style-src 'self'; script-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
        }
        return $response->withHeader('Cache-Control', 'no-store')
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function dispatch(Request $request, Response $response): Response
    {
        $this->user = null;
        $this->company = [];
        $this->language = 'en';
        $this->updateStatus = null;
        $this->notifyOnRedirect = false;
        $query = $request->getQueryParams();
        $path = $request->getUri()->getPath();
        $base = $this->config->string('base_path');
        if ($base !== '' && str_starts_with($path, $base.'/')) {
            $path = substr($path, strlen($base));
        }
        if (!$this->config->boolean('rewrite')) {
            $path = $this->text($query, 'route') ?: '/';
        }
        $this->currentPath = $path;
        $post = $request->getMethod() === 'POST';
        $parsed = $request->getParsedBody();
        $input = is_array($parsed) ? $parsed : [];
        if ($post && (!isset($_SESSION['csrf']) || !hash_equals($_SESSION['csrf'], $this->text($input, 'csrf')))) {
            throw new AccountingError('Request expired or CSRF token is invalid. Reload the form.');
        }
        if (!$this->installer->installed()) {
            if ($path !== '/install') {
                return $this->redirect($response, '/install');
            }
            if ($post) {
                $setup = [];
                foreach (['token', 'company', 'currency', 'email', 'password', 'locale', 'timezone', 'fiscal_start'] as $key) {
                    $setup[$key] = $this->text($input, $key);
                }
                $this->installer->install($setup);
                return $this->redirect($response, '/login');
            }
            return $this->view($response, 'install');
        }
        if ($path === '/install') {
            return $this->view($response, 'error', ['error' => 'Installation is already complete.'], 403);
        }
        $this->company = $this->ledger->company();
        $this->locale = new Locale($this->company['locale']);
        $this->dateFormat = new DateFormat($this->company['date_format'] ?? 'ymd', $this->company['time_format'] ?? '24h', $this->company['timezone']);
        $this->user = $this->auth->user();
        if ($this->user !== null) {
            if (!in_array($this->user['interface_language'], ['en', 'th'], true)) {
                throw new \RuntimeException('The user has an unsupported interface language.');
            }
            $this->language = $this->user['interface_language'];
        }
        if ($path === '/login') {
            if ($post) {
                $this->auth->login($this->text($input, 'email'), $this->text($input, 'password'));
                return $this->redirect($response, '/');
            }
            return $this->view($response, 'login');
        }
        if ($this->user === null) {
            return $this->redirect($response, '/login');
        }
        if (isset($input['_date_format']) && $this->text($input, '_date_format') !== ($this->company['date_format'] ?? 'ymd')) {
            throw new AccountingError('The organization date format changed. Reload the page before entering dates.', field: 'date');
        }
        if ($post) {
            foreach (['date', 'due', 'start', 'end'] as $field) {
                if (isset($input[$field]) && $this->text($input, $field) !== '') {
                    $input[$field] = $this->dateFormat->parse($this->text($input, $field), $field);
                }
            }
            $request = $request->withParsedBody($input);
        }
        if ($path === '/ui.js' && !$post && $this->user['role'] !== 'data_entry') {
            $script = file_get_contents(__DIR__.'/ui.js');
            if ($script === false) {
                throw new \RuntimeException('Cannot read the interface script.');
            }
            $response->getBody()->write($script);
            return $response->withHeader('Content-Type', 'application/javascript; charset=utf-8');
        }
        $actor = $this->user['id'];
        if ($path === '/logout' && $post) {
            $this->auth->logout();
            return $this->redirect($response, '/login');
        }
        if ($this->user['role'] === 'data_entry') {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 17) {
                return $this->view($response, 'data_entry_error', ['error' => $this->translate('role_unavailable')], 403);
            }
            $this->notifyOnRedirect = $post;
            return $this->dataEntryRoute($request, $response, $path, $input);
        }
        if (in_array($this->user['role'], ['fund_lead', 'board_viewer'], true)) {
            $scopedResponse = $this->scopedFundRoute($request, $response, $path, $input);
            if ($scopedResponse !== null) {
                return $scopedResponse;
            }
        }
        if (!in_array($this->user['role'], ['admin', 'accountant', 'reader', 'fund_lead', 'board_viewer'], true)) {
            return $this->view($response, 'error', ['error' => $this->translate('role_unavailable')], 403);
        }
        if (!$post && preg_match('#^/receipts/([1-9]\d*)$#D', $path, $receiptMatch)) {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 9) {
                throw new AccountingError('Receipt images need a database update.');
            }
            $receipt = (new ExpenseReceipts($this->db))->image((int) $receiptMatch[1]);
            if (!in_array($receipt['media_type'], ['image/jpeg', 'image/png', 'application/pdf'], true)) {
                throw new \RuntimeException('Stored receipt has an unsupported media type.');
            }
            $response->getBody()->write($receipt['image_data']);
            $extension = match ($receipt['media_type']) {
                'image/png' => '.png',
                'application/pdf' => '.pdf',
                default => '.jpg',
            };
            return $response->withHeader('Content-Type', $receipt['media_type'])
                ->withHeader('Content-Security-Policy', "sandbox; default-src 'none'; frame-ancestors 'self'")
                ->withHeader('Content-Disposition', 'inline; filename="receipt-'.$receiptMatch[1].$extension.'"');
        }
        $this->notifyOnRedirect = $post;
        if ($post && $this->user['role'] === 'reader' && !in_array($path, ['/home/dismiss', '/profile', '/home/dashboard'], true)) {
            return $this->view($response, 'error', ['error' => 'Read-only users cannot change data.'], 403);
        }
        if ($path === '/home/dashboard' && $post) {
            if (!in_array($this->user['role'], ['admin', 'accountant', 'reader'], true)
                || (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 15) {
                return $this->view($response, 'error', ['error' => $this->translate('dashboard_unavailable')], 403);
            }
            $preferences = new DashboardPreferences($this->db);
            $action = $this->text($input, 'action');
            $period = $this->text($input, 'return_period');
            $start = $this->text($input, 'return_start');
            $end = $this->text($input, 'return_end');
            if ($action === 'reset') {
                $preferences->reset($actor);
            } elseif ($action === 'save') {
                $widgets = $this->dashboardInput($input);
                $accounts = array_map('intval', array_column($this->ledger->moneyAccounts(), 'id'));
                $funds = array_map('intval', array_column($this->reports->fundBalances('9999-12-31'), 'id'));
                foreach ($widgets as $widget) {
                    $filters = $widget['filters'];
                    if ((isset($filters['account_id']) && !in_array($filters['account_id'], $accounts, true))
                        || (isset($filters['fund_id']) && !in_array($filters['fund_id'], $funds, true))) {
                        throw new AccountingError($this->translate('dashboard_invalid'));
                    }
                }
                try {
                    $preferences->save($actor, $widgets);
                } catch (\InvalidArgumentException $e) {
                    throw new AccountingError($this->translate('dashboard_invalid'));
                }
            } else {
                throw new AccountingError($this->translate('dashboard_invalid'));
            }
            $return = in_array($period, ['month', 'quarter', 'year'], true) ? '?period='.$period : '';
            if ($period === 'custom' && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $start) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $end)) {
                $return = '?period=custom&start='.$start.'&end='.$end;
            }
            return $this->redirect($response, '/'.$return);
        }
        if ($path === '/profile') {
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($post) {
                if ($schema < 12) {
                    throw new AccountingError('Profile settings need a database update.');
                }
                $name = trim($this->text($input, 'name'));
                $language = $this->text($input, 'language');
                if ($name === '' || mb_strlen($name) > 160 || !in_array($language, ['en', 'th'], true)) {
                    throw new AccountingError('Enter a name and choose an available language.');
                }
                Database::transaction($this->db, function () use ($actor, $name, $language): void {
                    $this->db->prepare('UPDATE users SET name = ?, interface_language = ? WHERE id = ?')->execute([$name, $language, $actor]);
                    Database::audit($this->db, $actor, 'user.profile_updated', ['user' => $actor, 'language' => $language]);
                });
                $this->language = $language;
                return $this->redirect($response, '/profile');
            }
            return $this->view($response, 'profile', ['profile_available' => $schema >= 12]);
        }
        if (in_array($path, ['/admin', '/admin/money', '/admin/categories', '/admin/experience', '/admin/about', '/admin/modules', '/admin/updates', '/admin/updates/check', '/admin/updates/install', '/settings', '/users', '/periods'], true) && $this->user['role'] !== 'admin') {
            return $this->view($response, 'error', ['error' => 'Administrator permission is required.'], 403);
        }
        if ($post && $path === '/money/import' && $this->text($input, 'action') === 'commit') {
            [, , $input['_workbook_hash']] = $this->importFile($request);
            $request = $request->withParsedBody($input);
        }
        if ($post && $path === '/money') {
            unset($input['_receipt_hash']);
            $upload = $request->getUploadedFiles()['receipt'] ?? null;
            if ($upload instanceof UploadedFileInterface && $upload->getError() !== UPLOAD_ERR_NO_FILE) {
                if ($upload->getError() !== UPLOAD_ERR_OK || $upload->getSize() === null || $upload->getSize() < 1 || $upload->getSize() > 4 * 1024 * 1024) {
                    throw new AccountingError('Choose a JPEG, PNG, or PDF receipt no larger than 4 MB.');
                }
                $stream = $upload->getStream();
                if (!$stream->isSeekable()) {
                    throw new AccountingError('The receipt image could not be read completely.');
                }
                $stream->rewind();
                $bytes = $stream->getContents();
                if (strlen($bytes) !== $upload->getSize()) {
                    throw new AccountingError('The receipt image could not be read completely.');
                }
                $input['_receipt_hash'] = hash('sha256', $bytes);
                $request = $request->withParsedBody($input);
            } elseif ($upload !== null && !$upload instanceof UploadedFileInterface) {
                throw new AccountingError('Choose a JPEG, PNG, or PDF receipt.');
            }
        }
        if ($post && $request->getHeaderLine('X-OpenAccounts-Direct') === '1') {
            $allowed = in_array($path, ['/settings', '/admin/experience', '/admin/modules', '/accounts', '/admin/categories', '/admin/money', '/money', '/money/bulk', '/money/import', '/rates', '/periods', '/users', '/invoices/new', '/journals/new', '/home/dismiss', '/fx'], true)
                || preg_match('#^/(invoices|journals)/[1-9]\d*$#D', $path);
            if (!$allowed) {
                throw new AccountingError('This action cannot be saved automatically.');
            }
            $key = $this->text($input, '_direct_key');
            $location = (new DirectSave($this->db, $this->config->string('setup_token')))->perform(
                $actor,
                $key,
                $path,
                $input,
                function () use ($request): string {
                    $result = $this->dispatch($request->withoutHeader('X-OpenAccounts-Direct'), new \Slim\Psr7\Response());
                    if ($result->getStatusCode() !== 303 || $result->getHeaderLine('Location') === '') {
                        throw new AccountingError('The changes could not be saved.');
                    }
                    return $result->getHeaderLine('Location');
                }
            );
            if ($this->text($input, '_direct_reload') === '1') {
                $_SESSION['notice'] = ['type' => 'success', 'message' => 'Saved.'];
            } else {
                unset($_SESSION['notice']);
            }
            $response->getBody()->write(json_encode(['location' => $location], JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
        }
        if ($path === '/admin') {
            return $this->view($response, 'admin');
        }
        if ($path === '/recovery' && !$post) {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 6) {
                return $this->view($response, 'recovery', ['entries' => []]);
            }
            $statement = $this->db->prepare('SELECT kind, values_json, pending FROM money_drafts WHERE user_id = ? ORDER BY kind');
            $statement->execute([$actor]);
            return $this->view($response, 'recovery', ['entries' => $statement->fetchAll()]);
        }
        if ($path === '/admin/categories') {
            if ($post) {
                if ($this->text($input, 'action') === 'edit') {
                    $id = $this->id($input, 'id');
                    $statement = $this->db->prepare("SELECT COUNT(*) FROM accounts WHERE id = ? AND category IN ('income', 'expense')");
                    $statement->execute([$id]);
                    if ((int) $statement->fetchColumn() !== 1) {
                        throw new AccountingError('Choose an income or expense category.');
                    }
                    $this->ledger->editAccount($actor, $id, $this->text($input, 'name'), $this->text($input, 'active') === '1');
                } elseif ($this->text($input, 'action') === 'add') {
                    $category = $this->text($input, 'category');
                    if (!in_array($category, ['income', 'expense'], true)) {
                        throw new AccountingError('Choose income or expense.');
                    }
                    $this->ledger->addAccount($actor, 'C'.bin2hex(random_bytes(12)), $this->text($input, 'name'), $category, null);
                } elseif ($this->text($input, 'action') === 'merge') {
                    if ($this->text($input, 'confirm') !== '1') {
                        throw new AccountingError('Confirm the category merge.');
                    }
                    $this->ledger->mergeCategory($actor, $this->id($input, 'id'), $this->id($input, 'target'));
                } else {
                    throw new AccountingError('Choose a category action.');
                }
                return $this->redirect($response, '/admin/categories');
            }
            return $this->view($response, 'admin_categories', [
                'categories' => array_values(array_filter($this->ledger->accounts(), static fn (array $account): bool => in_array($account['category'], ['income', 'expense'], true) && !$account['is_group'])),
                'category_merges' => $this->ledger->categoryMerges(),
                'category_merge_available' => (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 22,
            ]);
        }
        if ($path === '/admin/experience') {
            if ($post) {
                $this->ledger->setExperience($actor, $this->text($input, 'experience_mode'), $this->text($input, 'foreign_currency_enabled') === '1');
                return $this->redirect($response, '/admin/experience');
            }
            return $this->view($response, 'experience');
        }
        if ($path === '/admin/about') {
            return $this->view($response, 'about');
        }
        if ($path === '/admin/modules') {
            if ($post) {
                if (array_key_exists('corrections_enabled', $input)) {
                    $enabled = $this->text($input, 'corrections_enabled');
                    if (!in_array($enabled, ['0', '1'], true)) {
                        throw new AccountingError('Choose whether correction review is enabled.');
                    }
                    $this->ledger->setCorrectionsEnabled($actor, $enabled === '1');
                    return $this->redirect($response, '/admin/modules');
                }
                $enabled = $this->text($input, 'sales_enabled');
                if (!in_array($enabled, ['0', '1'], true)) {
                    throw new AccountingError('Choose whether the Sales module is enabled.');
                }
                $this->ledger->setSalesEnabled($actor, $enabled === '1');
                return $this->redirect($response, '/admin/modules');
            }
            return $this->view($response, 'modules');
        }
        if ($path === '/admin/updates/check' && $post) {
            $this->currentPath = '/admin/updates';
            $this->updateStatus = $this->checkUpdates(true);
            $_SESSION['notice'] = $this->updateStatus['error']
                ? ['type' => 'warning', 'message' => 'Could not check for updates. Please try again.']
                : ['type' => 'success', 'message' => 'Checked for updates.'];
            return $this->view($response, 'updates');
        }
        if ($path === '/admin/updates/install' && $post) {
            if (($this->config->values['updates_enabled'] ?? true) !== true || $this->text($input, 'confirm') !== '1' || !is_resource($this->maintenanceLock)) {
                throw new AccountingError('Update installation is unavailable or has not been confirmed.');
            }
            $tag = $this->text($input, 'tag');
            $status = $this->checkUpdates(true);
            if ($status['error'] || !$status['available'] || $status['installed'] === 'development' || $status['latest'] !== $tag) {
                throw new AccountingError('A newer published release and a known installed version are required. Refresh the update page.');
            }
            try {
                $dsn = $this->config->string('update_restore_dsn');
                $user = $this->config->string('update_restore_user');
                $password = $this->config->string('update_restore_password');
                if ($dsn === '' || $user === '') {
                    throw new \RuntimeException('Configure a separate empty restore-test database before updating.');
                }
                $token = $this->config->values['github_token'] ?? '';
                if (!is_string($token)) {
                    throw new \RuntimeException('GitHub token configuration must be a string.');
                }
                $restore = Database::connect($dsn, $user, $password);
                if (session_status() === PHP_SESSION_ACTIVE && !session_write_close()) {
                    throw new \RuntimeException('Cannot release the session lock.');
                }
                ignore_user_abort(true);
                if (!set_time_limit(0)) {
                    throw new \RuntimeException('Cannot extend the update execution time limit.');
                }
                Updater::downloadAndInstall($this->db, $restore, $this->config->root, $this->config->string('storage'), (string) ($_SERVER['DOCUMENT_ROOT'] ?? ''), $tag, $token, $actor, $this->maintenanceLock);
                return $this->redirect($response, '/admin/updates');
            } catch (\Throwable $e) {
                error_log('Update failed: '.$e);
                $response->getBody()->write($this->translate('update_failed_recovery'));
                return $response->withStatus(503)->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
        }
        if ($path === '/admin/updates') {
            return $this->view($response, 'updates');
        }
        if ($path === '/home/dismiss' && $post) {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 8) {
                throw new AccountingError('Dashboard preferences need a database update.');
            }
            $this->db->prepare('UPDATE users SET onboarding_dismissed = 1 WHERE id = ?')->execute([$actor]);
            return $this->redirect($response, '/');
        }
        if ($path === '/') {
            ['period' => $period, 'start' => $start, 'end' => $end] = $this->dashboardPeriod($query);
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            $allMoneyAccounts = $schema >= 3 ? $this->ledger->moneyAccounts($end) : [];
            $moneyAccounts = array_values(array_filter($allMoneyAccounts, static fn (array $account): bool => (bool) $account['active']));
            $activeIds = array_map('intval', array_column($moneyAccounts, 'id'));
            $allFunds = $schema >= 5 ? $this->reports->fundBalances($end) : [];
            $funds = array_values(array_filter($allFunds, static fn (array $fund): bool => $fund['active'] && ($schema < 8 || ($fund['account_id'] !== null && in_array($fund['account_id'], $activeIds, true)))));
            $cash = BigDecimal::zero();
            foreach ($moneyAccounts as $account) {
                $cash = $cash->plus($account['balance']);
            }
            $summary = $this->reports->financial($start, $end);
            $startDate = new \DateTimeImmutable($start);
            $days = (int) $startDate->diff(new \DateTimeImmutable($end))->format('%a') + 1;
            $previousStart = $startDate->modify('-'.$days.' days')->format('Y-m-d');
            $incomeChange = $expenseChange = null;
            if ($previousStart >= '1000-01-01') {
                $previous = $this->reports->financial($previousStart, $startDate->modify('-1 day')->format('Y-m-d'));
                $incomeChange = (string) BigDecimal::of($summary['income'])->minus($previous['income']);
                $expenseChange = (string) BigDecimal::of($summary['expenses'])->minus($previous['expenses']);
            }
            $summary['cash'] = (string) $cash;
            $summary['net_assets'] = (string) BigDecimal::of($summary['assets'])->minus($summary['liabilities']);
            $general = BigDecimal::zero();
            $positiveFunds = BigDecimal::zero();
            $negativeFunds = [];
            foreach ($funds as $fund) {
                if ($fund['is_default']) {
                    $general = $general->plus($fund['balance']);
                }
                if (BigDecimal::of($fund['balance'])->isNegative()) {
                    $negativeFunds[] = $fund;
                } else {
                    $positiveFunds = $positiveFunds->plus($fund['balance']);
                }
            }
            $categories = array_values(array_filter($summary['accounts'], static fn (array $account): bool => $account['category'] === 'expense' && BigDecimal::of($account['movement'])->isPositive()));
            usort($categories, static fn (array $a, array $b): int => BigDecimal::of($b['movement'])->compareTo($a['movement']));
            $categoryTotal = BigDecimal::zero();
            foreach ($categories as $category) {
                $categoryTotal = $categoryTotal->plus($category['movement']);
            }
            $recent = $this->recentActivity($schema, 6, false, 0, $start, $end);
            $missingReceipt = null;
            if ($schema >= 9) {
                $receiptService = new ExpenseReceipts($this->db);
                $notReversed = $this->db->prepare("SELECT 1 FROM journals j WHERE j.id = ? AND j.kind <> 'reversal' AND NOT EXISTS (SELECT 1 FROM journals r WHERE r.reversal_of = j.id AND r.status = 'posted')");
                foreach ($recent as &$activity) {
                    $activity['has_receipt'] = false;
                    if ($activity['activity_type'] !== 'journal') {
                        continue;
                    }
                    $activity['has_receipt'] = $receiptService->forJournal((int) $activity['id']) !== [];
                    if ($missingReceipt === null && ($activity['kind'] ?? '') === 'money_out' && !$activity['has_receipt'] && $receiptService->isAttachable((int) $activity['id'])) {
                        $notReversed->execute([$activity['id']]);
                        if ($notReversed->fetchColumn()) {
                            $missingReceipt = (int) $activity['id'];
                        }
                    }
                }
                unset($activity);
            }
            $hasAccounts = $schema >= 3 && (int) $this->db->query('SELECT COUNT(*) FROM money_accounts')->fetchColumn() !== 0;
            $hasActivity = (int) $this->db->query("SELECT COUNT(*) FROM journals WHERE status = 'posted'")->fetchColumn() !== 0;
            if (!$hasActivity && $schema >= 7) {
                $hasActivity = (int) $this->db->query('SELECT COUNT(*) FROM fund_transfers')->fetchColumn() !== 0;
            }
            $showOnboarding = false;
            if ($schema >= 8 && (!$hasAccounts || !$hasActivity)) {
                $dismissed = $this->db->prepare('SELECT onboarding_dismissed FROM users WHERE id = ?');
                $dismissed->execute([$actor]);
                $showOnboarding = !(bool) $dismissed->fetchColumn();
            }
            $dashboardAvailable = $schema >= 15 && in_array($this->user['role'], ['admin', 'accountant', 'reader'], true);
            $preferencesInvalid = false;
            $widgets = $this->dashboardDefaults($this->user['role']);
            if ($dashboardAvailable) {
                try {
                    $widgets = (new DashboardPreferences($this->db))->load($actor) ?? $widgets;
                } catch (\UnexpectedValueException $e) {
                    $preferencesInvalid = true;
                }
            }
            $designated = BigDecimal::zero();
            foreach ($funds as $fund) {
                if (!$fund['is_default']) {
                    $designated = $designated->plus($fund['balance']);
                }
            }
            $metrics = [
                'cash_balance' => (string) $cash,
                'general_fund_available' => $schema >= 5 ? (string) $general : null,
                'designated_funds_total' => $schema >= 5 ? (string) $designated : null,
                'period_income' => $summary['income'], 'period_expenses' => $summary['expenses'],
                'net_change' => $summary['profit'], 'bank_fund_sync' => null,
            ];
            $dashboardData = new DashboardData($this->db, $schema);
            foreach ($widgets as &$widget) {
                $filters = $widget['filters'];
                if ($widget['type'] === 'snapshot' && in_array('bank_fund_sync', $filters['metric_keys'], true) && $schema >= 5) {
                    $metrics['bank_fund_sync'] = $this->reports->funds($start, $end)['difference'];
                } elseif ($widget['type'] === 'spotlight') {
                    $items = isset($filters['account_id']) ? $allMoneyAccounts : $allFunds;
                    $id = $filters['account_id'] ?? $filters['fund_id'];
                    $matches = array_values(array_filter($items, static fn (array $item): bool => (int) $item['id'] === $id));
                    $widget['item'] = $matches[0] ?? null;
                    if ($widget['item'] !== null) {
                        $widget['flows'] = $dashboardData->cashFlows($start, $end, $filters['account_id'] ?? null, $filters['fund_id'] ?? null);
                    }
                } elseif ($widget['type'] === 'categories') {
                    $widget['categories'] = [];
                    $widget['total'] = '0';
                    $widget['unassigned'] = 0;
                    $widget['target'] = null;
                    $categoryRows = $summary['accounts'];
                    if (isset($filters['fund_id'])) {
                        $matches = array_values(array_filter($allFunds, static fn (array $fund): bool => (int) $fund['id'] === $filters['fund_id']));
                        $widget['target'] = $matches[0] ?? null;
                        if ($widget['target'] !== null) {
                            $report = $this->reports->categoryStatement($start, $end, $filters['fund_id']);
                            $categoryRows = $report['rows'];
                            $widget['unassigned'] = $report['unassigned'];
                        } else {
                            $categoryRows = [];
                        }
                    }
                    $total = BigDecimal::zero();
                    foreach ($categoryRows as $account) {
                        if ($account['category'] !== $filters['direction']) {
                            continue;
                        }
                        $movement = isset($filters['fund_id'])
                            ? BigDecimal::of($account['amount'])
                            : BigDecimal::of($account['movement']);
                        if (!isset($filters['fund_id']) && $filters['direction'] === 'income') {
                            $movement = $movement->negated();
                        }
                        if ($movement->isPositive()) {
                            $account['movement'] = (string) $movement;
                            $widget['categories'][] = $account;
                            $total = $total->plus($movement);
                        }
                    }
                    usort($widget['categories'], static fn (array $a, array $b): int => BigDecimal::of($b['movement'])->compareTo($a['movement']));
                    $widget['categories'] = array_slice($widget['categories'], 0, 5);
                    $widget['total'] = (string) $total;
                } elseif ($widget['type'] === 'recent_activity') {
                    $widget['target'] = null;
                    if (isset($filters['account_id']) || isset($filters['fund_id'])) {
                        $items = isset($filters['account_id']) ? $allMoneyAccounts : $allFunds;
                        $id = $filters['account_id'] ?? $filters['fund_id'];
                        $matches = array_values(array_filter($items, static fn (array $item): bool => (int) $item['id'] === $id));
                        $widget['target'] = $matches[0] ?? null;
                    }
                    $widget['journals'] = $this->recentActivity($schema, $filters['limit'] ?? 6, false, 0, $start, $end, $filters['account_id'] ?? null, $filters['fund_id'] ?? null);
                    if ($schema >= 9) {
                        $receiptService = new ExpenseReceipts($this->db);
                        foreach ($widget['journals'] as &$entry) {
                            $entry['has_receipt'] = $entry['activity_type'] === 'journal' && $receiptService->forJournal((int) $entry['id']) !== [];
                        }
                        unset($entry);
                    }
                } elseif ($widget['type'] === 'upcoming') {
                    $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'])))->format('Y-m-d');
                    $upcomingEnd = DashboardData::upcomingPeriodEnd($period, $start, $end);
                    $widget['upcoming'] = $dashboardData->upcoming($start, $upcomingEnd, $today, $schema >= 2 && $this->ledger->salesEnabled());
                } elseif ($widget['type'] === 'attention') {
                    $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'])))->format('Y-m-d');
                    $widget['missing_receipts'] = $dashboardData->missingReceipts($start, $end);
                    $widget['past_due_dates'] = $dashboardData->pastDueDates($start, $end, $today, $schema >= 2 && $this->ledger->salesEnabled());
                }
            }
            unset($widget);
            return $this->view($response, 'home', [
                'journals' => $recent, 'summary' => $summary, 'summary_start' => $start, 'summary_end' => $end, 'period' => $period, 'show_onboarding' => $showOnboarding,
                'dashboard_accounts' => $moneyAccounts, 'dashboard_funds' => $funds, 'general_cash' => (string) $general,
                'negative_funds' => $negativeFunds, 'expense_categories' => array_slice($categories, 0, 5),
                'positive_funds_total' => (string) $positiveFunds, 'expense_category_total' => (string) $categoryTotal,
                'missing_receipt' => $missingReceipt, 'funds_available' => $schema >= 5,
                'income_change' => $incomeChange, 'expense_change' => $expenseChange,
                'widgets' => $widgets, 'metrics' => $metrics, 'dashboard_available' => $dashboardAvailable,
                'preferences_invalid' => $preferencesInvalid, 'all_dashboard_accounts' => $allMoneyAccounts, 'all_dashboard_funds' => $allFunds,
            ]);
        }
        if ($path === '/activity') {
            $rawPage = $this->text($query, 'page') ?: '1';
            if (!preg_match('/^[1-9]\d{0,6}$/D', $rawPage)) {
                throw new AccountingError('Choose a valid activity page.');
            }
            $page = (int) $rawPage;
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            $accountId = $this->text($query, 'account') === '' ? null : $this->id($query, 'account');
            $fundId = $this->text($query, 'fund') === '' ? null : $this->id($query, 'fund');
            $search = trim($this->text($query, 'search'));
            $receiptStatus = $this->text($query, 'receipt');
            if (!in_array($receiptStatus, ['', 'with', 'missing'], true) || mb_strlen($search) > 160 || ($accountId !== null && $schema < 3) || ($fundId !== null && $schema < 5)) {
                throw new AccountingError('Choose valid activity filters.');
            }
            $moneyAccounts = $schema >= 3 ? $this->ledger->moneyAccounts() : [];
            $funds = $schema >= 5 ? $this->reports->fundBalances('9999-12-31') : [];
            if (($accountId !== null && !in_array($accountId, array_map('intval', array_column($moneyAccounts, 'id')), true))
                || ($fundId !== null && !in_array($fundId, array_column($funds, 'id'), true))) {
                throw new AccountingError('Choose a valid account and fund.');
            }
            $defaultDate = $this->latestActivityDate($schema, null, $accountId, $fundId, $search, $receiptStatus) ?? (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'])))->format('Y-m-d');
            $defaultMonth = substr($defaultDate, 0, 7);
            $range = $this->activityPeriod($query, $defaultDate);
            ['period' => $period, 'month' => $month, 'year' => $year, 'start' => $start, 'end' => $end, 'params' => $periodParams] = $range;
            $full = ($this->company['experience_mode'] ?? 'simple') === 'full';
            $showRunning = $full && ($accountId !== null || $fundId !== null);
            $filters = array_filter(['account' => $accountId, 'fund' => $fundId, 'receipt' => $receiptStatus, 'search' => $search], static fn ($value): bool => $value !== null && $value !== '');
            if ($this->text($query, 'export') === 'csv') {
                $rows = [array_merge([$this->translate('date'), $this->translate('account_fund'), $this->translate('description'), $this->translate('import_type'), $this->translate('amount')], $full ? [$this->translate('activity_category_code')] : [], $showRunning ? [$this->translate('activity_running_balance')] : [])];
                $offset = 0;
                do {
                    $batch = $this->recentActivity($schema, 500, false, $offset, $start, $end, $accountId, $fundId, $search, $receiptStatus);
                    $batch = $this->activityPageDetails($batch, $schema, $start, $end, $accountId, $fundId, $full);
                    foreach ($batch as $item) {
                        $kind = $item['activity_type'] === 'fund_transfer' ? 'transfer' : ($item['kind'] ?? 'journal');
                        $row = [$item['entry_date'], implode(' / ', array_filter([$item['account'], $item['fund']])), $item['description'], $this->translate($kind === 'journal' ? 'manual_journal_entry' : $kind), $item['amount'] ?? ''];
                        if ($full) {
                            $row[] = $item['category_codes'];
                        }
                        if ($showRunning) {
                            $row[] = $item['running_balance'] ?? '';
                        }
                        $rows[] = $row;
                    }
                    $offset += count($batch);
                } while (count($batch) === 500);
                $response->getBody()->write(Reports::csv($rows));
                return $response->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', 'attachment; filename="activity.csv"');
            }
            $items = $this->recentActivity($schema, 51, false, ($page - 1) * 50, $start, $end, $accountId, $fundId, $search, $receiptStatus);
            $next = count($items) > 50;
            if ($next) {
                array_pop($items);
            }
            $items = $this->activityPageDetails($items, $schema, $start, $end, $accountId, $fundId, $full);
            $older = $next || $period !== 'month' ? null : $this->latestActivityDate($schema, $start, $accountId, $fundId, $search, $receiptStatus);
            $activityUrl = fn (string $targetMonth, int $targetPage = 1): string => $this->url('/activity?'.http_build_query(['month' => $targetMonth] + ($targetPage > 1 ? ['page' => $targetPage] : []) + $filters, '', '&', PHP_QUERY_RFC3986));
            $pageUrl = fn (int $targetPage): string => $this->url('/activity?'.http_build_query($periodParams + ($targetPage > 1 ? ['page' => $targetPage] : []) + $filters, '', '&', PHP_QUERY_RFC3986));
            $previousPeriod = $nextPeriod = null;
            if ($period === 'month') {
                $previousPeriod = $month === '1000-01' ? null : $activityUrl((new \DateTimeImmutable($start))->modify('-1 month')->format('Y-m'));
                $nextPeriod = $month === '9999-12' ? null : $activityUrl((new \DateTimeImmutable($start))->modify('+1 month')->format('Y-m'));
            } elseif ($period === 'calendar' || $period === 'fiscal') {
                $yearUrl = fn (int $targetYear): string => $this->url('/activity?'.http_build_query(['period' => $period, 'year' => $targetYear] + $filters, '', '&', PHP_QUERY_RFC3986));
                $previousPeriod = $year > 1000 ? $yearUrl($year - 1) : null;
                $nextPeriod = $year < 9999 ? $yearUrl($year + 1) : null;
            }
            return $this->view($response, 'activity', [
                'activities' => $items, 'page' => $page, 'month' => $month, 'money_accounts' => $moneyAccounts, 'funds' => $funds,
                'period' => $period, 'period_year' => $year, 'period_start' => $start, 'period_end' => $end,
                'selected_account' => $accountId, 'selected_fund' => $fundId, 'search' => $search, 'receipt_status' => $receiptStatus,
                'show_running' => $showRunning, 'filters_active' => $filters !== [] || $period !== 'month' || $month !== $defaultMonth,
                'export_url' => $this->url('/activity?'.http_build_query($periodParams + ['export' => 'csv'] + $filters, '', '&', PHP_QUERY_RFC3986)),
                'summary' => $this->activitySummary($schema, $start, $end, $accountId, $fundId, $search, $receiptStatus),
                'previous_period_url' => $previousPeriod, 'next_period_url' => $nextPeriod,
                'previous_page_url' => $page > 1 ? $pageUrl($page - 1) : null,
                'next_page_url' => $next ? $pageUrl($page + 1) : ($older === null ? null : $activityUrl(substr($older, 0, 7))),
                'next_is_page' => $next,
            ]);
        }
        if ($path === '/money/import') {
            return $this->spreadsheetImport($request, $response, $input, $actor);
        }
        if ($path === '/money/bulk') {
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($schema < 8) {
                throw new AccountingError('Bulk entry needs a database update.');
            }
            if ($post) {
                try {
                    $entries = json_decode($this->text($input, 'entries'), true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException $e) {
                    throw new AccountingError('The rows could not be read.', 0, $e);
                }
                if (!is_array($entries) || !array_is_list($entries) || count($entries) < 1 || count($entries) > 100) {
                    throw new AccountingError('Enter between 1 and 100 transactions.');
                }
                $rows = [];
                foreach ($entries as $index => $entry) {
                    if (!is_array($entry)) {
                        throw new AccountingError('Row '.($index + 1).' is invalid.');
                    }
                    try {
                        $date = $this->dateFormat->parse($this->text($entry, 'date'), 'date');
                    } catch (AccountingError $e) {
                        throw new AccountingError('Row '.($index + 1).': '.$e->getMessage(), 0, $e, 'bulk-'.$index.'-date');
                    }
                    try {
                        $amount = $this->locale->parse($this->text($entry, 'amount'));
                        Amounts::money($amount, $this->company['base_currency']);
                    } catch (AccountingError $e) {
                        throw new AccountingError('Row '.($index + 1).': '.$e->getMessage(), 0, $e, 'bulk-'.$index.'-amount');
                    }
                    $ids = [];
                    foreach (['account' => 'account', 'fund' => 'fund', 'other' => 'category'] as $field => $label) {
                        try {
                            $ids[$field] = $this->id($entry, $field);
                        } catch (AccountingError $e) {
                            throw new AccountingError('Row '.($index + 1).': Choose a valid '.$label.'.', 0, $e, 'bulk-'.$index.'-'.$field);
                        }
                    }
                    $rows[] = ['kind' => $this->text($entry, 'kind'), 'date' => $date, 'account' => $ids['account'], 'fund' => $ids['fund'], 'other' => $ids['other'], 'amount' => $amount, 'description' => $this->text($entry, 'description')];
                }
                $this->ledger->recordMoneyBatch($actor, $rows, $this->text($input, 'request_key'));
                return $this->redirect($response, '/money/bulk');
            }
            $moneyAccounts = array_values(array_filter($this->ledger->moneyAccounts(), static fn (array $account): bool => (bool) $account['active']));
            $activeIds = array_map('intval', array_column($moneyAccounts, 'id'));
            $funds = array_values(array_filter($this->reports->fundBalances('9999-12-31'), static fn (array $fund): bool => $fund['active'] && $fund['account_id'] !== null && in_array($fund['account_id'], $activeIds, true)));
            return $this->view($response, 'money_bulk', ['money_accounts' => $moneyAccounts, 'funds' => $funds, 'accounts' => $this->ledger->accounts()]);
        }
        if ($path === '/money' || $path === '/admin/money') {
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($schema < 3) {
                return $this->view($response, 'error', ['error' => 'Money accounts need a database update. Ask an administrator to follow the update and backup instructions.'], 503);
            }
            if ($post) {
                $action = $this->text($input, 'action');
                if (in_array($action, ['add_account', 'add_fund', 'rename_account', 'rename_fund', 'assign_fund', 'convert', 'archive_account', 'restore_account', 'archive_fund', 'restore_fund'], true) && $this->user['role'] !== 'admin') {
                    return $this->view($response, 'error', ['error' => 'Administrator permission is required.'], 403);
                }
                if ($action === 'add_account') {
                    $this->ledger->addMoneyAccount($actor, $this->text($input, 'name'), $this->text($input, 'request_key'), $this->text($input, 'account_type') ?: 'other');
                } elseif ($action === 'add_fund') {
                    if ($schema < 5) {
                        throw new AccountingError('Funds need a database update.');
                    }
                    $account = $this->text($input, 'account');
                    $this->ledger->addFund($actor, $this->text($input, 'name'), $this->text($input, 'request_key'), $account === '' ? null : $this->id($input, 'account'));
                } elseif (in_array($action, ['rename_account', 'rename_fund'], true)) {
                    if ($path !== '/admin/money') {
                        throw new AccountingError('Manage accounts and funds in Administration.');
                    }
                    $id = $this->id($input, 'id');
                    if ($action === 'rename_account') {
                        $this->ledger->renameMoneyAccount($actor, $id, $this->text($input, 'name'));
                    } else {
                        $this->ledger->renameFund($actor, $id, $this->text($input, 'name'));
                    }
                } elseif ($action === 'assign_fund') {
                    if ($path !== '/admin/money' || $schema < 8) {
                        throw new AccountingError('Manage fund accounts in Administration.');
                    }
                    $this->ledger->assignFund($actor, $this->id($input, 'id'), $this->id($input, 'account'));
                    $_SESSION['notice'] = ['type' => 'success', 'message' => 'Saved.'];
                } elseif ($action === 'convert') {
                    if ($path !== '/admin/money') {
                        throw new AccountingError('Convert accounts and funds in Administration.');
                    }
                    $destination = $this->text($input, 'destination');
                    $this->ledger->convertMoney($actor, $this->text($input, 'kind'), $this->id($input, 'source'), $destination === '' ? null : $this->id($input, 'destination'), $this->text($input, 'name'), $this->text($input, 'account_type'), $this->text($input, 'date'), $this->text($input, 'request_key'));
                    $_SESSION['notice'] = ['type' => 'success', 'message' => 'Conversion saved.'];
                } elseif (in_array($action, ['archive_account', 'restore_account', 'archive_fund', 'restore_fund'], true)) {
                    if ($path !== '/admin/money') {
                        throw new AccountingError('Manage accounts and funds in Administration.');
                    }
                    $id = $this->id($input, 'id');
                    if (str_ends_with($action, '_account')) {
                        $this->ledger->setMoneyAccountActive($actor, $id, $action === 'restore_account');
                    } else {
                        $this->ledger->setFundActive($actor, $id, $action === 'restore_fund');
                    }
                    $_SESSION['notice'] = ['type' => 'success', 'message' => 'Saved.'];
                } else {
                    if ($path === '/admin/money') {
                        throw new AccountingError('Choose an account or fund setup action.');
                    }
                    try {
                        $amount = $this->locale->parse($this->text($input, 'amount'));
                        Amounts::money($amount, $this->company['base_currency']);
                    } catch (AccountingError $e) {
                        throw new AccountingError($e->getMessage(), 0, $e, 'amount');
                    }
                    if ($action === 'fund_transfer') {
                        $this->ledger->transferFunds($actor, $this->id($input, 'from_fund'), $this->id($input, 'to_fund'), $this->text($input, 'date'), $this->text($input, 'description'), $amount, $this->text($input, 'request_key'));
                    } else {
                        $fund = $this->text($input, 'fund');
                        if ($fund !== '' && $schema < 5) {
                            throw new AccountingError('Funds need a database update.');
                        }
                        $toFund = $this->text($input, 'to_fund');
                        $upload = $request->getUploadedFiles()['receipt'] ?? null;
                        $hasReceipt = $upload instanceof UploadedFileInterface && $upload->getError() !== UPLOAD_ERR_NO_FILE;
                        if ($hasReceipt && (!in_array($action, ['in', 'out'], true) || $schema < 9)) {
                            throw new AccountingError('Receipts need a supported income or expense transaction.');
                        }
                        Database::transaction($this->db, function () use ($actor, $action, $input, $amount, $fund, $toFund, $upload, $hasReceipt): void {
                            $key = $this->text($input, 'request_key');
                            $journal = $this->ledger->recordMoney($actor, $action, $this->id($input, 'account'), $this->id($input, 'other'), $this->text($input, 'date'), $this->text($input, 'description'), $amount, $key, $fund !== '' ? $this->id($input, 'fund') : null, $toFund !== '' ? $this->id($input, 'to_fund') : null);
                            if ($hasReceipt) {
                                (new ExpenseReceipts($this->db))->add($actor, $journal, $upload, hash('sha256', 'receipt:'.$key));
                            }
                        });
                    }
                }
                return $this->redirect($response, $path);
            }
            if ($path === '/admin/money') {
                return $this->view($response, 'admin_money', [
                    'fund_report' => $schema >= 5,
                    'money_accounts' => $this->ledger->moneyAccounts(),
                    'funds' => $schema >= 5 ? $this->reports->fundBalances('9999-12-31') : [],
                    'archive_funds_available' => $schema >= 7,
                    'account_funds_available' => $schema >= 8,
                ]);
            }
            $history = $this->recentActivity($schema, 8, true);
            $fundReport = $schema >= 5 ? $this->reports->funds('1000-01-01', '9999-12-31') : null;
            if ($fundReport !== null) {
                $activeAccounts = array_map('intval', array_column(array_filter($this->ledger->moneyAccounts(), static fn (array $account): bool => (bool) $account['active']), 'id'));
                $fundReport['funds'] = array_values(array_filter($fundReport['funds'], static fn (array $fund): bool => $fund['active'] && ($schema < 8 || ($fund['account_id'] !== null && in_array($fund['account_id'], $activeAccounts, true)))));
                $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'])))->format('Y-m-d');
                $currentBalances = array_column($this->reports->fundBalances($today), 'balance', 'id');
                foreach ($fundReport['funds'] as &$fund) {
                    $fund['current_balance'] = $currentBalances[$fund['id']];
                }
                unset($fund);
            }
            $moneyAccounts = array_values(array_filter($this->ledger->moneyAccounts(), static fn (array $account): bool => (bool) $account['active']));
            $today = (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'])))->format('Y-m-d');
            $currentAccountBalances = array_column($this->ledger->moneyAccounts($today), 'balance', 'id');
            foreach ($moneyAccounts as &$moneyAccount) {
                $moneyAccount['current_balance'] = $currentAccountBalances[$moneyAccount['id']];
            }
            unset($moneyAccount);
            return $this->view($response, 'money', ['money_accounts' => $moneyAccounts, 'accounts' => $this->ledger->accounts(), 'history' => $history, 'fund_report' => $fundReport, 'fund_transfers_available' => $schema >= 7, 'account_funds_available' => $schema >= 8]);
        }
        if ($path === '/invoices' || $path === '/invoices/new' || preg_match('#^/invoices/([1-9]\d*)$#D', $path, $matches)) {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 2) {
                return $this->view($response, 'error', ['error' => 'Invoicing requires the version 2 database migration. Use the documented update procedure with a verified backup.'], 503);
            }
            if (!$this->ledger->salesEnabled()) {
                return $this->view($response, 'error', ['error' => 'The Sales module is disabled. An administrator can enable it under Administration > Modules.'], 403);
            }
            if ($path === '/invoices') {
                return $this->view($response, 'invoices', ['invoices' => $this->ledger->invoices()]);
            }
            $id = isset($matches[1]) ? (int) $matches[1] : null;
            if ($post) {
                if ($id !== null && $this->text($input, 'action') === 'issue') {
                    $this->ledger->issueInvoice($actor, $id);
                } else {
                    $rows = $input['lines'] ?? null;
                    if (!is_array($rows)) {
                        throw new AccountingError('Invoice lines are required.');
                    }
                    $lines = [];
                    foreach ($rows as $row) {
                        if (!is_array($row)) {
                            throw new AccountingError('Invalid invoice line.');
                        }
                        if ($this->text($row, 'description') === '' && $this->text($row, 'account') === '' && $this->text($row, 'amount') === '') {
                            continue;
                        }
                        $lines[] = ['account' => $this->id($row, 'account'), 'description' => $this->text($row, 'description'), 'amount' => $this->locale->parse($this->text($row, 'amount'))];
                    }
                    $id = $this->ledger->saveInvoice($actor, $this->text($input, 'number'), $this->text($input, 'customer'), $this->text($input, 'date'), $this->text($input, 'due'), $this->id($input, 'receivable'), $lines, $this->text($input, 'request_key'), $id);
                }
                return $this->redirect($response, '/invoices/'.$id);
            }
            return $this->view($response, 'invoice', ['invoice' => $id !== null ? $this->ledger->invoice($id) : null, 'accounts' => $this->ledger->accounts()]);
        }
        if ($path === '/accounts') {
            if ($post) {
                if ($this->text($input, 'action') === 'edit') {
                    $this->ledger->editAccount($actor, $this->id($input, 'account'), $this->text($input, 'name'), $this->text($input, 'active') === '1');
                } else {
                    $parent = $this->text($input, 'parent');
                    $this->ledger->addAccount($actor, $this->text($input, 'code'), $this->text($input, 'name'), $this->text($input, 'category'), $this->text($input, 'currency') ?: null, $parent !== '' ? $this->id($input, 'parent') : null, $this->text($input, 'group') === '1');
                }
                return $this->redirect($response, '/accounts');
            }
            $accounts = $this->ledger->accounts();
            $positions = [];
            foreach ($accounts as $account) {
                if ($account['currency'] !== null) {
                    $positions[$account['id']] = $this->ledger->position($account['id']);
                }
            }
            return $this->view($response, 'accounts', ['accounts' => $accounts, 'positions' => $positions]);
        }
        if (preg_match('#^/transactions/(journal|fund_transfer)/([1-9]\d*)$#D', $path, $transactionMatch)) {
            $type = $transactionMatch[1];
            $id = (int) $transactionMatch[2];
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            $details = $this->transactionDetails($type, $id, $schema);
            $receipts = new ExpenseReceipts($this->db);
            $receiptAvailable = $type === 'journal' && $schema >= 9 && $receipts->isAttachable($id);
            $scoped = in_array($this->user['role'], ['fund_lead', 'board_viewer'], true);
            $canAddReceipt = $receiptAvailable && (
                in_array($this->user['role'], ['admin', 'accountant'], true)
                || ($this->user['role'] === 'fund_lead' && (new ScopedFundAccess($this->db))->canCreateExpenseOnJournal($actor, $id))
            );
            $canEdit = false;
            $editReason = '';
            if ($type === 'journal' && $details['can_undo'] && in_array($this->user['role'], ['admin', 'accountant'], true)) {
                if ($schema < 13 || !(bool) ($this->company['corrections_enabled'] ?? false)) {
                    $editReason = $this->translate('transaction_edit_enable_review');
                } else {
                    try {
                        $this->ledger->correctionTarget($type, $id);
                        $canEdit = true;
                    } catch (AccountingError $error) {
                        $editReason = $this->translateError($error->getMessage());
                    }
                }
            }
            if ($post) {
                if ($type !== 'journal') {
                    throw new AccountingError('This action is not available for a fund transfer.');
                }
                $action = $this->text($input, 'action');
                if ($action === 'add_receipt' && $receiptAvailable) {
                    $upload = $request->getUploadedFiles()['receipt'] ?? null;
                    if (!$upload instanceof UploadedFileInterface) {
                        throw new AccountingError('Choose a JPEG, PNG, or PDF receipt.');
                    }
                    $receipts->add($actor, $id, $upload, $this->text($input, 'request_key'));
                } elseif ($action === 'remove_receipt' && $receiptAvailable) {
                    $receipts->remove($actor, $id, $this->id($input, 'receipt_id'));
                } elseif ($action === 'reverse') {
                    $this->ledger->reverse($actor, $id, $this->text($input, 'date'), $this->text($input, 'request_key'));
                } else {
                    throw new AccountingError('Choose an available transaction action.');
                }
                if ($request->getHeaderLine('X-OpenAccounts-Fetch') !== '1') {
                    return $this->redirect($response, '/transactions/journal/'.$id);
                }
                $response->getBody()->write(json_encode(['message' => $this->translate($action === 'reverse' ? 'transaction_undone' : 'receipt_updated')], JSON_THROW_ON_ERROR));
                return $response->withHeader('Content-Type', 'application/json; charset=utf-8');
            }
            return $this->view($response, $request->getHeaderLine('X-OpenAccounts-Fetch') === '1' ? 'transaction_detail' : 'transaction_page', [
                'transaction' => $details, 'transaction_type' => $type, 'transaction_id' => $id,
                'receipt_available' => $receiptAvailable, 'can_add_receipt' => $canAddReceipt,
                'receipts' => $receiptAvailable ? ($scoped ? $receipts->forJournalOnly($id) : $receipts->forJournal($id)) : [],
                'receipt_removal_available' => $schema >= 11, 'can_edit_transaction' => $canEdit, 'transaction_edit_reason' => $editReason,
            ]);
        }
        if ($path === '/corrections' || preg_match('#^/corrections/([1-9]\d*)$#D', $path, $correctionMatch)
            || preg_match('#^/corrections/new/(journal|fund_transfer)/([1-9]\d*)$#D', $path, $newCorrection)) {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 10) {
                throw new AccountingError('Corrections need a database update.');
            }
            if (isset($newCorrection[1], $newCorrection[2])) {
                if (!(bool) ($this->company['corrections_enabled'] ?? false)) {
                    throw new AccountingError('Correction requests are disabled in Administration.');
                }
                $type = $newCorrection[1];
                $target = (int) $newCorrection[2];
                $original = $this->ledger->correctionTarget($type, $target);
                if ($post) {
                    $proposal = ['date' => $this->text($input, 'date'), 'description' => $this->text($input, 'description')];
                    $amount = $this->locale->parse($this->text($input, 'amount'));
                    if ($type === 'journal') {
                        $rows = $input['lines'] ?? null;
                        if (!is_array($rows) || count($rows) !== count($original['lines'])) {
                            throw new AccountingError('Choose an account for each journal line.');
                        }
                        $proposal['lines'] = [];
                        foreach ($original['lines'] as $index => $line) {
                            $row = $rows[$index] ?? null;
                            if (!is_array($row)) {
                                throw new AccountingError('Choose an account for each journal line.');
                            }
                            $corrected = ['account' => $this->id($row, 'account'), 'side' => $line['side'], 'currency' => $this->company['base_currency'], 'amount' => $amount, 'rate' => '1'];
                            if ($line['is_money']) {
                                $corrected['fund'] = $this->id($row, 'fund');
                            }
                            $proposal['lines'][] = $corrected;
                        }
                    } else {
                        $proposal += ['from' => $this->id($input, 'from'), 'to' => $this->id($input, 'to'), 'amount' => $amount];
                    }
                    $id = $this->ledger->requestCorrection($actor, $type, $target, $proposal, $this->text($input, 'reason'), $this->text($input, 'request_key'));
                    return $this->redirect($response, '/corrections/'.$id);
                }
                return $this->view($response, 'correction_form', ['type' => $type, 'target' => $target, 'original' => $original, 'accounts' => $this->ledger->accounts(), 'money_account_ids' => array_column($this->ledger->moneyAccounts(), 'id'), 'funds' => $this->reports->fundBalances('9999-12-31')]);
            }
            if (isset($correctionMatch[1])) {
                $id = (int) $correctionMatch[1];
                if ($post) {
                    $action = $this->text($input, 'action');
                    if (!in_array($action, ['approve', 'reject'], true)) {
                        throw new AccountingError('Choose whether to approve or reject the correction.');
                    }
                    $this->ledger->reviewCorrection($actor, $id, $action === 'approve');
                    return $this->redirect($response, '/corrections/'.$id);
                }
                $statement = $this->db->prepare('SELECT c.*, requester.name AS requester, reviewer.name AS reviewer FROM correction_requests c JOIN users requester ON requester.id = c.requested_by LEFT JOIN users reviewer ON reviewer.id = c.reviewed_by WHERE c.id = ?');
                $statement->execute([$id]);
                $correction = $statement->fetch();
                if (!$correction) {
                    throw new AccountingError('The correction request was not found.');
                }
                $correction['proposal'] = json_decode($correction['proposal'], true, 32, JSON_THROW_ON_ERROR);
                if ($correction['target_type'] === 'journal') {
                    $original = $this->ledger->journal((int) $correction['target_id']);
                    $allocations = $this->db->prepare('SELECT account_id, fund_id FROM journal_account_funds WHERE journal_id = ?');
                    $allocations->execute([$correction['target_id']]);
                    $original['funds'] = $allocations->fetchAll(PDO::FETCH_KEY_PAIR);
                } else {
                    $originalQuery = $this->db->prepare('SELECT * FROM fund_transfers WHERE id = ?');
                    $originalQuery->execute([$correction['target_id']]);
                    $original = $originalQuery->fetch();
                    if (!$original) {
                        throw new \RuntimeException('The original transfer is missing.');
                    }
                }
                return $this->view($response, 'correction_review', ['correction' => $correction, 'original' => $original, 'accounts' => $this->ledger->accounts(), 'funds' => $this->reports->fundBalances('9999-12-31')]);
            }
            if ($post) {
                throw new AccountingError('Choose a correction to review.');
            }
            $corrections = $this->db->query('SELECT c.id, c.status, c.reason, c.created_at, requester.name AS requester FROM correction_requests c JOIN users requester ON requester.id = c.requested_by ORDER BY (c.status = \'pending\') DESC, c.id DESC LIMIT 200')->fetchAll();
            return $this->view($response, 'corrections', ['corrections' => $corrections]);
        }
        if ($path === '/journals/new' || preg_match('#^/journals/([1-9]\d*)$#D', $path, $matches)) {
            $id = isset($matches[1]) ? (int) $matches[1] : null;
            if ($post) {
                $action = $this->text($input, 'action');
                if ($id !== null && $action === 'add_receipt') {
                    if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 9) {
                        throw new AccountingError('Receipt images need a database update.');
                    }
                    $upload = $request->getUploadedFiles()['receipt'] ?? null;
                    if (!$upload instanceof UploadedFileInterface) {
                        throw new AccountingError('Choose a JPEG or PNG receipt image.');
                    }
                    (new ExpenseReceipts($this->db))->add($actor, $id, $upload, $this->text($input, 'request_key'));
                } elseif ($id !== null && $action === 'post') {
                    $this->ledger->post($actor, $id);
                } elseif ($id !== null && $action === 'reverse') {
                    $id = $this->ledger->reverse($actor, $id, $this->text($input, 'date'), $this->text($input, 'request_key'));
                } else {
                    if ($action !== 'save_post') {
                        throw new AccountingError('Complete and post the entry to save it.');
                    }
                    $rows = $input['lines'] ?? null;
                    if (!is_array($rows)) {
                        throw new AccountingError('Journal lines are required.');
                    }
                    $lines = [];
                    foreach ($rows as $row) {
                        if (!is_array($row)) {
                            throw new AccountingError('Invalid journal line.');
                        }
                        if ($this->text($row, 'amount') === '' && $this->text($row, 'account') === '') {
                            continue;
                        }
                        $lines[] = ['account' => $this->id($row, 'account'), 'side' => $this->text($row, 'side'), 'currency' => $this->text($row, 'currency'), 'amount' => $this->locale->parse($this->text($row, 'amount')), 'rate' => $this->locale->parse($this->text($row, 'rate'))];
                    }
                    $id = $this->ledger->draft($actor, $this->text($input, 'date'), $this->text($input, 'description'), $lines, $this->text($input, 'request_key'), $id, true);
                }
                return $this->redirect($response, '/journals/'.$id);
            }
            $receiptService = new ExpenseReceipts($this->db);
            $receiptAvailable = $id !== null && (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 9 && $receiptService->isAttachable($id);
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            return $this->view($response, 'journal', ['journal' => $id !== null ? $this->ledger->journal($id) : null, 'accounts' => $this->ledger->accounts(), 'base_fraction_digits' => Amounts::currency($this->company['base_currency'])->getDefaultFractionDigits(), 'corrections_available' => $schema >= 10, 'receipt_available' => $receiptAvailable, 'receipts' => $receiptAvailable ? $receiptService->forJournal($id) : []]);
        }
        if ($path === '/fx') {
            $preview = null;
            if ($post) {
                $kind = $this->text($input, 'kind');
                $account = $this->id($input, 'account');
                $counter = $this->id($input, 'counter');
                $gain = $this->id($input, 'gain');
                $loss = $this->id($input, 'loss');
                $rate = $this->locale->parse($this->text($input, 'rate'));
                $quantity = $this->locale->parse($this->text($input, 'quantity') ?: '0');
                if ($this->text($input, 'action') === 'post') {
                    $id = $this->ledger->fx($actor, $this->text($input, 'date'), $kind, $account, $counter, $gain, $loss, $rate, $quantity, $this->text($input, 'fingerprint'), $this->text($input, 'request_key'));
                    return $this->redirect($response, '/journals/'.$id);
                }
                $preview = $this->ledger->previewFx($kind, $account, $counter, $gain, $loss, $rate, $quantity);
            }
            return $this->view($response, 'fx', ['accounts' => $this->ledger->accounts(), 'preview' => $preview, 'input' => $input]);
        }
        if ($path === '/rates') {
            if ($post) {
                $this->ledger->saveRate($actor, $this->text($input, 'currency'), $this->text($input, 'date'), $this->locale->parse($this->text($input, 'rate')));
                return $this->redirect($response, '/rates');
            }
            return $this->view($response, 'rates', ['rates' => $this->db->query('SELECT * FROM exchange_rates ORDER BY rate_date DESC, currency LIMIT 500')->fetchAll()]);
        }
        if ($path === '/periods') {
            if ($post) {
                $this->ledger->period($actor, $this->text($input, 'start'), $this->text($input, 'end'), $this->text($input, 'locked') === '1');
                return $this->redirect($response, '/periods');
            }
            return $this->view($response, 'periods', ['periods' => $this->db->query('SELECT * FROM periods ORDER BY start_date DESC')->fetchAll()]);
        }
        if ($path === '/settings') {
            if ($post) {
                $settings = [];
                foreach (['name', 'base_currency', 'locale', 'timezone', 'fiscal_start'] as $key) {
                    $settings[$key] = $this->text($input, $key);
                }
                foreach (['date_format', 'time_format'] as $key) {
                    if (array_key_exists($key, $input)) {
                        $settings[$key] = $this->text($input, $key);
                    }
                }
                $this->ledger->settings($actor, $settings);
                return $this->redirect($response, '/settings');
            }
            return $this->view($response, 'settings');
        }
        if ($path === '/users') {
            if ($post) {
                $action = $this->text($input, 'action');
                if ($action === 'change_role') {
                    $this->ledger->changeUserRole($actor, $this->id($input, 'id'), $this->text($input, 'role'));
                } elseif ($action === 'stage_funds') {
                    if (array_diff(array_keys($input), ['csrf', 'action', 'id', 'funds', 'expense_funds', 'complete']) !== [] || $this->text($input, 'complete') !== '1') {
                        throw new AccountingError('Invalid fund assignments.');
                    }
                    (new FundAssignments($this->db))->replace(
                        $actor,
                        $this->id($input, 'id'),
                        FundAssignments::parse($input['funds'] ?? []),
                        FundAssignments::parse($input['expense_funds'] ?? []),
                    );
                } elseif ($action === '' || $action === 'add') {
                    $this->ledger->addUser($actor, $this->text($input, 'name'), $this->text($input, 'email'), $this->text($input, 'password'), $this->text($input, 'role'));
                } else {
                    throw new AccountingError('Choose a user action.');
                }
                return $this->redirect($response, '/users');
            }
            $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            $fundAssignments = [];
            $fundExpenseAssignments = [];
            $assignmentFunds = [];
            if ($version >= 16) {
                $assignmentFunds = $this->db->query('SELECT f.id, f.name, a.name AS account FROM funds f JOIN accounts a ON a.id = f.account_id WHERE f.is_default = 0 AND f.active = 1 ORDER BY a.name, f.name, f.id')->fetchAll();
                foreach ($this->db->query('SELECT user_id, fund_id, can_create_expense FROM user_fund_access')->fetchAll() as $assignment) {
                    $fundAssignments[(int) $assignment['user_id']][] = (int) $assignment['fund_id'];
                    if ((bool) $assignment['can_create_expense']) {
                        $fundExpenseAssignments[(int) $assignment['user_id']][] = (int) $assignment['fund_id'];
                    }
                }
            }
            return $this->view($response, 'users', [
                'users' => $this->db->query('SELECT id, name, email, role FROM users ORDER BY id')->fetchAll(),
                'data_entry_available' => $version >= 17,
                'scoped_roles_available' => $version >= 21,
                'fund_assignments_available' => $version >= 16,
                'assignment_funds' => $assignmentFunds,
                'fund_assignments' => $fundAssignments,
                'fund_expense_assignments' => $fundExpenseAssignments,
            ]);
        }
        if ($path === '/audit') {
            return $this->view($response, 'audit', ['events' => $this->db->query("SELECT e.*, u.name FROM audit_events e JOIN users u ON u.id = e.actor_id WHERE e.action <> 'direct.save' ORDER BY e.id DESC LIMIT 500")->fetchAll()]);
        }
        if ($path === '/reports/cash-flow-classification' && $post) {
            if ($this->user['role'] !== 'admin') {
                return $this->view($response, 'error', ['error' => 'Administrator permission is required.'], 403);
            }
            $start = $this->text($input, 'start');
            $end = $this->text($input, 'end');
            Amounts::date($start);
            Amounts::date($end);
            if ($start > $end) {
                throw new AccountingError('Report end precedes its start.');
            }
            $classification = $this->text($input, 'classification');
            if ($classification === '') {
                throw new AccountingError('Choose a valid cash-flow classification.');
            }
            (new CashFlow($this->db))->classify($actor, $this->id($input, 'account'), $classification === 'unclassified' ? '' : $classification);
            return $this->redirect($response, '/reports?'.http_build_query(['view' => 'cash-flow', 'period' => 'custom', 'start' => $start, 'end' => $end], '', '&', PHP_QUERY_RFC3986));
        }
        if ($path === '/reports/equity-classification' && $post) {
            if ($this->user['role'] !== 'admin') {
                return $this->view($response, 'error', ['error' => 'Administrator permission is required.'], 403);
            }
            $start = $this->text($input, 'start');
            $end = $this->text($input, 'end');
            Amounts::date($start);
            Amounts::date($end);
            if ($start > $end) {
                throw new AccountingError('Report end precedes its start.');
            }
            $classification = $this->text($input, 'classification');
            if ($classification === '') {
                throw new AccountingError('Choose a valid equity classification.');
            }
            (new EquityClassification($this->db))->classify($actor, $this->id($input, 'account'), $classification === 'unclassified' ? '' : $classification);
            return $this->redirect($response, '/reports?'.http_build_query(['view' => 'balance-sheet', 'period' => 'custom', 'start' => $start, 'end' => $end], '', '&', PHP_QUERY_RFC3986));
        }
        if ($path === '/reports') {
            $today = new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone']));
            if (isset($query['_date_format']) && $this->text($query, '_date_format') !== ($this->company['date_format'] ?? 'ymd')) {
                throw new AccountingError('The organization date format changed. Reload the page before entering dates.');
            }
            $period = $this->text($query, 'period') ?: (($this->text($query, 'start') !== '' || $this->text($query, 'end') !== '') ? 'custom' : 'year');
            if (!in_array($period, ['month', 'quarter', 'year', 'custom'], true)) {
                throw new AccountingError('Choose a valid reporting period.');
            }
            $start = match ($period) {
                'month' => $today->format('Y-m-01'),
                'quarter' => $today->format('Y-').sprintf('%02d', 1 + 3 * intdiv((int) $today->format('n') - 1, 3)).'-01',
                'year' => $today->format('Y-01-01'),
                default => $this->text($query, 'start') ?: $this->fiscalStart($today),
            };
            $end = $period === 'custom' ? ($this->text($query, 'end') ?: $today->format('Y-m-d')) : $today->format('Y-m-d');
            $start = $this->dateFormat->parse($start, 'start');
            $end = $this->dateFormat->parse($end, 'end');
            $report = $this->reports->financial($start, $end);
            $account = $this->text($query, 'account');
            $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            $fundReport = $schema >= 5 ? $this->reports->funds($start, $end) : null;
            $fundActivity = $schema >= 5 ? $this->reports->fundActivity($start, $end) : null;
            $view = $this->text($query, 'view');
            $views = ['fund-summary', 'income-expense', 'reconciliation', 'register', 'general-ledger', 'trial-balance', 'balance-sheet', 'cash-flow'];
            if ($view !== '' && !in_array($view, $views, true)) {
                throw new AccountingError('Choose a valid report.');
            }
            $fund = $this->text($query, 'fund');
            $registerTarget = $this->text($query, 'register_target');
            if ($view === 'register' && $registerTarget !== '') {
                if (!preg_match('/^([af]):([1-9][0-9]*)$/D', $registerTarget, $parts)) {
                    throw new AccountingError('Choose a valid account or fund.');
                }
                $account = $parts[1] === 'a' ? $parts[2] : '';
                $fund = $parts[1] === 'f' ? $parts[2] : '';
                $query['account'] = $account;
                $query['fund'] = $fund;
            }
            $accountId = $account === '' ? null : $this->id($query, 'account');
            $fundId = $fund === '' ? null : $this->id($query, 'fund');
            $accounts = $this->ledger->accounts();
            $moneyAccounts = $schema >= 3 ? $this->ledger->moneyAccounts($end) : [];
            $ledger = null;
            $statement = null;
            $register = null;
            $cashFlow = null;
            $cashFlowAccounts = [];
            $equityAccounts = [];
            $equity = null;
            $ledgers = [];
            if ($view === 'income-expense') {
                $statement = $this->reports->categoryStatement($start, $end, $fundId);
                $statement['net'] = (string) BigDecimal::of($statement['income'])->minus($statement['expenses']);
            } elseif ($view === 'register' && ($accountId !== null || $fundId !== null)) {
                $register = $this->reports->register($start, $end, $accountId, $fundId);
            } elseif ($view === 'general-ledger') {
                if ($accountId !== null && !in_array($accountId, array_map('intval', array_column($accounts, 'id')), true)) {
                    throw new AccountingError('Choose a valid account.');
                }
                $mergedCategories = $this->ledger->categoryMerges();
                if ($accountId !== null && isset($mergedCategories[$accountId])) {
                    $accountId = $mergedCategories[$accountId];
                }
                $accounts = array_values(array_filter($accounts, static fn (array $item): bool => !isset($mergedCategories[(int) $item['id']])));
                foreach ($accounts as $item) {
                    if ($accountId === null || (int) $item['id'] === $accountId) {
                        $ledgers[] = ['account' => $item, 'data' => $this->reports->generalLedger($start, $end, (int) $item['id'])];
                    }
                }
            } elseif ($view === '' && $accountId !== null) {
                $ledger = $this->reports->generalLedger($start, $end, $accountId);
            }
            $cash = null;
            $cashOpening = $general = $designated = BigDecimal::zero();
            if ($schema >= 3) {
                $cash = BigDecimal::zero();
                $prior = $start === '1000-01-01' ? null : (new \DateTimeImmutable($start))->modify('-1 day')->format('Y-m-d');
                $openingAccounts = $prior === null ? [] : array_column($this->ledger->moneyAccounts($prior), 'balance', 'id');
                foreach ($this->ledger->moneyAccounts($end) as $moneyAccount) {
                    if ($moneyAccount['active']) {
                        $cash = $cash->plus((string) $moneyAccount['balance']);
                        if ($prior !== null) {
                            $cashOpening = $cashOpening->plus((string) $openingAccounts[$moneyAccount['id']]);
                        }
                    }
                }
            }
            if ($fundActivity !== null) {
                foreach ($fundActivity['funds'] as $fundItem) {
                    if ($fundItem['is_default']) {
                        $general = $general->plus($fundItem['ending']);
                    } else {
                        $designated = $designated->plus($fundItem['ending']);
                    }
                }
            }
            if ($view !== '') {
                $rows = [];
                if ($view === 'fund-summary' && $fundActivity !== null) {
                    $rows[] = ['Fund', 'Account', 'Opening', 'Income', 'Expenses', 'Transfers and adjustments', 'Net change', 'Ending', 'Cash share'];
                    usort($fundActivity['funds'], static fn (array $a, array $b): int => (int) $b['is_default'] <=> (int) $a['is_default']);
                    $fundTotal = BigDecimal::of($fundReport['bank_total']);
                    foreach ($fundActivity['funds'] as $item) {
                        $share = $fundTotal->isZero() ? '' : (string) BigDecimal::of($item['ending'])->multipliedBy('100')->dividedBy($fundTotal, 1, \Brick\Math\RoundingMode::HalfUp).'%';
                        $rows[] = [$item['name'].($item['is_default'] ? ' ('.$this->translate('report_unrestricted').')' : ' ('.$this->translate('report_designated').')'), $item['account'] ?? '', $item['opening'], $item['income'], $item['expenses'], $item['adjustments'], $item['net'], $item['ending'], $share];
                    }
                    $total = $fundActivity['totals'];
                    $rows[] = ['Total', '', $total['opening'], $total['income'], $total['expenses'], $total['adjustments'], $total['net'], $total['ending'], ''];
                } elseif ($view === 'income-expense') {
                    $rows[] = ['Category', 'Code', 'Account', 'Amount'];
                    foreach (['income', 'expense'] as $category) {
                        foreach ($statement['rows'] as $item) {
                            if ($item['category'] === $category) {
                                $rows[] = [$item['category'], $item['code'], $item['name'], $item['amount']];
                            }
                        }
                        $rows[] = [$category === 'income' ? 'Total income' : 'Total expenses', '', '', $statement[$category === 'income' ? 'income' : 'expenses']];
                    }
                    $rows[] = ['Net surplus / deficit', '', '', $statement['net']];
                    if ($fundId !== null) {
                        $rows[] = ['Unattributed journals excluded', '', '', (string) $statement['unassigned']];
                    }
                } elseif ($view === 'reconciliation' && $fundReport !== null) {
                    $rows = [['Cash and bank', 'Balance', 'Allocated funds', 'Balance']];
                    $count = max(count($moneyAccounts), count($fundReport['funds']));
                    for ($i = 0; $i < $count; ++$i) {
                        $rows[] = [$moneyAccounts[$i]['name'] ?? '', (string) ($moneyAccounts[$i]['balance'] ?? ''), $fundReport['funds'][$i]['name'] ?? '', (string) ($fundReport['funds'][$i]['balance'] ?? '')];
                    }
                    $rows[] = ['Total', $fundReport['bank_total'], 'Total', $fundReport['fund_total']];
                    $rows[] = ['Difference', $fundReport['difference'], '', ''];
                } elseif ($view === 'register' && $register !== null) {
                    $rows = [['Date', 'Journal', 'Description', 'Category', 'Money in', 'Money out', 'Running balance'], ['', '', 'Opening balance', '', '', '', $register['opening']]];
                    foreach ($register['lines'] as $line) {
                        $rows[] = [$line['entry_date'], (string) ($line['journal_id'] ?? ''), $line['description'], $line['category'] ?? '', $line['side'] === 'debit' ? $line['base_amount'] : '', $line['side'] === 'credit' ? $line['base_amount'] : '', $line['running']];
                    }
                } elseif ($view === 'general-ledger') {
                    $rows = [['Account', 'Date', 'Journal', 'Description', 'Fund', 'Debit', 'Credit', 'Running balance']];
                    foreach ($ledgers as $group) {
                        $name = (($this->company['experience_mode'] ?? 'simple') === 'full' ? $group['account']['code'].' ' : '').$group['account']['name'];
                        $rows[] = [$name, '', '', 'Opening balance', '', '', '', $group['data']['opening']];
                        foreach ($group['data']['lines'] as $line) {
                            $rows[] = [$name, $line['entry_date'], (string) $line['journal_id'], $line['description'], $line['funds'] ?? '', $line['side'] === 'debit' ? $line['base_amount'] : '', $line['side'] === 'credit' ? $line['base_amount'] : '', $line['running']];
                        }
                    }
                } elseif ($view === 'trial-balance') {
                    $rows = [['Code', 'Account', 'Category', 'Debit balance', 'Credit balance']];
                    $debits = $credits = BigDecimal::zero();
                    foreach ($report['accounts'] as $item) {
                        $balance = BigDecimal::of((string) $item['closing']);
                        $debit = $balance->isPositive() ? $balance : BigDecimal::zero();
                        $credit = $balance->isNegative() ? $balance->negated() : BigDecimal::zero();
                        $debits = $debits->plus($debit);
                        $credits = $credits->plus($credit);
                        $rows[] = [$item['code'], $item['name'], $item['category'], (string) $debit, (string) $credit];
                    }
                    $rows[] = ['', 'Total', '', (string) $debits, (string) $credits];
                } elseif ($view === 'balance-sheet') {
                    $service = new EquityClassification($this->db);
                    $equity = $service->breakdown($report);
                    $equityAccounts = $this->user['role'] === 'admin' ? $service->classifications() : [];
                    $rows[] = ['Category', 'Code', 'Account', 'Balance'];
                    if (($this->company['experience_mode'] ?? 'simple') === 'full') {
                        foreach ($report['accounts'] as $item) {
                            if (in_array($item['category'], ['asset', 'liability'], true)) {
                                $value = BigDecimal::of((string) $item['closing']);
                                $rows[] = [$item['category'], $item['code'], $item['name'], (string) ($item['category'] === 'asset' ? $value : $value->negated())];
                            }
                        }
                    }
                    foreach (['assets', 'liabilities'] as $key) {
                        $rows[] = ['', '', $this->translate($key), $report[$key]];
                    }
                    foreach (['unrestricted', 'designated', 'unclassified'] as $class) {
                        if (($this->company['experience_mode'] ?? 'simple') === 'full') {
                            foreach ($report['accounts'] as $item) {
                                if (($equity['account_classes'][(int) $item['id']] ?? null) === $class) {
                                    $rows[] = [$this->translate('report_equity_'.$class), $item['code'], $item['name'], (string) BigDecimal::of((string) $item['closing'])->negated()];
                                }
                            }
                        }
                        $rows[] = ['', '', $this->translate('report_equity_'.$class), $equity['buckets'][$class]];
                    }
                    foreach (['unrestricted', 'designated', 'unclassified'] as $class) {
                        $rows[] = ['', '', $this->translate('report_earnings_'.$class), $equity['earnings_buckets'][$class]];
                    }
                    $rows[] = ['', '', $this->translate('report_equity_unclosed'), $equity['unclosed_earnings']];
                    $rows[] = ['', '', $this->translate('report_net_assets'), $equity['net_assets']];
                    $rows[] = ['', '', $this->translate('report_equity_reconciliation'), $equity['difference']];
                    $rows[] = ['', '', $this->translate('equation'), $report['equation']];
                } elseif ($view === 'cash-flow') {
                    $service = new CashFlow($this->db);
                    $cashFlow = $service->report($start, $end);
                    $cashFlowAccounts = $this->user['role'] === 'admin' ? $service->classifications() : [];
                    $rows = [['Measure', 'Money in', 'Money out', 'Net change'], ['Opening cash', '', '', $cashFlow['opening']]];
                    $totalIn = $totalOut = $totalNet = BigDecimal::zero();
                    foreach (['operating' => 'Operating', 'investing' => 'Investing', 'financing' => 'Financing', 'unclassified' => 'Unclassified'] as $key => $label) {
                        $bucket = $cashFlow['buckets'][$key];
                        $rows[] = [$label, $bucket['in'], $bucket['out'], $bucket['net']];
                        $totalIn = $totalIn->plus($bucket['in']);
                        $totalOut = $totalOut->plus($bucket['out']);
                        $totalNet = $totalNet->plus($bucket['net']);
                    }
                    $rows[] = ['Total cash movement', (string) $totalIn, (string) $totalOut, (string) $totalNet];
                    $rows[] = ['Ending cash', '', '', $cashFlow['ending']];
                    $rows[] = ['Difference', '', '', $cashFlow['difference']];
                }
                $viewData = ['report_view' => $view, 'start' => $start, 'end' => $end, 'period' => $period, 'accounts' => $accounts, 'money_accounts' => $moneyAccounts, 'selected_account' => $account, 'selected_fund' => $fund, 'fund_report' => $fundReport, 'fund_activity' => $fundActivity, 'statement' => $statement, 'register' => $register, 'ledgers' => $ledgers, 'rows' => $rows, 'financial' => $report, 'equity' => $equity, 'cash_flow' => $cashFlow, 'cash_flow_accounts' => $cashFlowAccounts, 'cash_flow_classification_available' => $schema >= 18, 'equity_accounts' => $equityAccounts, 'equity_classification_available' => $schema >= 20];
                if ($this->text($query, 'export') === 'pdf') {
                    if ($rows === []) {
                        throw new AccountingError('Choose an account or fund before exporting this report.');
                    }
                    $html = $this->twig->render('report_view.twig', $viewData + ['pdf' => true, 'company' => $this->company, 'language' => $this->language, 'direction' => (new Locale($this->language))->direction()]);
                    $response->getBody()->write(ReportPdf::render($html, $this->config->string('storage')));
                    return $response->withHeader('Content-Type', 'application/pdf')->withHeader('Content-Disposition', 'attachment; filename="'.$view.'.pdf"')->withHeader('Cache-Control', 'private, no-store');
                }
                if ($this->text($query, 'export') === 'csv') {
                    if ($rows === []) {
                        throw new AccountingError('Choose an account or fund before exporting this report.');
                    }
                    $notes = match ($view) {
                        'fund-summary' => [$this->translate('fund_period_activity_help'), $this->translate('report_active_funds_note')],
                        'income-expense' => array_merge([$this->translate('report_income_note')], $fundId === null ? [] : [$this->translate('report_attribution_note')]),
                        'reconciliation' => [$this->translate('report_reconciliation_note')],
                        'register' => [$this->translate('report_register_note')],
                        'general-ledger' => [$this->translate('report_ledger_note')],
                        'trial-balance' => [$this->translate('report_trial_note')],
                        'balance-sheet' => [$this->translate('report_balance_note'), $this->translate('report_equity_note')],
                        'cash-flow' => [$this->translate('report_cash_flow_note')],
                    };
                    $metadata = [['Report', $view], ['Period start', $start], ['Period end', $end], ['Currency', $this->company['base_currency']]];
                    if ($accountId !== null) {
                        $metadata[] = ['Account ID', (string) $accountId];
                    }
                    if ($fundId !== null) {
                        $metadata[] = ['Fund ID', (string) $fundId];
                    }
                    foreach ($notes as $note) {
                        $metadata[] = ['Note', $note];
                    }
                    if ($view === 'cash-flow') {
                        $rows[] = [];
                        $rows[] = ['Date', 'Journal', 'Description', 'Unclassified net movement'];
                        foreach ($cashFlow['unclassified'] as $item) {
                            $rows[] = [$item['entry_date'], (string) $item['id'], $item['description'], $item['movement']];
                        }
                    }
                    if (($this->company['experience_mode'] ?? 'simple') !== 'full') {
                        if (in_array($view, ['income-expense', 'trial-balance', 'balance-sheet'], true)) {
                            $codeIndex = $view === 'trial-balance' ? 0 : 1;
                            foreach ($rows as &$row) {
                                array_splice($row, $codeIndex, 1);
                            }
                            unset($row);
                        }
                    }
                    $rows = array_merge($metadata, [[]], $rows);
                    $response->getBody()->write(Reports::csv($rows));
                    return $response->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', 'attachment; filename="'.$view.'.csv"');
                }
                return $this->view($response, 'report_view', $viewData);
            }
            $viewData = ['report' => $report, 'start' => $start, 'end' => $end, 'period' => $period, 'ledger' => $ledger, 'selected_account' => $account, 'accounts' => $accounts, 'fund_report' => $fundReport, 'fund_activity' => $fundActivity, 'cash' => $cash === null ? null : (string) $cash, 'cash_change' => $cash === null ? null : (string) $cash->minus($cashOpening), 'general_cash' => (string) $general, 'designated_cash' => (string) $designated];
            if ($this->text($query, 'export') === 'pdf') {
                $html = $this->twig->render('reports.twig', $viewData + ['pdf' => true, 'company' => $this->company, 'language' => $this->language, 'direction' => (new Locale($this->language))->direction()]);
                $response->getBody()->write(ReportPdf::render($html, $this->config->string('storage')));
                return $response->withHeader('Content-Type', 'application/pdf')->withHeader('Content-Disposition', 'attachment; filename="financial-reports.pdf"')->withHeader('Cache-Control', 'private, no-store');
            }
            return $this->view($response, 'reports', $viewData);
        }
        return $this->view($response, 'error', ['error' => 'Page not found.'], 404);
    }
}
