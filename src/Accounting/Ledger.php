<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use OpenAccounts\Infrastructure\Database;
use PDO;

/**
 * @phpstan-type Line array{account: int, side: string, currency: string, amount: string, rate: string, base: string, delta: string}
 * @phpstan-type InputLine array{account: int, side: string, currency: string, amount: string, rate: string}
 * @phpstan-type Company array{id: int, name: string, base_currency: string, locale: string, timezone: string, fiscal_start: string, sales_enabled?: int, experience_mode?: string, foreign_currency_enabled?: int, corrections_enabled?: int, date_format?: string, time_format?: string}
 * @phpstan-type Account array{id: int, code: string, name: string, category: string, parent_id: ?int, currency: ?string, active: int, is_group: int}
 */
final class Ledger
{
    public function __construct(private PDO $db)
    {
    }

    /** @return Company */
    public function company(): array
    {
        $company = $this->db->query('SELECT * FROM company WHERE id = 1')->fetch();
        if (!$company) {
            throw new AccountingError('Company is not configured.');
        }
        return $company;
    }

    /** @return list<Account> */
    public function accounts(): array
    {
        return $this->db->query('SELECT * FROM accounts ORDER BY code')->fetchAll();
    }

    public function salesEnabled(): bool
    {
        return (int) ($this->company()['sales_enabled'] ?? 0) === 1;
    }

    private function requireSales(): void
    {
        if (!$this->salesEnabled()) {
            throw new AccountingError('The Sales module is disabled or requires a database upgrade.');
        }
    }

    public function setSalesEnabled(int $actor, bool $enabled): void
    {
        $this->write($actor, function () use ($actor, $enabled): void {
            $company = $this->company();
            if (!array_key_exists('sales_enabled', $company)) {
                throw new AccountingError('The Sales module requires the version 2 database migration.');
            }

            if ((bool) $company['sales_enabled'] === $enabled) {
                return;
            }
            $this->db->prepare('UPDATE company SET sales_enabled = ? WHERE id = 1')->execute([(int) $enabled]);
            Database::audit($this->db, $actor, 'module.sales', ['enabled' => $enabled]);
        }, true);
    }

    public function setCorrectionsEnabled(int $actor, bool $enabled): void
    {
        $this->write($actor, function () use ($actor, $enabled): void {
            $company = $this->company();
            if (!array_key_exists('corrections_enabled', $company)) {
                throw new AccountingError('Correction settings need a database update.');
            }
            if ((bool) $company['corrections_enabled'] !== $enabled) {
                $this->db->prepare('UPDATE company SET corrections_enabled = ? WHERE id = 1')->execute([(int) $enabled]);
                Database::audit($this->db, $actor, 'module.corrections', ['enabled' => $enabled]);
            }
        }, true);
    }

    public function setExperience(int $actor, string $mode, bool $foreignCurrency): void
    {
        $this->write($actor, function () use ($actor, $mode, $foreignCurrency): void {
            if (!in_array($mode, ['simple', 'full'], true)) {
                throw new AccountingError('Choose a valid experience mode.');
            }
            $company = $this->company();
            if (!array_key_exists('experience_mode', $company) || !array_key_exists('foreign_currency_enabled', $company)) {
                throw new AccountingError('Experience settings require a database update.');
            }
            if ($company['experience_mode'] === $mode && (bool) $company['foreign_currency_enabled'] === $foreignCurrency) {
                return;
            }
            $this->db->prepare('UPDATE company SET experience_mode = ?, foreign_currency_enabled = ? WHERE id = 1')->execute([$mode, (int) $foreignCurrency]);
            Database::audit($this->db, $actor, 'company.experience', ['mode' => $mode, 'foreign_currency_enabled' => $foreignCurrency]);
        }, true);
    }

    /** @return Account */
    private function account(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM accounts WHERE id = ?');
        $statement->execute([$id]);
        $account = $statement->fetch();
        if (!$account || !$account['active'] || $account['is_group']) {
            throw new AccountingError('Choose an active posting account.');
        }
        return $account;
    }

    /** @template T
     * @param callable(): T $operation
     * @return T
     */
    private function write(int $actor, callable $operation, bool $admin = false, bool $dataEntry = false, bool $fundLead = false): mixed
    {
        return Database::transaction($this->db, function () use ($actor, $operation, $admin, $dataEntry, $fundLead): mixed {
            // One company lock serializes posting, FX positions, account changes, and period locks.
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $user = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $user->execute([$actor]);
            $role = $user->fetchColumn();
            $allowed = $admin ? ['admin'] : ($fundLead ? ['fund_lead'] : ($dataEntry ? ['admin', 'accountant', 'data_entry'] : ['admin', 'accountant']));
            if (!in_array($role, $allowed, true)
                || ($role === 'data_entry' && (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 17)
                || ($role === 'fund_lead' && (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 21)) {
                throw new AccountingError('You do not have permission to change this data.');
            }
            return $operation();
        });
    }

    public function addAccount(int $actor, string $code, string $name, string $category, ?string $currency, ?int $parent = null, bool $group = false): int
    {
        return $this->write($actor, function () use ($actor, $code, $name, $category, $currency, $parent, $group): int {
            if (!preg_match('/^[A-Za-z0-9._-]{1,32}$/D', $code) || trim($name) === '' || mb_strlen($name) > 160 || !in_array($category, ['asset', 'liability', 'equity', 'income', 'expense'], true)) {
                throw new AccountingError('Invalid account code, name, or category.');
            }
            if ($currency !== null) {
                Amounts::currency($currency);
                if ($group || !in_array($category, ['asset', 'liability'], true)) {
                    throw new AccountingError('Currency positions belong to monetary asset or liability accounts.');
                }
            }
            if ($parent !== null) {
                $statement = $this->db->prepare('SELECT category, is_group, active FROM accounts WHERE id = ?');
                $statement->execute([$parent]);
                $row = $statement->fetch();
                if (!$row || !$row['is_group'] || !$row['active'] || $row['category'] !== $category) {
                    throw new AccountingError('Parent must be an active grouping account of the same category.');
                }
            }
            $statement = $this->db->prepare('SELECT id FROM accounts WHERE code = ?');
            $statement->execute([$code]);
            if ($statement->fetchColumn()) {
                throw new AccountingError('Account code is already in use.');
            }
            $this->db->prepare('INSERT INTO accounts (code, name, category, currency, parent_id, is_group) VALUES (?, ?, ?, ?, ?, ?)')->execute([$code, trim($name), $category, $currency, $parent, (int) $group]);
            $id = (int) $this->db->lastInsertId();
            Database::audit($this->db, $actor, 'account.created', ['account' => $id]);
            return $id;
        }, in_array($category, ['income', 'expense'], true));
    }

    public function editAccount(int $actor, int $id, string $name, bool $active): void
    {
        $this->write($actor, function () use ($actor, $id, $name, $active): void {
            if (trim($name) === '' || mb_strlen($name) > 160) {
                throw new AccountingError('Provide an account name up to 160 characters.', field: 'name');
            }
            $statement = $this->db->prepare('SELECT id, active, category FROM accounts WHERE id = ?');
            $statement->execute([$id]);
            $account = $statement->fetch();
            if (!$account) {
                throw new AccountingError('Account does not exist.');
            }
            if ($active && $this->effectiveCategory($id) !== $id) {
                throw new AccountingError('A merged category cannot be restored.');
            }
            if (in_array($account['category'], ['income', 'expense'], true)) {
                $role = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
                $role->execute([$actor]);
                if ($role->fetchColumn() !== 'admin') {
                    throw new AccountingError('Only administrators can change income and expense categories.');
                }
            }
            if ((bool) $account['active'] !== $active && (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 3) {
                $money = $this->db->prepare('SELECT COUNT(*) FROM money_accounts WHERE account_id = ?');
                $money->execute([$id]);
                if ((int) $money->fetchColumn() !== 0) {
                    throw new AccountingError('Ask an administrator to archive or restore money accounts in Administration.');
                }
            }
            $this->db->prepare('UPDATE accounts SET name = ?, active = ? WHERE id = ?')->execute([trim($name), (int) $active, $id]);
            Database::audit($this->db, $actor, 'account.updated', ['account' => $id, 'active' => $active, 'name' => $name]);
        });
    }

    private function effectiveCategory(int $id): int
    {
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 22) {
            return $id;
        }
        $query = $this->db->prepare('SELECT target_id FROM category_merges WHERE source_id = ?');
        $query->execute([$id]);
        $target = $query->fetchColumn();
        return $target === false ? $id : (int) $target;
    }

    /** @return array<int, int> */
    public function categoryMerges(): array
    {
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 22) {
            return [];
        }
        $rows = $this->db->query('SELECT source_id, target_id FROM category_merges')->fetchAll(PDO::FETCH_KEY_PAIR);
        return array_map('intval', $rows);
    }

    public function mergeCategory(int $actor, int $source, int $target): void
    {
        $this->write($actor, function () use ($actor, $source, $target): void {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 22) {
                throw new AccountingError('Category merges need a database update.');
            }
            if ($source === $target) {
                throw new AccountingError('Choose a different destination category.');
            }
            $query = $this->db->prepare('SELECT id, code, name, category, active, is_group, currency FROM accounts WHERE id IN (?, ?)');
            $query->execute([$source, $target]);
            $accounts = [];
            foreach ($query as $account) {
                $accounts[(int) $account['id']] = $account;
            }
            $from = $accounts[$source] ?? null;
            $to = $accounts[$target] ?? null;
            $reserved = ['4100', '4200', '5100', '5200', '5300'];
            if ($from === null || $to === null || !in_array($from['category'], ['income', 'expense'], true)
                || $from['category'] !== $to['category'] || $from['is_group'] || $to['is_group']
                || $from['currency'] !== null || $to['currency'] !== null || !$to['active']
                || in_array($from['code'], $reserved, true) || in_array($to['code'], $reserved, true)
                || $this->effectiveCategory($source) !== $source || $this->effectiveCategory($target) !== $target) {
                throw new AccountingError('Choose two different compatible income or expense categories and an active destination.');
            }
            foreach (['cash_flow_classifications', 'equity_classifications'] as $table) {
                $classification = $this->db->prepare("SELECT classification FROM $table WHERE account_id = ?");
                $classification->execute([$source]);
                $sourceClass = $classification->fetchColumn();
                $classification->execute([$target]);
                if ($sourceClass !== $classification->fetchColumn()) {
                    throw new AccountingError('Match the categories’ cash-flow and equity classifications before merging.');
                }
            }
            $pending = $this->db->query("SELECT target_type, target_id, proposal FROM correction_requests WHERE status = 'pending'");
            $journalUses = $this->db->prepare('SELECT 1 FROM journal_lines l LEFT JOIN category_merges cm ON cm.source_id = l.account_id WHERE l.journal_id = ? AND COALESCE(cm.target_id, l.account_id) = ?');
            foreach ($pending as $request) {
                $proposal = json_decode($request['proposal'], true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($proposal)) {
                    throw new \RuntimeException('A pending correction proposal is invalid.');
                }
                if (isset($proposal['lines']) && !is_array($proposal['lines'])) {
                    throw new \RuntimeException('A pending correction proposal has invalid lines.');
                }
                foreach ($proposal['lines'] ?? [] as $line) {
                    if (!is_array($line) || !isset($line['account']) || !is_int($line['account'])) {
                        throw new \RuntimeException('A pending correction proposal has an invalid account.');
                    }
                    if ($this->effectiveCategory($line['account']) === $source) {
                        throw new AccountingError('Resolve pending corrections involving this category before merging.');
                    }
                }
                if ($request['target_type'] === 'journal') {
                    $journalUses->execute([(int) $request['target_id'], $source]);
                    if ($journalUses->fetchColumn()) {
                        throw new AccountingError('Resolve pending corrections involving this category before merging.');
                    }
                }
            }
            $this->db->prepare("UPDATE journal_lines l JOIN journals j ON j.id = l.journal_id SET l.account_id = ? WHERE l.account_id = ? AND j.status = 'draft'")->execute([$target, $source]);
            $this->db->prepare('UPDATE invoice_lines l JOIN invoices i ON i.id = l.invoice_id SET l.income_account_id = ? WHERE l.income_account_id = ? AND i.journal_id IS NULL')->execute([$target, $source]);
            $this->db->prepare('UPDATE category_merges SET target_id = ? WHERE target_id = ?')->execute([$target, $source]);
            $this->db->prepare('INSERT INTO category_merges (source_id, target_id) VALUES (?, ?)')->execute([$source, $target]);
            $this->db->prepare('UPDATE accounts SET active = 0 WHERE id = ?')->execute([$source]);
            Database::audit($this->db, $actor, 'category.merged', ['source' => $source, 'source_name' => $from['name'], 'target' => $target, 'target_name' => $to['name']]);
        }, true);
    }

    /** @param array<string, string> $settings */
    public function settings(int $actor, array $settings): void
    {
        $this->write($actor, function () use ($actor, $settings): void {
            $old = $this->company();
            $name = trim($settings['name'] ?? '');
            $currency = $settings['base_currency'] ?? '';
            $timezone = $settings['timezone'] ?? '';
            $locale = $settings['locale'] ?? '';
            $fiscal = $settings['fiscal_start'] ?? '';
            $dateFormat = $settings['date_format'] ?? ($old['date_format'] ?? 'ymd');
            $timeFormat = $settings['time_format'] ?? ($old['time_format'] ?? '24h');
            try {
                Amounts::currency($currency);
            } catch (AccountingError $e) {
                throw new AccountingError($e->getMessage(), previous: $e, field: 'base_currency');
            }
            try {
                Amounts::date('2001-'.$fiscal);
            } catch (AccountingError $e) {
                throw new AccountingError($e->getMessage(), previous: $e, field: 'fiscal_start');
            }
            if ($name === '' || mb_strlen($name) > 160) {
                throw new AccountingError('Enter an organization name up to 160 characters.', field: 'name');
            }
            if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true)) {
                throw new AccountingError('Choose a valid time zone.', field: 'timezone');
            }
            if (!preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/D', $locale) || strlen($locale) > 40) {
                throw new AccountingError('Enter a valid language and region.', field: 'locale');
            }
            if (!in_array($dateFormat, ['ymd', 'dmy', 'mdy'], true)) {
                throw new AccountingError('Choose a valid date format.', field: 'date_format');
            }
            if (!in_array($timeFormat, ['24h', '12h'], true)) {
                throw new AccountingError('Choose a valid time format.', field: 'time_format');
            }
            if ($currency !== $old['base_currency']) {
                $hasJournals = (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn() > 0;
                $hasInvoices = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 2
                    && (int) $this->db->query('SELECT COUNT(*) FROM invoices')->fetchColumn() > 0;
                $hasMoneyAccounts = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 3
                    && (int) $this->db->query('SELECT COUNT(*) FROM money_accounts')->fetchColumn() > 0;
                if ($hasJournals || $hasInvoices || $hasMoneyAccounts) {
                    throw new AccountingError('Base currency cannot change once journals or invoices exist or money accounts are created.', field: 'base_currency');
                }
            }
            if (isset($old['date_format'], $old['time_format'])) {
                $this->db->prepare('UPDATE company SET name = ?, base_currency = ?, locale = ?, timezone = ?, fiscal_start = ?, date_format = ?, time_format = ? WHERE id = 1')->execute([$name, $currency, $locale, $timezone, $fiscal, $dateFormat, $timeFormat]);
            } else {
                $this->db->prepare('UPDATE company SET name = ?, base_currency = ?, locale = ?, timezone = ?, fiscal_start = ? WHERE id = 1')->execute([$name, $currency, $locale, $timezone, $fiscal]);
            }
            Database::audit($this->db, $actor, 'company.updated', ['before' => $old, 'after' => $settings]);
        }, true);
    }

    public function addUser(int $actor, string $name, string $email, string $password, string $role): int
    {
        return $this->write($actor, function () use ($actor, $name, $email, $password, $role): int {
            $roles = ['admin', 'accountant', 'reader'];
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 17) {
                $roles[] = 'data_entry';
            }
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 21) {
                $roles = array_merge($roles, ['fund_lead', 'board_viewer']);
            }
            if (trim($name) === '' || mb_strlen($name) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || strlen($password) < 12 || strlen($password) > 72 || !in_array($role, $roles, true)) {
                throw new AccountingError('Invalid user details. Passwords require 12 to 72 bytes.');
            }
            $exists = $this->db->prepare('SELECT id FROM users WHERE email = ?');
            $exists->execute([$email]);
            if ($exists->fetchColumn()) {
                throw new AccountingError('Email is already in use.');
            }
            $this->db->prepare('INSERT INTO users (name, email, password_hash, role) VALUES (?, ?, ?, ?)')->execute([trim($name), $email, password_hash($password, PASSWORD_DEFAULT), $role]);
            $id = (int) $this->db->lastInsertId();
            Database::audit($this->db, $actor, 'user.created', ['user' => $id, 'role' => $role]);
            return $id;
        }, true);
    }

    public function changeUserRole(int $actor, int $userId, string $role): void
    {
        $this->write($actor, function () use ($actor, $userId, $role): void {
            $roles = ['admin', 'accountant', 'reader'];
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 17) {
                $roles[] = 'data_entry';
            }
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 21) {
                $roles = array_merge($roles, ['fund_lead', 'board_viewer']);
            }
            if (!in_array($role, $roles, true)) {
                throw new AccountingError('Choose an available user role.');
            }
            $statement = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $statement->execute([$userId]);
            $previous = $statement->fetchColumn();
            if ($previous === false) {
                throw new AccountingError('User does not exist.');
            }
            if ($previous === $role) {
                return;
            }
            if ($previous === 'admin' && $role !== 'admin') {
                $admins = $this->db->query("SELECT id FROM users WHERE role = 'admin' FOR UPDATE")->fetchAll();
                if (count($admins) <= 1) {
                    throw new AccountingError('At least one administrator is required.');
                }
            }
            $this->db->prepare('UPDATE users SET role = ? WHERE id = ?')->execute([$role, $userId]);
            if ($role === 'board_viewer') {
                $this->db->prepare('UPDATE user_fund_access SET can_create_expense = 0 WHERE user_id = ?')->execute([$userId]);
            } elseif (!in_array($role, ['fund_lead'], true)) {
                $this->db->prepare('DELETE FROM user_fund_access WHERE user_id = ?')->execute([$userId]);
            }
            Database::audit($this->db, $actor, 'user.role_changed', ['user' => $userId, 'before' => $previous, 'after' => $role]);
        }, true);
    }

    public function period(int $actor, string $start, string $end, bool $locked): void
    {
        $this->write($actor, function () use ($actor, $start, $end, $locked): void {
            Amounts::date($start);
            Amounts::date($end);
            if ($start > $end) {
                throw new AccountingError('Period end precedes its start.');
            }
            $statement = $this->db->prepare('SELECT * FROM periods WHERE start_date <= ? AND end_date >= ?');
            $statement->execute([$end, $start]);
            $overlap = $statement->fetchAll();
            if (count($overlap) === 1 && $overlap[0]['start_date'] === $start && $overlap[0]['end_date'] === $end) {
                $this->db->prepare('UPDATE periods SET locked = ? WHERE id = ?')->execute([(int) $locked, $overlap[0]['id']]);
            } elseif ($overlap !== []) {
                throw new AccountingError('Periods must not overlap.');
            } else {
                $this->db->prepare('INSERT INTO periods (start_date, end_date, locked) VALUES (?, ?, ?)')->execute([$start, $end, (int) $locked]);
            }
            Database::audit($this->db, $actor, $locked ? 'period.locked' : 'period.unlocked', ['start' => $start, 'end' => $end]);
        }, true);
    }

    public function saveRate(int $actor, string $currency, string $date, string $rate): void
    {
        $this->write($actor, function () use ($actor, $currency, $date, $rate): void {
            Amounts::currency($currency);
            Amounts::date($date);
            $value = Amounts::rate($rate);
            if ($currency === $this->company()['base_currency'] && !$value->isEqualTo(1)) {
                throw new AccountingError('Base currency rate must be one.');
            }
            $this->db->prepare('INSERT INTO exchange_rates (currency, rate_date, rate) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE rate = VALUES(rate)')->execute([$currency, $date, (string) $value]);
            Database::audit($this->db, $actor, 'rate.updated', ['currency' => $currency, 'date' => $date, 'rate' => (string) $value]);
        });
    }

    /** @param list<InputLine> $input
     * @return list<Line>
     */
    private function normalLines(array $input): array
    {
        if (count($input) < 2 || count($input) > 100) {
            throw new AccountingError('A journal needs 2 to 100 lines.');
        }
        $base = $this->company()['base_currency'];
        $lines = [];
        foreach ($input as $line) {
            $account = $this->account($line['account']);
            $amount = Amounts::money($line['amount'], $line['currency']);
            $rate = Amounts::rate($line['rate']);
            if (!in_array($line['side'], ['debit', 'credit'], true) || ($account['currency'] !== null && $account['currency'] !== $line['currency'])) {
                throw new AccountingError('Invalid debit/credit side or account currency.');
            }
            if ($line['currency'] === $base && !$rate->isEqualTo(1)) {
                throw new AccountingError('Base currency rate must be one.');
            }
            $converted = Amounts::round($amount->multipliedBy($rate), $base);
            $lines[] = [
                'account' => $line['account'], 'side' => $line['side'], 'currency' => $line['currency'],
                'amount' => (string) $amount, 'rate' => (string) $rate, 'base' => (string) $converted,
                'delta' => (string) ($line['side'] === 'debit' ? $amount : $amount->negated()),
            ];
        }
        return $lines;
    }

    private function key(string $key): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new AccountingError('Invalid request identifier.');
        }
    }

    /** @return ?array<string, mixed> */
    private function existing(string $key, int $actor, string $digest): ?array
    {
        $this->key($key);
        $statement = $this->db->prepare('SELECT * FROM journals WHERE request_key = ?');
        $statement->execute([$key]);
        $journal = $statement->fetch();
        if ($journal && ((int) $journal['created_by'] !== $actor || !hash_equals($journal['request_digest'], $digest))) {
            throw new AccountingError('Request identifier was already used for different journal data.');
        }
        return $journal ?: null;
    }

    /** @param array<mixed> $data */
    private function digest(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    /** @return list<array<string, mixed>> */
    public function moneyAccounts(?string $end = null): array
    {
        $type = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 5 ? 'm.account_type' : "'other'";
        $date = $end === null ? '' : ' AND j.entry_date <= ?';
        if ($end !== null) {
            Amounts::date($end);
        }
        $statement = $this->db->prepare("SELECT a.id, a.name, a.active, $type AS account_type, COALESCE(SUM(CASE WHEN j.status = 'posted'$date THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END), 0) AS balance FROM money_accounts m JOIN accounts a ON a.id = m.account_id LEFT JOIN journal_lines l ON l.account_id = a.id LEFT JOIN journals j ON j.id = l.journal_id GROUP BY a.id, a.name, a.active, $type ORDER BY a.name, a.id");
        $statement->execute($end === null ? [] : [$end]);
        return $statement->fetchAll();
    }

    public function addMoneyAccount(int $actor, string $name, string $key, string $type = 'other'): int
    {
        return $this->write($actor, fn (): int => $this->createMoneyAccount($actor, $name, $key, $type), true);
    }

    private function createMoneyAccount(int $actor, string $name, string $key, string $type): int
    {
        $this->key($key);
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 160) {
            throw new AccountingError('Enter an account name of up to 160 characters.');
        }
        if (!in_array($type, ['bank', 'savings', 'cash', 'other'], true)) {
            throw new AccountingError('Choose an account type.', 0, null, 'account_type');
        }
        $digest = $this->digest($type === 'other' ? [$name] : [$name, $type]);
        $existing = $this->db->prepare('SELECT account_id, created_by, request_digest FROM money_accounts WHERE request_key = ?');
        $existing->execute([$key]);
        $row = $existing->fetch();
        if ($row) {
            if ((int) $row['created_by'] !== $actor || !hash_equals($row['request_digest'], $digest)) {
                throw new AccountingError('Request identifier was already used for a different account.');
            }
            return (int) $row['account_id'];
        }
        $code = 'M'.bin2hex(random_bytes(12));
        $this->db->prepare("INSERT INTO accounts (code, name, category, currency) VALUES (?, ?, 'asset', ?)")->execute([$code, $name, $this->company()['base_currency']]);
        $id = (int) $this->db->lastInsertId();
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 5) {
            $this->db->prepare('INSERT INTO money_accounts (account_id, request_key, request_digest, created_by, account_type) VALUES (?, ?, ?, ?, ?)')->execute([$id, $key, $digest, $actor, $type]);
        } elseif ($type === 'other') {
            $this->db->prepare('INSERT INTO money_accounts (account_id, request_key, request_digest, created_by) VALUES (?, ?, ?, ?)')->execute([$id, $key, $digest, $actor]);
        } else {
            throw new AccountingError('Account types need a database update.');
        }
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 8) {
            $general = $this->db->prepare('UPDATE funds SET account_id = ?, is_default = 1 WHERE id = 1 AND account_id IS NULL');
            $general->execute([$id]);
            if ($general->rowCount() === 0) {
                $this->db->prepare("INSERT INTO funds (name, account_id, is_default) VALUES ('General Fund', ?, 1)")->execute([$id]);
            }
        }
        Database::audit($this->db, $actor, 'money.account_created', ['account' => $id, 'type' => $type]);
        return $id;
    }

    /** @return list<array{id: int, name: string}> */
    public function funds(): array
    {
        return $this->db->query('SELECT id, name FROM funds ORDER BY name, id')->fetchAll();
    }

    public function addFund(int $actor, string $name, string $key, ?int $accountId = null): int
    {
        return $this->write($actor, function () use ($actor, $name, $key, $accountId): int {
            $this->key($key);
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 160) {
                throw new AccountingError('Enter a fund name of up to 160 characters.', 0, null, 'name');
            }
            $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($version >= 8 && $accountId === null) {
                $accounts = $this->db->query('SELECT m.account_id FROM money_accounts m JOIN accounts a ON a.id = m.account_id WHERE a.active = 1')->fetchAll(PDO::FETCH_COLUMN);
                if (count($accounts) !== 1) {
                    throw new AccountingError('Choose the account for this fund.', 0, null, 'account');
                }
                $accountId = (int) $accounts[0];
            }
            if ($version >= 8) {
                $this->moneyAccount($accountId);
            }
            $digest = $this->digest($version >= 8 ? [$name, $accountId] : [$name]);
            $existing = $this->db->prepare('SELECT id, created_by, request_digest FROM funds WHERE request_key = ?');
            $existing->execute([$key]);
            $row = $existing->fetch();
            if ($row) {
                if ((int) $row['created_by'] !== $actor || !hash_equals($row['request_digest'], $digest)) {
                    throw new AccountingError('This request was already used for a different fund.');
                }
                return (int) $row['id'];
            }
            $duplicate = $this->db->prepare('SELECT id FROM funds WHERE name = ?'.($version >= 8 ? ' AND account_id = ?' : ''));
            $duplicate->execute($version >= 8 ? [$name, $accountId] : [$name]);
            if ($duplicate->fetchColumn()) {
                throw new AccountingError('A fund with this name already exists.', 0, null, 'name');
            }
            if ($version >= 8) {
                $this->db->prepare('INSERT INTO funds (name, request_key, request_digest, created_by, account_id) VALUES (?, ?, ?, ?, ?)')->execute([$name, $key, $digest, $actor, $accountId]);
            } else {
                $this->db->prepare('INSERT INTO funds (name, request_key, request_digest, created_by) VALUES (?, ?, ?, ?)')->execute([$name, $key, $digest, $actor]);
            }
            $id = (int) $this->db->lastInsertId();
            Database::audit($this->db, $actor, 'fund.created', ['fund' => $id]);
            return $id;
        }, true);
    }

    private function moneyAccount(int $id): void
    {
        $this->account($id);
        $statement = $this->db->prepare('SELECT COUNT(*) FROM money_accounts WHERE account_id = ?');
        $statement->execute([$id]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new AccountingError('Choose an active money account.', 0, null, 'account');
        }
    }

    private function accountFund(int $account, ?int $fund, string $field = 'fund'): int
    {
        $statement = $this->db->prepare('SELECT id FROM funds WHERE account_id = ? AND active = 1 AND '.($fund === null ? 'is_default = 1' : 'id = ?'));
        $statement->execute($fund === null ? [$account] : [$account, $fund]);
        $id = $statement->fetchColumn();
        if ($id === false) {
            throw new AccountingError('Choose an active fund belonging to this account.', 0, null, $field);
        }
        return (int) $id;
    }

    public function renameMoneyAccount(int $actor, int $id, string $name): void
    {
        $this->write($actor, function () use ($actor, $id, $name): void {
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 160) {
                throw new AccountingError('Enter an account name of up to 160 characters.', 0, null, 'name');
            }
            $query = $this->db->prepare('SELECT a.name FROM accounts a JOIN money_accounts m ON m.account_id = a.id WHERE a.id = ?');
            $query->execute([$id]);
            $oldName = $query->fetchColumn();
            if ($oldName === false) {
                throw new AccountingError('Money account does not exist.');
            }
            if ($oldName === $name) {
                return;
            }
            $this->db->prepare('UPDATE accounts SET name = ? WHERE id = ?')->execute([$name, $id]);
            Database::audit($this->db, $actor, 'money.account_renamed', ['account' => $id, 'before' => $oldName, 'after' => $name]);
        }, true);
    }

    public function renameFund(int $actor, int $id, string $name): void
    {
        $this->write($actor, function () use ($actor, $id, $name): void {
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 160) {
                throw new AccountingError('Enter a fund name of up to 160 characters.', 0, null, 'name');
            }
            $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($version < 5) {
                throw new AccountingError('Funds need a database update.');
            }
            $query = $this->db->prepare('SELECT name'.($version >= 8 ? ', account_id' : '').' FROM funds WHERE id = ?');
            $query->execute([$id]);
            $fund = $query->fetch();
            if (!$fund) {
                throw new AccountingError('Fund does not exist.');
            }
            if ($fund['name'] === $name) {
                return;
            }
            $duplicate = $this->db->prepare('SELECT 1 FROM funds WHERE name = ? AND id <> ?'.($version >= 8 ? ' AND account_id <=> ?' : ''));
            $duplicate->execute($version >= 8 ? [$name, $id, $fund['account_id']] : [$name, $id]);
            if ($duplicate->fetchColumn()) {
                throw new AccountingError('A fund with this name already exists.', 0, null, 'name');
            }
            $this->db->prepare('UPDATE funds SET name = ? WHERE id = ?')->execute([$name, $id]);
            Database::audit($this->db, $actor, 'fund.renamed', ['fund' => $id, 'before' => $fund['name'], 'after' => $name]);
        }, true);
    }

    public function setMoneyAccountActive(int $actor, int $id, bool $active): void
    {
        $this->write($actor, function () use ($actor, $id, $active): void {
            foreach ($this->moneyAccounts() as $account) {
                if ((int) $account['id'] !== $id) {
                    continue;
                }
                if ((bool) $account['active'] === $active) {
                    return;
                }
                if (!$active && !BigDecimal::of((string) $account['balance'])->isZero()) {
                    throw new AccountingError('Only an account with a zero balance can be archived.');
                }
                if (!$active && (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 8) {
                    foreach ((new Reports($this->db))->fundBalances('9999-12-31') as $fund) {
                        if ($fund['account_id'] === $id && !$fund['empty']) {
                            throw new AccountingError('Move the remaining fund balances before archiving this account.');
                        }
                    }
                }
                $this->db->prepare('UPDATE accounts SET active = ? WHERE id = ?')->execute([(int) $active, $id]);
                Database::audit($this->db, $actor, 'money.account_status', ['account' => $id, 'active' => $active]);
                return;
            }
            throw new AccountingError('Money account does not exist.');
        }, true);
    }

    public function setFundActive(int $actor, int $id, bool $active): void
    {
        $this->write($actor, function () use ($actor, $id, $active): void {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 7) {
                throw new AccountingError('Fund archiving needs a database update.');
            }
            foreach ((new Reports($this->db))->fundBalances('9999-12-31') as $fund) {
                if ($fund['id'] !== $id) {
                    continue;
                }
                if ($fund['active'] === $active) {
                    return;
                }
                if (!$active && $fund['is_default']) {
                    throw new AccountingError('The default fund is required for entries without a designated fund.');
                }

                if (!$active && !$fund['empty']) {
                    throw new AccountingError('Only a fund with a zero balance can be archived.');
                }
                $this->db->prepare('UPDATE funds SET active = ? WHERE id = ?')->execute([(int) $active, $id]);
                Database::audit($this->db, $actor, 'fund.status', ['fund' => $id, 'active' => $active]);
                return;
            }
            throw new AccountingError('Fund does not exist.');
        }, true);
    }

    public function assignFund(int $actor, int $id, int $account): void
    {
        $this->write($actor, function () use ($actor, $id, $account): void {
            $this->moneyAccount($account);
            $statement = $this->db->prepare('SELECT name, account_id FROM funds WHERE id = ?');
            $statement->execute([$id]);
            $fund = $statement->fetch();
            if (!$fund || $fund['account_id'] !== null) {
                throw new AccountingError('Only an unassigned fund can be attached to an account.');
            }
            $duplicate = $this->db->prepare('SELECT COUNT(*) FROM funds WHERE account_id = ? AND name = ?');
            $duplicate->execute([$account, $fund['name']]);
            if ((int) $duplicate->fetchColumn() !== 0) {
                throw new AccountingError('This account already has a fund with that name.');
            }
            $this->db->prepare('UPDATE funds SET account_id = ? WHERE id = ?')->execute([$account, $id]);
            Database::audit($this->db, $actor, 'fund.assigned', ['fund' => $id, 'account' => $account]);
        }, true);
    }

    public function convertMoney(int $actor, string $kind, int $source, ?int $destination, string $name, string $type, string $date, string $key): int
    {
        return $this->write($actor, function () use ($actor, $kind, $source, $destination, $name, $type, $date, $key): int {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 8) {
                throw new AccountingError('Conversions need a database update.');
            }
            $this->key($key);
            $digest = $this->digest([$kind, $source, $destination, $name, $type, $date]);
            $existing = $this->db->prepare('SELECT result_id, request_digest, created_by FROM money_conversions WHERE request_key = ?');
            $existing->execute([$key]);
            $row = $existing->fetch();
            if ($row) {
                if ((int) $row['created_by'] !== $actor || !hash_equals($row['request_digest'], $digest)) {
                    throw new AccountingError('This request was already used for a different conversion.');
                }
                return (int) $row['result_id'];
            }
            Amounts::date($date);
            $period = $this->db->prepare('SELECT id FROM periods WHERE locked = 1 AND start_date <= ? AND end_date >= ?');
            $period->execute([$date, $date]);
            if ($period->fetchColumn()) {
                throw new AccountingError('The accounting period is locked.', 0, null, 'date');
            }
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 160 || !in_array($kind, ['fund_to_account', 'account_to_fund'], true)) {
                throw new AccountingError('Choose a conversion and enter a name.');
            }
            $funds = (new Reports($this->db))->fundBalances('9999-12-31');
            if ($kind === 'fund_to_account') {
                $selected = null;
                foreach ($funds as $fund) {
                    if ($fund['id'] === $source) {
                        $selected = $fund;
                        break;
                    }
                }
                if ($selected === null || !$selected['active'] || $selected['account_id'] === null) {
                    throw new AccountingError('Choose an active fund attached to an account.');
                }
                $fromAccount = $selected['account_id'];
                $this->moneyAccount($fromAccount);
                $this->ensureAccountConversionDate($fromAccount, $date);
                $this->ensureConversionDate($source, $date);
                if ($selected['is_default']) {
                    $this->db->prepare('UPDATE funds SET is_default = 0 WHERE id = ?')->execute([$source]);
                    $replacement = 'General Fund (new)';
                    $check = $this->db->prepare('SELECT COUNT(*) FROM funds WHERE account_id = ? AND name = ?');
                    for ($suffix = 2; ; ++$suffix) {
                        $check->execute([$fromAccount, $replacement]);
                        if ((int) $check->fetchColumn() === 0) {
                            break;
                        }
                        $replacement = 'General Fund (new '.$suffix.')';
                    }
                    $this->db->prepare('INSERT INTO funds (name, account_id, is_default) VALUES (?, ?, 1)')->execute([$replacement, $fromAccount]);
                }
                $result = $this->createMoneyAccount($actor, $name, hash('sha256', 'conversion-account:'.$key), $type);
                $targetFund = $this->accountFund($result, null);
                $this->conversionEntry($actor, $fromAccount, $result, $source, $targetFund, $selected['balance'], $date, $key);
                $this->db->prepare('UPDATE funds SET active = 0 WHERE id = ?')->execute([$source]);
            } else {
                if ($destination === null || $destination === $source) {
                    throw new AccountingError('Choose a different destination account.', 0, null, 'destination');
                }
                $this->moneyAccount($source);
                $this->moneyAccount($destination);
                $this->ensureAccountConversionDate($source, $date);
                $duplicate = $this->db->prepare('SELECT COUNT(*) FROM funds WHERE account_id = ? AND name = ?');
                $duplicate->execute([$destination, $name]);
                if ((int) $duplicate->fetchColumn() !== 0) {
                    throw new AccountingError('This account already has a fund with that name.', 0, null, 'name');
                }
                $this->db->prepare('INSERT INTO funds (name, account_id, created_by) VALUES (?, ?, ?)')->execute([$name, $destination, $actor]);
                $result = (int) $this->db->lastInsertId();
                foreach ($funds as $fund) {
                    if ($fund['account_id'] !== $source) {
                        continue;
                    }
                    $this->ensureConversionDate($fund['id'], $date);
                    if (!$fund['empty']) {
                        if (!$fund['active']) {
                            throw new AccountingError('Restore any archived fund with a balance before converting this account.');
                        }
                        $this->conversionEntry($actor, $source, $destination, $fund['id'], $result, $fund['balance'], $date, hash('sha256', $key.':'.$fund['id']));
                    }
                }
                foreach ($this->moneyAccounts() as $account) {
                    if ((int) $account['id'] === $source && !BigDecimal::of((string) $account['balance'])->isZero()) {
                        throw new AccountingError('This account does not reconcile with its funds.');
                    }
                }
                $this->db->prepare('UPDATE accounts SET active = 0 WHERE id = ?')->execute([$source]);
            }
            $this->db->prepare('INSERT INTO money_conversions (kind, source_id, result_id, request_key, request_digest, created_by) VALUES (?, ?, ?, ?, ?, ?)')->execute([$kind, $source, $result, $key, $digest, $actor]);
            Database::audit($this->db, $actor, 'money.converted', ['kind' => $kind, 'source' => $source, 'result' => $result]);
            return $result;
        }, true);
    }

    private function ensureConversionDate(int $fund, string $date): void
    {
        $latest = $this->db->prepare('SELECT MAX(transfer_date) FROM fund_transfers WHERE from_fund_id = ? OR to_fund_id = ?');
        $latest->execute([$fund, $fund]);
        $lastDate = $latest->fetchColumn();
        if (is_string($lastDate) && $date < $lastDate) {
            throw new AccountingError('Choose a date on or after the latest fund activity.', 0, null, 'date');
        }

    }

    private function ensureAccountConversionDate(int $account, string $date): void
    {
        $latest = $this->db->prepare("SELECT MAX(j.entry_date) FROM journals j JOIN journal_lines l ON l.journal_id = j.id WHERE j.status = 'posted' AND l.account_id = ?");
        $latest->execute([$account]);
        $lastDate = $latest->fetchColumn();
        if (is_string($lastDate) && $date < $lastDate) {
            throw new AccountingError('Choose a date on or after the latest account activity.', 0, null, 'date');
        }
    }

    private function conversionEntry(int $actor, int $from, int $to, int $fromFund, int $toFund, string $balance, string $date, string $key): void
    {
        $amount = BigDecimal::of($balance);
        if ($amount->isZero()) {
            return;
        }
        $base = $this->company()['base_currency'];
        $lines = $this->normalLines([
            ['account' => $from, 'side' => $amount->isPositive() ? 'credit' : 'debit', 'currency' => $base, 'amount' => (string) $amount->abs(), 'rate' => '1'],
            ['account' => $to, 'side' => $amount->isPositive() ? 'debit' : 'credit', 'currency' => $base, 'amount' => (string) $amount->abs(), 'rate' => '1'],
        ]);
        $journal = $this->createPosted($actor, $date, 'Account and fund conversion', 'normal', hash('sha256', 'conversion-entry:'.$key), $this->digest([$from, $to, $fromFund, $toFund, $balance, $date]), $lines, ['conversion' => true]);
        $allocation = $this->db->prepare('UPDATE journal_account_funds SET fund_id = ? WHERE journal_id = ? AND account_id = ?');
        $allocation->execute([$fromFund, $journal, $from]);
        $allocation->execute([$toFund, $journal, $to]);
    }

    public function transferFunds(int $actor, int $from, int $to, string $date, string $description, string $amount, string $key): int
    {
        return $this->write($actor, function () use ($actor, $from, $to, $date, $description, $amount, $key): int {
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 7) {
                throw new AccountingError('Fund transfers need a database update.');
            }
            $this->key($key);
            $digest = $this->digest([$from, $to, $date, $description, $amount]);
            $existing = $this->db->prepare('SELECT id, created_by, request_digest FROM fund_transfers WHERE request_key = ?');
            $existing->execute([$key]);
            $row = $existing->fetch();
            if ($row) {
                if ((int) $row['created_by'] !== $actor || !hash_equals($row['request_digest'], $digest)) {
                    throw new AccountingError('This request was already used for a different transfer.');
                }
                return (int) $row['id'];
            }
            Amounts::date($date);
            Amounts::money($amount, $this->company()['base_currency']);
            if ($from === $to) {
                throw new AccountingError('Choose a different destination fund.', 0, null, 'to_fund');
            }
            if (trim($description) === '' || mb_strlen($description) > 255) {
                throw new AccountingError('Enter a description of up to 255 characters.', 0, null, 'description');
            }
            $funds = $this->db->prepare('SELECT COUNT(*) FROM funds WHERE id IN (?, ?) AND active = 1');
            $funds->execute([$from, $to]);
            if ((int) $funds->fetchColumn() !== 2) {
                throw new AccountingError('Choose two active funds.');
            }
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 8) {
                $owners = $this->db->prepare('SELECT DISTINCT account_id FROM funds WHERE id IN (?, ?)');
                $owners->execute([$from, $to]);
                $accounts = $owners->fetchAll(PDO::FETCH_COLUMN);
                if (count($accounts) !== 1 || $accounts[0] === null) {
                    throw new AccountingError('Choose funds in the same account. Use an account transfer to move money between accounts.', 0, null, 'to_fund');
                }
                $this->moneyAccount((int) $accounts[0]);
            }
            $period = $this->db->prepare('SELECT id FROM periods WHERE locked = 1 AND start_date <= ? AND end_date >= ?');
            $period->execute([$date, $date]);
            if ($period->fetchColumn()) {
                throw new AccountingError('The accounting period is locked.');
            }
            $this->db->prepare('INSERT INTO fund_transfers (transfer_date, from_fund_id, to_fund_id, amount, description, request_key, request_digest, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')->execute([$date, $from, $to, $amount, trim($description), $key, $digest, $actor]);
            $id = (int) $this->db->lastInsertId();
            Database::audit($this->db, $actor, 'fund.transferred', ['transfer' => $id, 'from' => $from, 'to' => $to, 'amount' => $amount]);
            return $id;
        });
    }

    public function recordMoney(int $actor, string $kind, int $accountId, int $otherId, string $date, string $description, string $amount, string $key, ?int $fund = null, ?int $toFund = null): int
    {
        return $this->write($actor, function () use ($actor, $kind, $accountId, $otherId, $date, $description, $amount, $key, $fund, $toFund): int {
            $user = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $user->execute([$actor]);
            return $this->recordMoneyLocked($actor, $kind, $accountId, $otherId, $date, $description, $amount, $key, $fund, $toFund, $user->fetchColumn() === 'data_entry');
        }, false, in_array($kind, ['in', 'out'], true) && $toFund === null);
    }

    public function recordFundLeadExpense(int $actor, int $fundId, int $accountId, int $categoryId, string $date, string $description, string $amount, string $key): int
    {
        return $this->write($actor, function () use ($actor, $fundId, $accountId, $categoryId, $date, $description, $amount, $key): int {
            $assignment = $this->db->prepare('SELECT f.account_id FROM user_fund_access access JOIN funds f ON f.id = access.fund_id WHERE access.user_id = ? AND access.fund_id = ? AND access.can_create_expense = 1 AND f.active = 1 FOR UPDATE');
            $assignment->execute([$actor, $fundId]);
            $assignedAccount = $assignment->fetchColumn();
            if ($assignedAccount === false || (int) $assignedAccount !== $accountId) {
                throw new AccountingError('You do not have permission to record expenses for this fund.');
            }
            $category = $this->db->prepare("SELECT category, code FROM accounts WHERE id = ? AND active = 1 AND is_group = 0");
            $category->execute([$categoryId]);
            $row = $category->fetch();
            if (!$row || $row['category'] !== 'expense' || in_array($row['code'], ['5100', '5200', '5300'], true)) {
                throw new AccountingError('Choose an available expense category.');
            }
            return $this->recordMoneyLocked($actor, 'out', $accountId, $categoryId, $date, $description, $amount, $key, $fundId, null, true);
        }, fundLead: true);
    }

    private function recordMoneyLocked(int $actor, string $kind, int $accountId, int $otherId, string $date, string $description, string $amount, string $key, ?int $fund, ?int $toFund, bool $entryOnly = false): int
    {
        $digestData = ['money', $kind, $accountId, $otherId, $date, $description, $amount];
        if ($fund !== null) {
            $digestData[] = $fund;
        }
        if ($toFund !== null) {
            $digestData[] = $toFund;
        }
        $digest = $this->digest($digestData);
        $existing = $this->existing($key, $actor, $digest);
        if ($existing !== null) {
            return (int) $existing['id'];
        }
        if (!in_array($kind, ['in', 'out', 'transfer', 'opening'], true) || $accountId === $otherId) {
            throw new AccountingError('Choose different accounts.', 0, null, 'other');
        }
        if (trim($description) === '' || mb_strlen($description) > 255) {
            throw new AccountingError('Enter a description of up to 255 characters.', 0, null, 'description');
        }
        if ($fund !== null) {
            $active = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 7 ? ' AND active = 1' : '';
            $statement = $this->db->prepare('SELECT id FROM funds WHERE id = ?'.$active);
            $statement->execute([$fund]);
            if (!$statement->fetchColumn()) {
                throw new AccountingError('Choose an active fund.', 0, null, 'fund');
            }
        }
        $statement = $this->db->prepare('SELECT COUNT(*) FROM money_accounts WHERE account_id = ?');
        $statement->execute([$accountId]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new AccountingError('Choose a money account.', 0, null, 'account');
        }
        $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($version >= 8) {
            $fund = $this->accountFund($accountId, $fund);
        }
        if ($kind === 'opening') {
            $this->ensureNoOpening($accountId, $fund, $version);
        }
        $other = $this->account($otherId);
        if ($entryOnly && in_array($other['code'], ['4100', '4200', '5100', '5200', '5300'], true)) {
            throw new AccountingError('Choose an appropriate active category for this transaction.', field: 'other');
        }
        if ($kind === 'transfer') {
            $destination = $this->db->prepare('SELECT COUNT(*) FROM money_accounts WHERE account_id = ?');
            $destination->execute([$otherId]);
            if ((int) $destination->fetchColumn() !== 1) {
                throw new AccountingError('Choose another money account.');
            }

            if ($version >= 8) {
                $toFund = $this->accountFund($otherId, $toFund, 'to_fund');
            }
        } elseif ($other['category'] !== match ($kind) {
            'in' => 'income', 'out' => 'expense', 'opening' => 'equity'
        } || $other['currency'] !== null) {
            throw new AccountingError('Choose an appropriate active category for this transaction.', 0, null, 'other');
        }
        $currency = $this->company()['base_currency'];
        $input = [
            ['account' => $accountId, 'side' => in_array($kind, ['in', 'opening'], true) ? 'debit' : 'credit', 'currency' => $currency, 'amount' => $amount, 'rate' => '1'],
            ['account' => $otherId, 'side' => in_array($kind, ['in', 'opening'], true) ? 'credit' : 'debit', 'currency' => $currency, 'amount' => $amount, 'rate' => '1'],
        ];
        $journal = $this->createPosted($actor, $date, trim($description), 'normal', $key, $digest, $this->normalLines($input), ['money_workflow' => $kind, 'fund' => $fund], backdatedMoneyAccounts: $kind === 'opening' || $entryOnly ? [$accountId] : []);
        if ($fund !== null) {
            $this->db->prepare('INSERT INTO journal_funds (journal_id, fund_id) VALUES (?, ?)')->execute([$journal, $fund]);
        }
        if ($version >= 8) {
            $allocation = $this->db->prepare('UPDATE journal_account_funds SET fund_id = ? WHERE journal_id = ? AND account_id = ?');
            $allocation->execute([$fund, $journal, $accountId]);
            if ($kind === 'transfer') {
                $allocation->execute([$toFund, $journal, $otherId]);
            }
        }
        return $journal;
    }

    private function ensureNoOpening(int $account, ?int $fund, int $version): void
    {
        $fundJoin = $version >= 8 ? ' JOIN journal_account_funds af ON af.journal_id = j.id AND af.account_id = l.account_id AND af.fund_id = ?' : '';
        $opening = $this->db->prepare("SELECT COUNT(*) FROM journal_lines l JOIN journals j ON j.id = l.journal_id $fundJoin
            WHERE l.account_id = ? AND j.status = 'posted'
            AND NOT EXISTS (SELECT 1 FROM journals r WHERE r.reversal_of = j.id AND r.status = 'posted')
            AND EXISTS (SELECT 1 FROM audit_events a WHERE a.action = 'journal.normal'
                AND JSON_UNQUOTE(JSON_EXTRACT(a.details, '$.money_workflow')) = 'opening'
                AND CAST(JSON_UNQUOTE(JSON_EXTRACT(a.details, '$.journal')) AS UNSIGNED) = j.id)");
        $opening->execute($version >= 8 ? [$fund, $account] : [$account]);
        if ((int) $opening->fetchColumn() !== 0) {
            throw new AccountingError('A starting balance has already been recorded for this fund. Reverse it before replacing it.');
        }
    }

    /** @param list<array{kind: string, account: int, fund: int, other: int, date: string, description: string, amount: string}> $rows */
    public function recordMoneyBatch(int $actor, array $rows, string $key): int
    {
        return $this->write($actor, function () use ($actor, $rows, $key): int {
            $this->key($key);
            if (count($rows) < 1 || count($rows) > 100) {
                throw new AccountingError('Enter between 1 and 100 transactions.');
            }
            $digest = $this->digest($rows);
            $existing = $this->db->prepare('SELECT id, created_by, request_digest FROM money_batches WHERE request_key = ?');
            $existing->execute([$key]);
            $batch = $existing->fetch();
            if ($batch) {
                if ((int) $batch['created_by'] !== $actor || !hash_equals($batch['request_digest'], $digest)) {
                    throw new AccountingError('This batch request was already used for different entries.');
                }
                return (int) $batch['id'];
            }
            $order = array_keys($rows);
            usort($order, static fn (int $a, int $b): int => [$rows[$a]['date'], $a] <=> [$rows[$b]['date'], $b]);
            foreach ($order as $index) {
                $row = $rows[$index];
                try {
                    if (!in_array($row['kind'], ['in', 'out'], true)) {
                        throw new AccountingError('Choose money in or money out.', 0, null, 'kind');
                    }
                    $this->recordMoneyLocked($actor, $row['kind'], $row['account'], $row['other'], $row['date'], $row['description'], $row['amount'], hash('sha256', 'batch:'.$key.':'.$index), $row['fund'], null);
                } catch (AccountingError $e) {
                    throw new AccountingError('Row '.($index + 1).': '.$e->getMessage(), 0, $e, $e->field === null ? null : 'bulk-'.$index.'-'.$e->field);
                }
            }
            $this->db->prepare('INSERT INTO money_batches (request_key, request_digest, created_by, row_count) VALUES (?, ?, ?, ?)')->execute([$key, $digest, $actor, count($rows)]);
            $id = (int) $this->db->lastInsertId();
            Database::audit($this->db, $actor, 'money.batch', ['batch' => $id, 'count' => count($rows)]);
            return $id;
        });
    }

    /** @return list<array<string, mixed>> */
    public function invoices(): array
    {
        $this->requireSales();
        return $this->db->query('SELECT i.*, r.id AS reversal_id, COALESCE(SUM(l.amount), 0) AS total FROM invoices i JOIN invoice_lines l ON l.invoice_id = i.id LEFT JOIN journals r ON r.reversal_of = i.journal_id GROUP BY i.id, r.id ORDER BY i.id DESC LIMIT 500')->fetchAll();
    }

    /** @return array<string, mixed> */
    public function invoice(int $id): array
    {
        $this->requireSales();
        $statement = $this->db->prepare('SELECT i.*, r.id AS reversal_id FROM invoices i LEFT JOIN journals r ON r.reversal_of = i.journal_id WHERE i.id = ?');
        $statement->execute([$id]);
        $invoice = $statement->fetch();
        if (!$invoice) {
            throw new AccountingError('Invoice does not exist.');
        }
        $statement = $this->db->prepare('SELECT l.*, a.code, a.name FROM invoice_lines l JOIN accounts a ON a.id = l.income_account_id WHERE l.invoice_id = ? ORDER BY l.id');
        $statement->execute([$id]);
        $invoice['lines'] = $statement->fetchAll();
        $total = BigDecimal::zero();
        foreach ($invoice['lines'] as $line) {
            $total = $total->plus($line['amount']);
        }
        $invoice['total'] = (string) $total;
        return $invoice;
    }

    /** @param list<array{account: int, description: string, amount: string}> $lines */
    public function saveInvoice(int $actor, string $number, string $customer, string $date, string $due, int $receivable, array $lines, string $key, ?int $id = null): int
    {
        return $this->write($actor, function () use ($actor, $number, $customer, $date, $due, $receivable, $lines, $key, $id): int {
            $this->requireSales();
            $this->key($key);
            $digest = $this->digest([$number, $customer, $date, $due, $receivable, $lines]);
            if ($id === null) {
                $existing = $this->db->prepare('SELECT id, created_by, request_digest FROM invoices WHERE request_key = ?');
                $existing->execute([$key]);
                $row = $existing->fetch();
                if ($row) {
                    if ((int) $row['created_by'] !== $actor || !hash_equals($row['request_digest'], $digest)) {
                        throw new AccountingError('Request identifier was already used for different invoice data.');
                    }
                    return (int) $row['id'];
                }
            } elseif ($this->invoice($id)['journal_id'] !== null) {
                throw new AccountingError('Issued invoices cannot be edited.');
            }
            $number = trim($number);
            $customer = trim($customer);
            Amounts::date($date);
            Amounts::date($due);
            if ($number === '' || mb_strlen($number) > 64 || $customer === '' || mb_strlen($customer) > 160 || $due < $date) {
                throw new AccountingError('Provide an invoice number, customer, and a due date on or after the invoice date.');
            }
            $currency = $this->company()['base_currency'];
            $account = $this->account($receivable);
            if ($account['category'] !== 'asset' || ($account['currency'] !== null && $account['currency'] !== $currency)) {
                throw new AccountingError('Choose an active base-currency receivable asset account.');
            }
            if (count($lines) < 1 || count($lines) > 99) {
                throw new AccountingError('An invoice needs 1 to 99 lines.');
            }
            $total = BigDecimal::zero();
            foreach ($lines as $line) {
                $income = $this->account($line['account']);
                if ($income['category'] !== 'income' || $income['currency'] !== null || trim($line['description']) === '' || mb_strlen($line['description']) > 255) {
                    throw new AccountingError('Each invoice line needs a description and an active income account.');
                }
                $total = $total->plus(Amounts::money($line['amount'], $currency));
            }
            Amounts::money((string) $total, $currency);
            $duplicate = $this->db->prepare('SELECT id FROM invoices WHERE number = ? AND id <> ?');
            $duplicate->execute([$number, $id ?? 0]);
            if ($duplicate->fetchColumn()) {
                throw new AccountingError('Invoice number is already in use.');
            }
            if ($id === null) {
                $this->db->prepare('INSERT INTO invoices (number, customer, invoice_date, due_date, currency, receivable_account_id, request_key, request_digest, created_by) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')->execute([$number, $customer, $date, $due, $currency, $receivable, $key, $digest, $actor]);
                $id = (int) $this->db->lastInsertId();
            } else {
                $this->db->prepare('UPDATE invoices SET number = ?, customer = ?, invoice_date = ?, due_date = ?, receivable_account_id = ? WHERE id = ?')->execute([$number, $customer, $date, $due, $receivable, $id]);
                $this->db->prepare('DELETE FROM invoice_lines WHERE invoice_id = ?')->execute([$id]);
            }
            $insert = $this->db->prepare('INSERT INTO invoice_lines (invoice_id, income_account_id, description, amount) VALUES (?, ?, ?, ?)');
            foreach ($lines as $line) {
                $insert->execute([$id, $line['account'], trim($line['description']), $line['amount']]);
            }
            Database::audit($this->db, $actor, 'invoice.saved', ['invoice' => $id]);
            return $id;
        });
    }

    public function issueInvoice(int $actor, int $id): int
    {
        return $this->write($actor, function () use ($actor, $id): int {
            $this->requireSales();
            $invoice = $this->invoice($id);
            if ($invoice['journal_id'] !== null) {
                return (int) $invoice['journal_id'];
            }
            $currency = $this->company()['base_currency'];
            if ($currency !== $invoice['currency']) {
                throw new AccountingError('Invoice currency no longer matches the company base currency.');
            }
            $receivable = $this->account((int) $invoice['receivable_account_id']);
            if ($receivable['category'] !== 'asset' || ($receivable['currency'] !== null && $receivable['currency'] !== $currency)) {
                throw new AccountingError('Choose an active base-currency receivable asset account.');
            }
            $input = [['account' => (int) $invoice['receivable_account_id'], 'side' => 'debit', 'currency' => $currency, 'amount' => $invoice['total'], 'rate' => '1']];
            foreach ($invoice['lines'] as $line) {
                $account = $this->account((int) $line['income_account_id']);
                if ($account['category'] !== 'income' || $account['currency'] !== null) {
                    throw new AccountingError('Choose active income accounts for all invoice lines.');
                }
                $input[] = ['account' => (int) $line['income_account_id'], 'side' => 'credit', 'currency' => $currency, 'amount' => $line['amount'], 'rate' => '1'];
            }
            $lines = $this->normalLines($input);
            $key = bin2hex(random_bytes(32));
            $journal = $this->createPosted($actor, $invoice['invoice_date'], 'Invoice '.$invoice['number'], 'normal', $key, $this->digest(['invoice', $id]), $lines, ['invoice' => $id]);
            $this->db->prepare('UPDATE invoices SET journal_id = ? WHERE id = ?')->execute([$journal, $id]);
            Database::audit($this->db, $actor, 'invoice.issued', ['invoice' => $id, 'journal' => $journal]);
            return $journal;
        });
    }

    /** @param list<InputLine> $lines */
    public function draft(int $actor, string $date, string $description, array $lines, string $key, ?int $id = null, bool $post = false): int
    {
        return $this->write($actor, function () use ($actor, $date, $description, $lines, $key, $id, $post): int {
            $digest = $this->digest(['normal', $date, $description, $lines]);
            $existing = $this->existing($key, $actor, $digest);
            if ($id === null && $existing !== null) {
                if ($post && $existing['status'] === 'draft') {
                    $this->validatePosting($date, $this->normalLines($lines));
                    $this->markPosted($actor, (int) $existing['id']);
                }
                return (int) $existing['id'];
            }
            $normalized = $this->normalLines($lines);
            Amounts::date($date);
            if (trim($description) === '' || mb_strlen($description) > 255) {
                throw new AccountingError('Provide a journal description up to 255 characters.');
            }
            if ($post) {
                $this->validatePosting($date, $normalized);
            }
            if ($id === null) {
                $this->db->prepare('INSERT INTO journals (entry_date, description, request_key, request_digest, created_by) VALUES (?, ?, ?, ?, ?)')->execute([$date, $description, $key, $digest, $actor]);
                $id = (int) $this->db->lastInsertId();
            } else {
                $journal = $this->journal($id);
                if ($journal['status'] !== 'draft' || $journal['kind'] !== 'normal') {
                    throw new AccountingError('Only ordinary drafts can be edited.');
                }
                $this->db->prepare('UPDATE journals SET entry_date = ?, description = ? WHERE id = ?')->execute([$date, $description, $id]);
                $this->db->prepare('DELETE FROM journal_lines WHERE journal_id = ?')->execute([$id]);
            }
            $this->insertLines($id, $normalized);
            Database::audit($this->db, $actor, 'journal.drafted', ['journal' => $id]);
            if ($post) {
                $this->markPosted($actor, $id);
            }
            return $id;
        });
    }

    /** @return array<string, mixed> */
    public function journal(int $id): array
    {
        $statement = $this->db->prepare('SELECT * FROM journals WHERE id = ?');
        $statement->execute([$id]);
        $journal = $statement->fetch();
        if (!$journal) {
            throw new AccountingError('Journal does not exist.');
        }
        $statement = $this->db->prepare('SELECT l.*, a.code, a.name FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE journal_id = ? ORDER BY l.id');
        $statement->execute([$id]);
        $journal['lines'] = $statement->fetchAll();
        return $journal;
    }

    /** @param list<Line> $lines */
    private function insertLines(int $id, array $lines): void
    {
        $insert = $this->db->prepare('INSERT INTO journal_lines (journal_id, account_id, side, currency, amount, rate, base_amount, position_delta) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
        foreach ($lines as $line) {
            $insert->execute([$id, $line['account'], $line['side'], $line['currency'], $line['amount'], $line['rate'], $line['base'], $line['delta']]);
        }
    }

    /** @param list<Line> $lines
     * @param list<int> $backdatedMoneyAccounts
     */
    private function validatePosting(string $date, array $lines, array $backdatedMoneyAccounts = []): void
    {
        Amounts::date($date);
        $statement = $this->db->prepare('SELECT id FROM periods WHERE locked = 1 AND start_date <= ? AND end_date >= ?');
        $statement->execute([$date, $date]);
        if ($statement->fetchColumn()) {
            throw new AccountingError('The accounting period is locked.');
        }
        $total = BigDecimal::zero();
        $debits = BigDecimal::zero();
        foreach ($lines as $line) {
            $account = $this->account($line['account']);
            $base = Amounts::money($line['base'], $this->company()['base_currency'], false);
            if ($base->isNegative()) {
                throw new AccountingError('Base amount must not be negative.');
            }
            $total = $total->plus($line['side'] === 'debit' ? $base : $base->negated());
            if ($line['side'] === 'debit') {
                $debits = $debits->plus($base);
            }
            if ($account['currency'] !== null && !(in_array($line['account'], $backdatedMoneyAccounts, true) && $account['currency'] === $this->company()['base_currency'])) {
                $last = $this->db->prepare("SELECT MAX(j.entry_date) FROM journal_lines l JOIN journals j ON j.id = l.journal_id WHERE l.account_id = ? AND j.status = 'posted'");
                $last->execute([$line['account']]);
                $latest = $last->fetchColumn();
                if (is_string($latest) && $date < $latest) {
                    throw new AccountingError('Currency-position accounts require chronological posting.');
                }
            }
        }
        if (count($lines) < 2 || !$debits->isPositive() || !$total->isZero()) {
            throw new AccountingError('Base-currency debits and credits must balance exactly. Add an explicit rounding/FX line if needed.');
        }
    }

    public function post(int $actor, int $id): void
    {
        $this->write($actor, function () use ($actor, $id): void {
            $journal = $this->journal($id);
            if ($journal['status'] === 'posted') {
                return;
            }
            /** @var list<InputLine> $input */
            $input = [];
            foreach ($journal['lines'] as $line) {
                $input[] = ['account' => (int) $line['account_id'], 'side' => $line['side'], 'currency' => $line['currency'], 'amount' => $line['amount'], 'rate' => $line['rate']];
            }
            $lines = $this->normalLines($input);
            $this->validatePosting($journal['entry_date'], $lines);
            $this->markPosted($actor, $id);
        });
    }

    private function markPosted(int $actor, int $id): void
    {
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 8) {
            $accounts = $this->db->prepare('SELECT DISTINCT l.account_id FROM journal_lines l JOIN money_accounts m ON m.account_id = l.account_id WHERE l.journal_id = ?');
            $accounts->execute([$id]);
            $insert = $this->db->prepare('INSERT INTO journal_account_funds (journal_id, account_id, fund_id) VALUES (?, ?, ?)');
            foreach ($accounts->fetchAll(PDO::FETCH_COLUMN) as $account) {
                $insert->execute([$id, $account, $this->accountFund((int) $account, null)]);
            }
        }
        $this->db->prepare("UPDATE journals SET status = 'posted', posted_by = ?, posted_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$actor, $id]);
        Database::audit($this->db, $actor, 'journal.posted', ['journal' => $id]);
    }

    /** @param list<Line> $lines
     * @param array<string, mixed> $details
     * @param list<int> $backdatedMoneyAccounts
     */
    private function createPosted(int $actor, string $date, string $description, string $kind, string $key, string $digest, array $lines, array $details, ?int $reversal = null, array $backdatedMoneyAccounts = []): int
    {
        $this->validatePosting($date, $lines, $backdatedMoneyAccounts);
        $this->db->prepare('INSERT INTO journals (entry_date, description, kind, request_key, request_digest, reversal_of, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$date, $description, $kind, $key, $digest, $reversal, $actor]);
        $id = (int) $this->db->lastInsertId();
        $this->insertLines($id, $lines);
        $this->markPosted($actor, $id);
        Database::audit($this->db, $actor, 'journal.'.$kind, ['journal' => $id] + $details);
        return $id;
    }

    public function reverse(int $actor, int $id, string $date, string $key, bool $backdateMoney = false): int
    {
        return $this->write($actor, function () use ($actor, $id, $date, $key, $backdateMoney): int {
            $digest = $this->digest(['reversal', $id, $date]);
            $existing = $this->existing($key, $actor, $digest);
            if ($existing !== null) {
                return (int) $existing['id'];
            }
            $journal = $this->journal($id);
            if ($journal['status'] !== 'posted' || $journal['kind'] === 'reversal' || $date < $journal['entry_date']) {
                throw new AccountingError('Reverse a posted, non-reversal journal on or after its posting date.');
            }
            $already = $this->db->prepare('SELECT id FROM journals WHERE reversal_of = ?');
            $already->execute([$id]);
            if ($already->fetchColumn()) {
                throw new AccountingError('Journal has already been reversed.');
            }
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 7) {
                $fund = $this->db->prepare('SELECT f.active FROM journal_funds jf JOIN funds f ON f.id = jf.fund_id WHERE jf.journal_id = ?');
                $fund->execute([$id]);
                $fundActive = $fund->fetchColumn();
                if ($fundActive !== false && !(bool) $fundActive) {
                    throw new AccountingError('Restore the archived fund before reversing this entry.');
                }
            }
            $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($version >= 8) {
                $inactive = $this->db->prepare('SELECT COUNT(*) FROM journal_account_funds ja JOIN funds f ON f.id = ja.fund_id WHERE ja.journal_id = ? AND f.active = 0');
                $inactive->execute([$id]);
                if ((int) $inactive->fetchColumn() !== 0) {
                    throw new AccountingError('Restore the archived fund before reversing this entry.');
                }
            }
            $lines = [];
            $backdatedMoneyAccounts = [];
            $mergedCategories = $this->categoryMerges();
            foreach ($journal['lines'] as $line) {
                $originalAccount = (int) $line['account_id'];
                $effectiveAccount = $mergedCategories[$originalAccount] ?? $originalAccount;
                $account = $this->account($effectiveAccount);
                $baseMoneyAccount = false;
                if ($version >= 3 && $account['currency'] === $this->company()['base_currency']) {
                    $money = $this->db->prepare('SELECT 1 FROM money_accounts WHERE account_id = ?');
                    $money->execute([$line['account_id']]);
                    $baseMoneyAccount = (bool) $money->fetchColumn();
                }
                if ($baseMoneyAccount && $backdateMoney) {
                    $backdatedMoneyAccounts[] = (int) $line['account_id'];
                }
                if ($account['currency'] !== null && !$baseMoneyAccount) {
                    $later = $this->db->prepare("SELECT COUNT(*) FROM journal_lines l JOIN journals j ON j.id = l.journal_id LEFT JOIN journals r ON r.reversal_of = j.id WHERE l.account_id = ? AND j.status = 'posted' AND j.kind <> 'reversal' AND r.id IS NULL AND j.id > ?");
                    $later->execute([$line['account_id'], $id]);
                    if ((int) $later->fetchColumn() > 0) {
                        throw new AccountingError('Reverse later currency-position activity first to preserve carrying values.');
                    }
                }
                $lines[] = [
                    'account' => $effectiveAccount, 'side' => $line['side'] === 'debit' ? 'credit' : 'debit',
                    'currency' => $line['currency'], 'amount' => $line['amount'], 'rate' => $line['rate'],
                    'base' => $line['base_amount'], 'delta' => (string) BigDecimal::of($line['position_delta'])->negated(),
                ];
            }
            $reversal = $this->createPosted($actor, $date, 'Reversal: '.$id, 'reversal', $key, $digest, $lines, ['original' => $id], $id, $backdatedMoneyAccounts);
            if ($version >= 8) {
                $this->db->prepare('UPDATE journal_account_funds target JOIN journal_account_funds source ON source.account_id = target.account_id AND source.journal_id = ? SET target.fund_id = source.fund_id WHERE target.journal_id = ?')->execute([$id, $reversal]);
            }
            return $reversal;
        });
    }

    /** @return array<string, mixed> */
    public function correctionTarget(string $type, int $id): array
    {
        if ($type === 'fund_transfer') {
            $query = $this->db->prepare('SELECT * FROM fund_transfers WHERE id = ?');
            $query->execute([$id]);
            $transfer = $query->fetch();
            if (!$transfer) {
                throw new AccountingError('The fund transfer was not found.');
            }
            $reversal = $this->db->prepare("SELECT 1 FROM correction_requests WHERE target_type = 'fund_transfer' AND status = 'approved' AND reversal_id = ?");
            $reversal->execute([$id]);
            if ($reversal->fetchColumn()) {
                throw new AccountingError('A correction reversal cannot itself be corrected.');
            }
            return $transfer;
        }
        if ($type !== 'journal') {
            throw new AccountingError('Choose a valid entry to correct.');
        }
        $journal = $this->journal($id);
        $reversed = $this->db->prepare("SELECT 1 FROM journals WHERE reversal_of = ? AND status = 'posted'");
        $reversed->execute([$id]);
        $invoice = $this->db->prepare('SELECT 1 FROM invoices WHERE journal_id = ?');
        $invoice->execute([$id]);
        $conversion = $this->db->prepare("SELECT 1 FROM audit_events WHERE action = 'journal.normal' AND JSON_EXTRACT(details, '$.conversion') = true AND CAST(JSON_UNQUOTE(JSON_EXTRACT(details, '$.journal')) AS UNSIGNED) = ?");
        $conversion->execute([$id]);
        if ($journal['status'] !== 'posted' || $journal['kind'] !== 'normal' || $reversed->fetchColumn() || $invoice->fetchColumn() || $conversion->fetchColumn()) {
            throw new AccountingError('This entry cannot be corrected here. Reversed entries, invoice postings, conversions, and FX entries require their original workflow.');
        }
        $opening = $this->db->prepare("SELECT 1 FROM audit_events WHERE action = 'journal.normal' AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.money_workflow')) = 'opening' AND CAST(JSON_UNQUOTE(JSON_EXTRACT(details, '$.journal')) AS UNSIGNED) = ?");
        $opening->execute([$id]);
        $journal['is_opening'] = (bool) $opening->fetchColumn();
        $allocations = $this->db->prepare('SELECT account_id, fund_id FROM journal_account_funds WHERE journal_id = ?');
        $allocations->execute([$id]);
        $funds = $allocations->fetchAll(PDO::FETCH_KEY_PAIR);
        $mergedCategories = $this->categoryMerges();
        foreach ($journal['lines'] as &$line) {
            $line['fund_id'] = $funds[$line['account_id']] ?? null;
            $originalAccount = (int) $line['account_id'];
            $line['account_id'] = $mergedCategories[$originalAccount] ?? $originalAccount;
            $account = $this->account((int) $line['account_id']);
            $line['name'] = $account['name'];
            $line['code'] = $account['code'];
            $line['category'] = $account['category'];
            $line['is_money'] = $line['fund_id'] !== null;
            if ($line['currency'] !== $this->company()['base_currency'] || ($account['currency'] !== null && !$line['is_money'])) {
                throw new AccountingError('Foreign currency and other currency-position entries cannot be corrected here.');
            }
        }
        unset($line);
        if (count($journal['lines']) !== 2 || count($funds) < 1 || count($funds) > 2
            || $journal['lines'][0]['side'] === $journal['lines'][1]['side']) {
            throw new AccountingError('Only two-line money entries can be corrected here.');
        }
        return $journal;
    }

    /** @param array<string, mixed> $proposal
     * @return array{lines: list<Line>, funds: array<int, int>}
     */
    private function correctionLines(array $proposal): array
    {
        if (!isset($proposal['lines']) || !is_array($proposal['lines'])) {
            throw new AccountingError('Provide the corrected journal lines.');
        }
        $input = [];
        $funds = [];
        $money = $this->db->query('SELECT account_id FROM money_accounts')->fetchAll(PDO::FETCH_COLUMN);
        $money = array_map('intval', $money);
        foreach ($proposal['lines'] as $line) {
            if (!is_array($line) || !isset($line['account'], $line['side'], $line['currency'], $line['amount'], $line['rate'])
                || !is_int($line['account']) || !is_string($line['side']) || !is_string($line['currency'])
                || !is_string($line['amount']) || !is_string($line['rate'])) {
                throw new AccountingError('Provide valid corrected journal lines.');
            }
            $input[] = ['account' => $line['account'], 'side' => $line['side'], 'currency' => $line['currency'], 'amount' => $line['amount'], 'rate' => $line['rate']];
            if (in_array($line['account'], $money, true)) {
                if (!isset($line['fund']) || !is_int($line['fund'])) {
                    throw new AccountingError('Choose a fund for each money account.');
                }
                $fund = $this->accountFund($line['account'], $line['fund']);
                if (isset($funds[$line['account']]) && $funds[$line['account']] !== $fund) {
                    throw new AccountingError('Lines for the same money account must use the same fund.');
                }
                $funds[$line['account']] = $fund;
            }
        }
        $lines = $this->normalLines($input);
        $this->validatePosting($proposal['date'], $lines, array_keys($funds));
        return ['lines' => $lines, 'funds' => $funds];
    }

    /** @param array<string, mixed> $proposal */
    private function validateCorrection(string $type, int $target, array $proposal): void
    {
        $original = $this->correctionTarget($type, $target);
        if (!isset($proposal['date'], $proposal['description']) || !is_string($proposal['date']) || !is_string($proposal['description'])
            || trim($proposal['description']) === '' || mb_strlen($proposal['description']) > 255) {
            throw new AccountingError('Enter the corrected date and description.');
        }
        Amounts::date($proposal['date']);
        if ($type === 'journal') {
            if (!isset($proposal['lines']) || !is_array($proposal['lines']) || count($proposal['lines']) !== 2) {
                throw new AccountingError('Provide both corrected journal lines.');
            }
            $moneyAccounts = array_map('intval', $this->db->query('SELECT account_id FROM money_accounts')->fetchAll(PDO::FETCH_COLUMN));
            $seenMoney = [];
            foreach (array_values($proposal['lines']) as $index => $line) {
                if (!is_array($line) || !isset($line['account'], $line['side'], $line['currency'], $line['rate']) || !is_int($line['account'])) {
                    throw new AccountingError('Provide valid corrected journal lines.');
                }
                $account = $this->account($line['account']);
                $wasMoney = $original['lines'][$index]['is_money'];
                if ($line['side'] !== $original['lines'][$index]['side'] || $line['currency'] !== $this->company()['base_currency']
                    || $line['rate'] !== '1' || in_array($line['account'], $moneyAccounts, true) !== $wasMoney
                    || (!$wasMoney && ($account['category'] !== $original['lines'][$index]['category'] || $account['currency'] !== null))) {
                    throw new AccountingError('A correction must keep the original entry type and use compatible accounts.');
                }
                if ($wasMoney) {
                    $this->moneyAccount($line['account']);
                    if (in_array($line['account'], $seenMoney, true)) {
                        throw new AccountingError('Choose different money accounts.');
                    }
                    $seenMoney[] = $line['account'];
                }
            }
            $this->correctionLines($proposal);
            return;
        }
        if (!isset($proposal['from'], $proposal['to'], $proposal['amount']) || !is_int($proposal['from']) || !is_int($proposal['to']) || !is_string($proposal['amount'])
            || $proposal['from'] === $proposal['to']) {
            throw new AccountingError('Choose two different funds and an amount.');
        }
        Amounts::money($proposal['amount'], $this->company()['base_currency']);
        $funds = $this->db->prepare('SELECT id, account_id FROM funds WHERE id IN (?, ?) AND active = 1');
        $funds->execute([$proposal['from'], $proposal['to']]);
        $owners = $funds->fetchAll(PDO::FETCH_KEY_PAIR);
        if (count($owners) !== 2 || $owners[$proposal['from']] === null || $owners[$proposal['from']] !== $owners[$proposal['to']]) {
            throw new AccountingError('Choose active funds in the same account.');
        }
        $this->moneyAccount((int) $owners[$proposal['from']]);
        $period = $this->db->prepare('SELECT 1 FROM periods WHERE locked = 1 AND start_date <= ? AND end_date >= ?');
        $period->execute([$proposal['date'], $proposal['date']]);
        if ($period->fetchColumn()) {
            throw new AccountingError('The accounting period is locked.');
        }
    }

    /** @param array<string, mixed> $proposal */
    public function requestCorrection(int $actor, string $type, int $target, array $proposal, string $reason, string $key): int
    {
        return $this->write($actor, function () use ($actor, $type, $target, $proposal, $reason, $key): int {
            $this->key($key);
            if (trim($reason) === '' || mb_strlen($reason) > 500) {
                throw new AccountingError('Explain the correction in up to 500 characters.');
            }
            $digest = $this->digest([$type, $target, $proposal, $reason]);
            $existing = $this->db->prepare('SELECT id, requested_by, request_digest FROM correction_requests WHERE request_key = ?');
            $existing->execute([$key]);
            if ($row = $existing->fetch()) {
                if ((int) $row['requested_by'] !== $actor || !hash_equals($row['request_digest'], $digest)) {
                    throw new AccountingError('This request identifier was used for different data.');
                }
                return (int) $row['id'];
            }
            if (!(bool) ($this->company()['corrections_enabled'] ?? false)) {
                throw new AccountingError('Correction requests are disabled in Administration.');
            }
            $prior = $this->db->prepare("SELECT 1 FROM correction_requests WHERE target_type = ? AND target_id = ? AND status IN ('pending', 'approved')");
            $prior->execute([$type, $target]);
            if ($prior->fetchColumn()) {
                throw new AccountingError('This entry already has a pending or approved correction.');
            }
            $this->validateCorrection($type, $target, $proposal);
            $insert = $this->db->prepare('INSERT INTO correction_requests (target_type, target_id, proposal, reason, request_key, request_digest, requested_by) VALUES (?, ?, ?, ?, ?, ?, ?)');
            $insert->execute([$type, $target, json_encode($proposal, JSON_THROW_ON_ERROR), trim($reason), $key, $digest, $actor]);
            $id = (int) $this->db->lastInsertId();
            Database::audit($this->db, $actor, 'correction.requested', ['correction' => $id, 'type' => $type, 'target' => $target]);
            return $id;
        });
    }

    public function reviewCorrection(int $actor, int $id, bool $approve): void
    {
        $this->write($actor, function () use ($actor, $id, $approve): void {
            $query = $this->db->prepare('SELECT * FROM correction_requests WHERE id = ?');
            $query->execute([$id]);
            $request = $query->fetch();
            if (!$request) {
                throw new AccountingError('The correction request was not found.');
            }
            if ((int) $request['requested_by'] === $actor) {
                throw new AccountingError('A different authorized user must review this correction.');
            }
            $status = $approve ? 'approved' : 'rejected';
            if ($request['status'] !== 'pending') {
                if ($request['status'] === $status && (int) $request['reviewed_by'] === $actor) {
                    return;
                }
                throw new AccountingError('This correction has already been reviewed.');
            }
            $reversal = null;
            $replacement = null;
            if ($approve) {
                $type = $request['target_type'];
                $target = (int) $request['target_id'];
                $proposal = json_decode($request['proposal'], true, 32, JSON_THROW_ON_ERROR);
                if (!is_array($proposal)) {
                    throw new \RuntimeException('Stored correction proposal is invalid.');
                }
                $this->validateCorrection($type, $target, $proposal);
                $original = $this->correctionTarget($type, $target);
                if ($type === 'journal') {
                    $reversal = $this->reverse($actor, $target, $original['entry_date'], hash('sha256', 'correction-reverse:'.$id), true);
                    $normalized = $this->correctionLines($proposal);
                    $details = ['correction' => $id, 'original' => $target];
                    if ($original['is_opening']) {
                        if (count($normalized['funds']) !== 1) {
                            throw new AccountingError('A starting balance must use one money account and fund.');
                        }
                        foreach ($normalized['funds'] as $account => $fund) {
                            $this->ensureNoOpening($account, $fund, 10);
                            $details['money_workflow'] = 'opening';
                            $details['fund'] = $fund;
                        }
                    }
                    $replacement = $this->createPosted($actor, $proposal['date'], trim($proposal['description']), 'normal', hash('sha256', 'correction-replace:'.$id), $this->digest(['correction', $id, $proposal]), $normalized['lines'], $details, backdatedMoneyAccounts: array_keys($normalized['funds']));
                    $allocate = $this->db->prepare('UPDATE journal_account_funds SET fund_id = ? WHERE journal_id = ? AND account_id = ?');
                    foreach ($normalized['funds'] as $account => $fund) {
                        $allocate->execute([$fund, $replacement, $account]);
                    }
                } else {
                    $reversal = $this->transferFunds($actor, (int) $original['to_fund_id'], (int) $original['from_fund_id'], $original['transfer_date'], 'Correction reversal: '.$target, (string) $original['amount'], hash('sha256', 'correction-reverse:'.$id));
                    $replacement = $this->transferFunds($actor, $proposal['from'], $proposal['to'], $proposal['date'], $proposal['description'], $proposal['amount'], hash('sha256', 'correction-replace:'.$id));
                }
            }
            $update = $this->db->prepare('UPDATE correction_requests SET status = ?, reviewed_by = ?, reviewed_at = CURRENT_TIMESTAMP, reversal_id = ?, replacement_id = ? WHERE id = ?');
            $update->execute([$status, $actor, $reversal, $replacement, $id]);
            Database::audit($this->db, $actor, 'correction.'.$status, ['correction' => $id, 'reversal' => $reversal, 'replacement' => $replacement]);
        });
    }

    /** @return array{quantity: string, carrying: string, fingerprint: string} */
    public function position(int $account): array
    {
        $statement = $this->db->prepare("SELECT COALESCE(SUM(l.position_delta), 0) AS quantity, COALESCE(SUM(CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END), 0) AS carrying, COALESCE(MAX(l.id), 0) AS last_line FROM journal_lines l JOIN journals j ON j.id = l.journal_id WHERE l.account_id = ? AND j.status = 'posted'");
        $statement->execute([$account]);
        $row = $statement->fetch();
        return ['quantity' => (string) $row['quantity'], 'carrying' => (string) $row['carrying'], 'fingerprint' => hash('sha256', $account.':'.$row['quantity'].':'.$row['carrying'].':'.$row['last_line'])];
    }

    /** @return Line */
    private function baseLine(int $account, BigDecimal $signed, string $base): array
    {
        return [
            'account' => $account, 'side' => $signed->isPositive() ? 'debit' : 'credit', 'currency' => $base,
            'amount' => (string) $signed->abs(), 'rate' => '1', 'base' => (string) $signed->abs(), 'delta' => (string) $signed,
        ];
    }

    /**
     * @return array{lines: list<Line>, fingerprint: string, quantity: string, carrying: string}
     */
    public function previewFx(string $kind, int $accountId, int $counterId, int $gainId, int $lossId, string $rateValue, string $quantityValue): array
    {
        if (!in_array($kind, ['fx_settlement', 'fx_revaluation'], true)) {
            throw new AccountingError('Invalid FX workflow.');
        }
        $account = $this->account($accountId);
        $base = $this->company()['base_currency'];
        if ($account['currency'] === null || $account['currency'] === $base) {
            throw new AccountingError('FX workflows require a foreign-currency monetary account.');
        }
        $gain = $this->account($gainId);
        $loss = $this->account($lossId);
        if ($gain['category'] !== 'income' || $loss['category'] !== 'expense' || $gain['currency'] !== null || $loss['currency'] !== null) {
            throw new AccountingError('Choose non-position income and expense accounts for FX gains and losses.');
        }
        $position = $this->position($accountId);
        $quantity = BigDecimal::of($position['quantity']);
        $carrying = BigDecimal::of($position['carrying']);
        if ($quantity->isZero() || ($account['category'] === 'asset' ? !$quantity->isPositive() : !$quantity->isNegative()) || (!$carrying->isZero() && $carrying->getSign() !== $quantity->getSign())) {
            throw new AccountingError('Account has no supported asset/liability position to adjust.');
        }
        $rate = Amounts::rate($rateValue);
        $lines = [];
        if ($kind === 'fx_revaluation') {
            $adjustment = Amounts::round($quantity->multipliedBy($rate), $base)->minus($carrying);
            if ($adjustment->isZero()) {
                throw new AccountingError('This rate produces no revaluation adjustment.');
            }
            $lines[] = ['account' => $accountId, 'side' => $adjustment->isPositive() ? 'debit' : 'credit', 'currency' => $account['currency'], 'amount' => '0', 'rate' => (string) $rate, 'base' => (string) $adjustment->abs(), 'delta' => '0'];
            $lines[] = $this->baseLine($adjustment->isPositive() ? $gainId : $lossId, $adjustment->negated(), $base);
        } else {
            $counter = $this->account($counterId);
            if ($counterId === $accountId || $counter['category'] !== 'asset' || ($counter['currency'] !== null && $counter['currency'] !== $base)) {
                throw new AccountingError('Settlement counter-account must be a base-currency asset account.');
            }
            $settled = Amounts::money($quantityValue, $account['currency']);
            if ($settled->isGreaterThan($quantity->abs())) {
                throw new AccountingError('Settlement exceeds the foreign-currency position.');
            }
            $scale = Amounts::currency($base)->getDefaultFractionDigits();
            $allocated = $settled->isEqualTo($quantity->abs()) ? $carrying : $carrying->toBigRational()->multipliedBy($settled)->dividedBy($quantity->abs())->toScale($scale, RoundingMode::HalfUp);
            $actual = Amounts::round($settled->multipliedBy($rate), $base);
            $signedActual = $quantity->isPositive() ? $actual : $actual->negated();
            $delta = $quantity->isPositive() ? $settled->negated() : $settled;
            $lines[] = ['account' => $accountId, 'side' => $quantity->isPositive() ? 'credit' : 'debit', 'currency' => $account['currency'], 'amount' => (string) $settled, 'rate' => (string) $rate, 'base' => (string) $allocated->abs(), 'delta' => (string) $delta];
            $lines[] = $this->baseLine($counterId, $signedActual, $base);
            $difference = $signedActual->minus($allocated);
            if (!$difference->isZero()) {
                $lines[] = $this->baseLine($difference->isPositive() ? $gainId : $lossId, $difference->negated(), $base);
            }
        }
        return ['lines' => $lines, 'fingerprint' => $position['fingerprint'], 'quantity' => $position['quantity'], 'carrying' => $position['carrying']];
    }

    public function fx(int $actor, string $date, string $kind, int $account, int $counter, int $gain, int $loss, string $rate, string $quantity, string $fingerprint, string $key): int
    {
        return $this->write($actor, function () use ($actor, $date, $kind, $account, $counter, $gain, $loss, $rate, $quantity, $fingerprint, $key): int {
            $digest = $this->digest([$kind, $date, $account, $counter, $gain, $loss, $rate, $quantity, $fingerprint]);
            $existing = $this->existing($key, $actor, $digest);
            if ($existing !== null) {
                return (int) $existing['id'];
            }
            $preview = $this->previewFx($kind, $account, $counter, $gain, $loss, $rate, $quantity);
            if (!hash_equals($preview['fingerprint'], $fingerprint)) {
                throw new AccountingError('Position changed since preview. Preview again before posting.');
            }
            return $this->createPosted($actor, $date, $kind.': account '.$account, $kind, $key, $digest, $preview['lines'], ['source_account' => $account, 'quantity' => $preview['quantity'], 'carrying' => $preview['carrying'], 'rate' => $rate]);
        });
    }
}
