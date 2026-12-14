<?php

declare(strict_types=1);

namespace OpenAccounts\Installation;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Accounting\Amounts;
use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Updates\Migrations;
use PDO;

final class Installer
{
    public function __construct(private PDO $db, private string $schemaFile, private string $token)
    {
    }

    /** @phpstan-impure */
    public function installed(): bool
    {
        $exists = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'installation'")->fetchColumn();
        if ((int) $exists === 0) {
            return false;
        }
        $version = $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        if ($version !== false) {
            $target = Migrations::target(dirname(dirname($this->schemaFile)));
            if ((int) $version === 1 && in_array($target, [2, 3], true)) {
                $tables = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('invoices', 'invoice_lines')")->fetchColumn();
                $columns = $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name = 'sales_enabled'")->fetchColumn();
                $money = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'money_accounts'")->fetchColumn();
                if ((int) $tables === 0 && (int) $columns === 0 && (int) $money === 0) {
                    return true;
                }
            }
            if ((int) $version === 2 && $target === 3) {
                $money = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'money_accounts'")->fetchColumn();
                if ((int) $money === 0) {
                    return true;
                }
            }
            if ((int) $version !== $target) {
                throw new \RuntimeException('Unsupported schema version. Restore matching application files or follow an explicit upgrade procedure.');
            }
        }
        return $version !== false;
    }

    /** @param array<string, string> $input */
    public function install(array $input): void
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $this->token) || !hash_equals($this->token, $input['token'] ?? '')) {
            throw new AccountingError('Installation token is invalid.');
        }
        if ($this->installed()) {
            throw new AccountingError('Installation is already complete.');
        }
        $currency = $input['currency'] ?? '';
        Amounts::currency($currency);
        $email = $input['email'] ?? '';
        $password = $input['password'] ?? '';
        $name = trim($input['company'] ?? '');
        $locale = $input['locale'] ?? 'en';
        $timezone = $input['timezone'] ?? 'UTC';
        $fiscal = $input['fiscal_start'] ?? '01-01';
        if ($name === '' || mb_strlen($name) > 160 || !filter_var($email, FILTER_VALIDATE_EMAIL) || strlen($email) > 254) {
            throw new AccountingError('Provide a company name and valid administrator email.');
        }
        if (strlen($password) < 12 || strlen($password) > 72) {
            throw new AccountingError('Administrator password must contain 12 to 72 bytes.');
        }
        if (!in_array($timezone, \DateTimeZone::listIdentifiers(), true) || !preg_match('/^[a-zA-Z]{2,3}(?:[_-][a-zA-Z0-9]{2,8})*$/D', $locale) || strlen($locale) > 40) {
            throw new AccountingError('Invalid locale or timezone.');
        }
        Amounts::date('2001-'.$fiscal);
        $lock = 'openaccounts-install-'.substr(hash('sha256', (string) $this->db->query('SELECT DATABASE()')->fetchColumn()), 0, 32);
        $statement = $this->db->prepare('SELECT GET_LOCK(?, 0)');
        $statement->execute([$lock]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new AccountingError('Another installation is in progress.');
        }
        try {
            if ($this->installed()) {
                throw new AccountingError('Installation is already complete.');
            }
            $tables = $this->db->query('SELECT table_name FROM information_schema.tables WHERE table_schema = DATABASE()')->fetchAll(PDO::FETCH_COLUMN);
            if (array_diff($tables, ['installation', 'users', 'company', 'accounts', 'periods', 'exchange_rates', 'journals', 'journal_lines', 'audit_events', 'invoices', 'invoice_lines', 'money_accounts']) !== []) {
                throw new AccountingError('Installation requires a dedicated database without unrelated tables.');
            }
            $sql = file_get_contents($this->schemaFile);
            if ($sql === false) {
                throw new \RuntimeException('Cannot read schema.');
            }
            foreach (explode(';', $sql) as $query) {
                if (trim($query) !== '') {
                    $this->db->exec($query);
                }
            }
            Database::transaction($this->db, function () use ($name, $currency, $locale, $timezone, $fiscal, $email, $password): void {
                $this->db->prepare('INSERT INTO company (id, name, base_currency, locale, timezone, fiscal_start) VALUES (1, ?, ?, ?, ?, ?)')->execute([$name, $currency, $locale, $timezone, $fiscal]);
                $this->db->prepare("INSERT INTO users (name, email, password_hash, role) VALUES ('Administrator', ?, ?, 'admin')")->execute([$email, password_hash($password, PASSWORD_DEFAULT)]);
                $actor = (int) $this->db->lastInsertId();
                $starter = [
                    ['1000', 'Cash', 'asset', $currency],
                    ['2000', 'Liabilities', 'liability', null],
                    ['3000', 'Opening equity', 'equity', null],
                    ['4000', 'Income', 'income', null],
                    ['5000', 'Expenses', 'expense', null],
                    ['4100', 'Realized FX gains', 'income', null],
                    ['5100', 'Realized FX losses', 'expense', null],
                    ['4200', 'Unrealized FX gains', 'income', null],
                    ['5200', 'Unrealized FX losses', 'expense', null],
                    ['5300', 'Rounding differences', 'expense', null],
                ];
                $insert = $this->db->prepare('INSERT INTO accounts (code, name, category, currency) VALUES (?, ?, ?, ?)');
                foreach ($starter as $account) {
                    $insert->execute($account);
                }
                Database::audit($this->db, $actor, 'installation.completed', ['currency' => $currency]);
                $this->db->exec('INSERT INTO installation (id, schema_version) VALUES (1, 1)');
            });
            Migrations::run($this->db, dirname(dirname($this->schemaFile)));
        } finally {
            $this->db->prepare('SELECT RELEASE_LOCK(?)')->execute([$lock]);
        }
    }
}
