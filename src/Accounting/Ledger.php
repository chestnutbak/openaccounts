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
 * @phpstan-type Company array{id: int, name: string, base_currency: string, locale: string, timezone: string, fiscal_start: string, sales_enabled?: int}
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
    private function write(int $actor, callable $operation, bool $admin = false): mixed
    {
        return Database::transaction($this->db, function () use ($actor, $operation, $admin): mixed {
            // One company lock serializes posting, FX positions, account changes, and period locks.
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $user = $this->db->prepare('SELECT role FROM users WHERE id = ?');
            $user->execute([$actor]);
            $role = $user->fetchColumn();
            if (!in_array($role, $admin ? ['admin'] : ['admin', 'accountant'], true)) {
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
        });
    }

    public function editAccount(int $actor, int $id, string $name, bool $active): void
    {
        $this->write($actor, function () use ($actor, $id, $name, $active): void {
            if (trim($name) === '' || mb_strlen($name) > 160) {
                throw new AccountingError('Provide an account name up to 160 characters.');
            }
            $statement = $this->db->prepare('SELECT id FROM accounts WHERE id = ?');
            $statement->execute([$id]);
            if (!$statement->fetchColumn()) {
                throw new AccountingError('Account does not exist.');
            }
            $this->db->prepare('UPDATE accounts SET name = ?, active = ? WHERE id = ?')->execute([trim($name), (int) $active, $id]);
            Database::audit($this->db, $actor, 'account.updated', ['account' => $id, 'active' => $active, 'name' => $name]);
        });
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
            Amounts::currency($currency);
            Amounts::date('2001-'.$fiscal);
            if ($name === '' || mb_strlen($name) > 160 || !in_array($timezone, \DateTimeZone::listIdentifiers(), true) || !preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/D', $locale) || strlen($locale) > 40) {
                throw new AccountingError('Invalid company settings.');
            }
            if ($currency !== $old['base_currency']) {
                $hasJournals = (int) $this->db->query('SELECT COUNT(*) FROM journals')->fetchColumn() > 0;
                $hasInvoices = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 2
                    && (int) $this->db->query('SELECT COUNT(*) FROM invoices')->fetchColumn() > 0;
                $hasMoneyAccounts = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 3
                    && (int) $this->db->query('SELECT COUNT(*) FROM money_accounts')->fetchColumn() > 0;
                if ($hasJournals || $hasInvoices || $hasMoneyAccounts) {
                    throw new AccountingError('Base currency cannot change once journals or invoices exist or money accounts are created.');
                }
            }
            $this->db->prepare('UPDATE company SET name = ?, base_currency = ?, locale = ?, timezone = ?, fiscal_start = ? WHERE id = 1')->execute([$name, $currency, $locale, $timezone, $fiscal]);
            Database::audit($this->db, $actor, 'company.updated', ['before' => $old, 'after' => $settings]);
        }, true);
    }

    public function addUser(int $actor, string $name, string $email, string $password, string $role): int
    {
        return $this->write($actor, function () use ($actor, $name, $email, $password, $role): int {
            if (trim($name) === '' || mb_strlen($name) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254 || strlen($password) < 12 || strlen($password) > 72 || !in_array($role, ['admin', 'accountant', 'reader'], true)) {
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
    public function moneyAccounts(): array
    {
        return $this->db->query("SELECT a.id, a.name, a.active, COALESCE(SUM(CASE WHEN j.status = 'posted' THEN CASE WHEN l.side = 'debit' THEN l.base_amount ELSE -l.base_amount END ELSE 0 END), 0) AS balance FROM money_accounts m JOIN accounts a ON a.id = m.account_id LEFT JOIN journal_lines l ON l.account_id = a.id LEFT JOIN journals j ON j.id = l.journal_id GROUP BY a.id, a.name, a.active ORDER BY a.name, a.id")->fetchAll();
    }

    public function addMoneyAccount(int $actor, string $name, string $key): int
    {
        return $this->write($actor, function () use ($actor, $name, $key): int {
            $this->key($key);
            $name = trim($name);
            if ($name === '' || mb_strlen($name) > 160) {
                throw new AccountingError('Enter an account name of up to 160 characters.');
            }
            $digest = $this->digest([$name]);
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
            $this->db->prepare('INSERT INTO money_accounts (account_id, request_key, request_digest, created_by) VALUES (?, ?, ?, ?)')->execute([$id, $key, $digest, $actor]);
            Database::audit($this->db, $actor, 'money.account_created', ['account' => $id]);
            return $id;
        });
    }

    public function recordMoney(int $actor, string $kind, int $accountId, int $otherId, string $date, string $description, string $amount, string $key): int
    {
        return $this->write($actor, function () use ($actor, $kind, $accountId, $otherId, $date, $description, $amount, $key): int {
            $digest = $this->digest(['money', $kind, $accountId, $otherId, $date, $description, $amount]);
            $existing = $this->existing($key, $actor, $digest);
            if ($existing !== null) {
                return (int) $existing['id'];
            }
            if (!in_array($kind, ['in', 'out', 'transfer', 'opening'], true) || $accountId === $otherId || trim($description) === '' || mb_strlen($description) > 255) {
                throw new AccountingError('Choose different accounts and enter a description.');
            }
            $statement = $this->db->prepare('SELECT COUNT(*) FROM money_accounts WHERE account_id = ?');
            $statement->execute([$accountId]);
            if ((int) $statement->fetchColumn() !== 1) {
                throw new AccountingError('Choose a money account.');
            }
            if ($kind === 'opening') {
                $activity = $this->db->prepare("SELECT COUNT(*) FROM journal_lines l JOIN journals j ON j.id = l.journal_id WHERE l.account_id = ? AND j.status = 'posted'");
                $activity->execute([$accountId]);
                if ((int) $activity->fetchColumn() !== 0) {
                    throw new AccountingError('A starting balance can only be added before other activity in this account.');
                }
            }
            $other = $this->account($otherId);
            if ($kind === 'transfer') {
                $destination = $this->db->prepare('SELECT COUNT(*) FROM money_accounts WHERE account_id = ?');
                $destination->execute([$otherId]);
                if ((int) $destination->fetchColumn() !== 1) {
                    throw new AccountingError('Choose another money account.');
                }
            } elseif ($other['category'] !== match ($kind) {
                'in' => 'income', 'out' => 'expense', 'opening' => 'equity'
            } || $other['currency'] !== null) {
                throw new AccountingError('Choose an appropriate active category for this transaction.');
            }
            $currency = $this->company()['base_currency'];
            $input = [
                ['account' => $accountId, 'side' => in_array($kind, ['in', 'opening'], true) ? 'debit' : 'credit', 'currency' => $currency, 'amount' => $amount, 'rate' => '1'],
                ['account' => $otherId, 'side' => in_array($kind, ['in', 'opening'], true) ? 'credit' : 'debit', 'currency' => $currency, 'amount' => $amount, 'rate' => '1'],
            ];
            return $this->createPosted($actor, $date, trim($description), 'normal', $key, $digest, $this->normalLines($input), ['money_workflow' => $kind]);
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
    public function draft(int $actor, string $date, string $description, array $lines, string $key, ?int $id = null): int
    {
        return $this->write($actor, function () use ($actor, $date, $description, $lines, $key, $id): int {
            $digest = $this->digest(['normal', $date, $description, $lines]);
            $existing = $this->existing($key, $actor, $digest);
            if ($id === null && $existing !== null) {
                return (int) $existing['id'];
            }
            $normalized = $this->normalLines($lines);
            Amounts::date($date);
            if (trim($description) === '' || mb_strlen($description) > 255) {
                throw new AccountingError('Provide a journal description up to 255 characters.');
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

    /** @param list<Line> $lines */
    private function validatePosting(string $date, array $lines): void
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
            if ($account['currency'] !== null) {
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
        $this->db->prepare("UPDATE journals SET status = 'posted', posted_by = ?, posted_at = CURRENT_TIMESTAMP WHERE id = ?")->execute([$actor, $id]);
        Database::audit($this->db, $actor, 'journal.posted', ['journal' => $id]);
    }

    /** @param list<Line> $lines
     * @param array<string, mixed> $details
     */
    private function createPosted(int $actor, string $date, string $description, string $kind, string $key, string $digest, array $lines, array $details, ?int $reversal = null): int
    {
        $this->validatePosting($date, $lines);
        $this->db->prepare('INSERT INTO journals (entry_date, description, kind, request_key, request_digest, reversal_of, created_by) VALUES (?, ?, ?, ?, ?, ?, ?)')->execute([$date, $description, $kind, $key, $digest, $reversal, $actor]);
        $id = (int) $this->db->lastInsertId();
        $this->insertLines($id, $lines);
        $this->markPosted($actor, $id);
        Database::audit($this->db, $actor, 'journal.'.$kind, ['journal' => $id] + $details);
        return $id;
    }

    public function reverse(int $actor, int $id, string $date, string $key): int
    {
        return $this->write($actor, function () use ($actor, $id, $date, $key): int {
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
            $lines = [];
            foreach ($journal['lines'] as $line) {
                $account = $this->account((int) $line['account_id']);
                if ($account['currency'] !== null) {
                    $later = $this->db->prepare("SELECT COUNT(*) FROM journal_lines l JOIN journals j ON j.id = l.journal_id LEFT JOIN journals r ON r.reversal_of = j.id WHERE l.account_id = ? AND j.status = 'posted' AND j.kind <> 'reversal' AND r.id IS NULL AND j.id > ?");
                    $later->execute([$line['account_id'], $id]);
                    if ((int) $later->fetchColumn() > 0) {
                        throw new AccountingError('Reverse later currency-position activity first to preserve carrying values.');
                    }
                }
                $lines[] = [
                    'account' => (int) $line['account_id'], 'side' => $line['side'] === 'debit' ? 'credit' : 'debit',
                    'currency' => $line['currency'], 'amount' => $line['amount'], 'rate' => $line['rate'],
                    'base' => $line['base_amount'], 'delta' => (string) BigDecimal::of($line['position_delta'])->negated(),
                ];
            }
            return $this->createPosted($actor, $date, 'Reversal: '.$id, 'reversal', $key, $digest, $lines, ['original' => $id], $id);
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
