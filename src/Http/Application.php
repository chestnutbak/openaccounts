<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Ledger;
use OpenAccounts\Accounting\Reports;
use OpenAccounts\Infrastructure\Config;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Installation\Installer;
use OpenAccounts\Updates\ReleaseChecker;
use OpenAccounts\Updates\Updater;
use PDO;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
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
    private string $currentPath = '/';
    /** @var ?array{installed: string, latest: ?string, available: bool, error: bool} */
    private ?array $updateStatus = null;
    /** @var array<string, mixed> */
    private array $company = [];
    /** @var ?array{id: int, name: string, email: string, role: string} */
    private ?array $user = null;

    /** @param resource|null $maintenanceLock */
    public function __construct(private PDO $db, private Config $config, private $maintenanceLock = null)
    {
        $this->ledger = new Ledger($db);
        $this->reports = new Reports($db);
        $this->auth = new Auth($db);
        $this->installer = new Installer($db, $config->root.'/database/migrations/001_initial.sql', $config->string('setup_token'));
        $this->locale = new Locale('en');
        $loader = new FilesystemLoader($config->root.'/templates');
        $loader->addPath($config->root.'/vendor/twbs/bootstrap-icons/icons', 'icons');
        $this->twig = new Environment($loader, ['autoescape' => 'html', 'strict_variables' => true]);
        $catalog = require $config->root.'/translations/en.php';
        $this->twig->addFunction(new TwigFunction('t', static function (string $key) use ($catalog): string {
            if (!isset($catalog[$key])) {
                throw new \RuntimeException('Missing translation key: '.$key);
            }
            return $catalog[$key];
        }));
        $this->twig->addFunction(new TwigFunction('url', fn (string $path): string => $this->url($path)));
        $this->twig->addFunction(new TwigFunction('asset', fn (string $path): string => $this->config->string('base_path').$path));
        $this->twig->addFilter(new TwigFilter('money', fn (string $value, string $currency): string => $this->locale->format($value, $currency)));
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
        if ($this->user !== null && $this->user['role'] === 'admin' && ($this->config->values['updates_enabled'] ?? true) === true && $this->updateStatus === null) {
            $this->updateStatus = $this->checkUpdates();
        }
        $response->getBody()->write($this->twig->render($template.'.twig', $data + [
            'user' => $this->user, 'company' => $this->company, 'csrf' => $_SESSION['csrf'],
            'request_key' => bin2hex(random_bytes(32)), 'direction' => $this->locale->direction(), 'current_path' => $this->currentPath,
            'separator' => $this->locale->separator(), 'today' => (new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone'] ?? 'UTC')))->format('Y-m-d'),
            'updates' => $this->updateStatus,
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
        return $response->withStatus(303)->withHeader('Location', $this->url($path));
    }

    private function fiscalStart(\DateTimeImmutable $today): string
    {
        $start = $today->format('Y').'-'.$this->company['fiscal_start'];
        return $start > $today->format('Y-m-d')
            ? ((int) $today->format('Y') - 1).'-'.$this->company['fiscal_start']
            : $start;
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

    public function handle(Request $request, Response $response): Response
    {
        try {
            $response = $this->dispatch($request, $response);
        } catch (AccountingError $e) {
            $response = $this->view($response, 'error', ['error' => $e->getMessage()], 400);
        } catch (\Throwable $e) {
            $reference = bin2hex(random_bytes(8));
            error_log('['.$reference.'] '.get_class($e).': '.$e->getMessage());
            $response->getBody()->write('The request failed. Reference: '.$reference.'. Contact the administrator; details are in the private log.');
            $response = $response->withStatus(500)->withHeader('Content-Type', 'text/plain; charset=utf-8');
        }
        return $response->withHeader('Cache-Control', 'no-store')
            ->withHeader('Content-Security-Policy', "default-src 'self'; style-src 'self'; script-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'")
            ->withHeader('X-Content-Type-Options', 'nosniff')
            ->withHeader('Referrer-Policy', 'no-referrer');
    }

    private function dispatch(Request $request, Response $response): Response
    {
        $this->user = null;
        $this->company = [];
        $this->updateStatus = null;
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
        $this->user = $this->auth->user();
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
        $actor = $this->user['id'];
        if ($path === '/logout' && $post) {
            $this->auth->logout();
            return $this->redirect($response, '/login');
        }
        if ($post && $this->user['role'] === 'reader') {
            return $this->view($response, 'error', ['error' => 'Read-only users cannot change data.'], 403);
        }
        if (in_array($path, ['/admin', '/admin/modules', '/admin/updates', '/admin/updates/check', '/admin/updates/install', '/settings', '/users', '/periods'], true) && $this->user['role'] !== 'admin') {
            return $this->view($response, 'error', ['error' => 'Administrator permission is required.'], 403);
        }
        if ($path === '/admin') {
            return $this->view($response, 'admin');
        }
        if ($path === '/admin/modules') {
            if ($post) {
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
                $response->getBody()->write('Update failed. Check the private application log. If maintenance remains active, follow the backup recovery instructions.');
                return $response->withStatus(503)->withHeader('Content-Type', 'text/plain; charset=utf-8');
            }
        }
        if ($path === '/admin/updates') {
            return $this->view($response, 'updates');
        }
        if ($path === '/') {
            $today = new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone']));
            $start = $this->fiscalStart($today);
            $end = $today->format('Y-m-d');
            return $this->view($response, 'home', [
                'journals' => $this->db->query('SELECT * FROM journals ORDER BY id DESC LIMIT 100')->fetchAll(),
                'summary' => $this->reports->financial($start, $end), 'summary_start' => $start, 'summary_end' => $end,
            ]);
        }
        if ($path === '/money') {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 3) {
                return $this->view($response, 'error', ['error' => 'Money accounts need a database update. Ask an administrator to follow the update and backup instructions.'], 503);
            }
            if ($post) {
                if ($this->text($input, 'action') === 'add_account') {
                    $this->ledger->addMoneyAccount($actor, $this->text($input, 'name'), $this->text($input, 'request_key'));
                } else {
                    $this->ledger->recordMoney($actor, $this->text($input, 'action'), $this->id($input, 'account'), $this->id($input, 'other'), $this->text($input, 'date'), $this->text($input, 'description'), $this->locale->parse($this->text($input, 'amount')), $this->text($input, 'request_key'));
                }
                return $this->redirect($response, '/money');
            }
            $history = $this->db->query("SELECT j.id, j.entry_date, j.description, a.name, l.side, l.base_amount FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id JOIN accounts a ON a.id = m.account_id WHERE j.status = 'posted' ORDER BY j.entry_date DESC, j.id DESC, l.id DESC LIMIT 100")->fetchAll();
            return $this->view($response, 'money', ['money_accounts' => $this->ledger->moneyAccounts(), 'accounts' => $this->ledger->accounts(), 'history' => $history]);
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
        if ($path === '/journals/new' || preg_match('#^/journals/([1-9]\d*)$#D', $path, $matches)) {
            $id = isset($matches[1]) ? (int) $matches[1] : null;
            if ($post) {
                $action = $this->text($input, 'action');
                if ($id !== null && $action === 'post') {
                    $this->ledger->post($actor, $id);
                } elseif ($id !== null && $action === 'reverse') {
                    $id = $this->ledger->reverse($actor, $id, $this->text($input, 'date'), $this->text($input, 'request_key'));
                } else {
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
                    $id = $this->ledger->draft($actor, $this->text($input, 'date'), $this->text($input, 'description'), $lines, $this->text($input, 'request_key'), $id);
                }
                return $this->redirect($response, '/journals/'.$id);
            }
            return $this->view($response, 'journal', ['journal' => $id !== null ? $this->ledger->journal($id) : null, 'accounts' => $this->ledger->accounts()]);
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
                $this->ledger->settings($actor, $settings);
                return $this->redirect($response, '/settings');
            }
            return $this->view($response, 'settings');
        }
        if ($path === '/users') {
            if ($post) {
                $this->ledger->addUser($actor, $this->text($input, 'name'), $this->text($input, 'email'), $this->text($input, 'password'), $this->text($input, 'role'));
                return $this->redirect($response, '/users');
            }
            return $this->view($response, 'users', ['users' => $this->db->query('SELECT id, name, email, role FROM users ORDER BY id')->fetchAll()]);
        }
        if ($path === '/audit') {
            return $this->view($response, 'audit', ['events' => $this->db->query('SELECT e.*, u.name FROM audit_events e JOIN users u ON u.id = e.actor_id ORDER BY e.id DESC LIMIT 500')->fetchAll()]);
        }
        if ($path === '/reports') {
            $today = new \DateTimeImmutable('now', new \DateTimeZone($this->company['timezone']));
            $start = $this->text($query, 'start') ?: $this->fiscalStart($today);
            $end = $this->text($query, 'end') ?: $today->format('Y-m-d');
            $report = $this->reports->financial($start, $end);
            $account = $this->text($query, 'account');
            $ledger = $account !== '' ? $this->reports->generalLedger($start, $end, $this->id($query, 'account')) : null;
            if ($this->text($query, 'export') === 'csv') {
                $rows = [['Code', 'Account', 'Category', 'Opening', 'Movement', 'Closing', 'Currency']];
                foreach ($report['accounts'] as $row) {
                    $rows[] = [$row['code'], $row['name'], $row['category'], $row['opening'], $row['movement'], $row['closing'], $this->company['base_currency']];
                }
                $response->getBody()->write(Reports::csv($rows));
                return $response->withHeader('Content-Type', 'text/csv; charset=utf-8')->withHeader('Content-Disposition', 'attachment; filename="trial-balance.csv"');
            }
            return $this->view($response, 'reports', ['report' => $report, 'start' => $start, 'end' => $end, 'ledger' => $ledger, 'selected_account' => $account, 'accounts' => $this->ledger->accounts()]);
        }
        return $this->view($response, 'error', ['error' => 'Page not found.'], 404);
    }
}
