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
            $fundTables = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('funds', 'journal_funds')")->fetchColumn();
            $moneyType = $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'money_accounts' AND column_name = 'account_type'")->fetchColumn();
            $draftTable = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'money_drafts'")->fetchColumn();
            if ($target >= 6 && (((int) $version < 6 && $draftTable !== 0) || ((int) $version >= 6 && $draftTable !== 1))) {
                throw new \RuntimeException('The draft database migration is incomplete. Restore the verified backup.');
            }
            $fundActive = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'funds' AND column_name = 'active'")->fetchColumn();
            $fundTransfers = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'fund_transfers'")->fetchColumn();
            if ($target >= 7 && (((int) $version < 7 && ($fundActive !== 0 || $fundTransfers !== 0)) || ((int) $version >= 7 && ($fundActive !== 1 || $fundTransfers !== 1)))) {
                throw new \RuntimeException('The fund archive migration is incomplete. Restore the verified backup.');
            }
            $fundOwner = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'funds' AND column_name IN ('account_id', 'is_default')")->fetchColumn();
            $allocations = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'journal_account_funds'")->fetchColumn();
            $onboarding = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'onboarding_dismissed'")->fetchColumn();
            $conversions = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'money_conversions'")->fetchColumn();
            $batches = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'money_batches'")->fetchColumn();
            if ($target >= 8 && (((int) $version < 8 && ($fundOwner !== 0 || $allocations !== 0 || $onboarding !== 0 || $conversions !== 0 || $batches !== 0)) || ((int) $version >= 8 && ($fundOwner !== 2 || $allocations !== 1 || $onboarding !== 1 || $conversions !== 1 || $batches !== 1)))) {
                throw new \RuntimeException('The account fund migration is incomplete. Restore the verified backup.');
            }
            $receipts = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'expense_receipts'")->fetchColumn();
            if ($target >= 9 && (((int) $version < 9 && $receipts !== 0) || ((int) $version >= 9 && $receipts !== 1))) {
                throw new \RuntimeException('The receipt migration is incomplete. Restore the verified backup.');
            }
            $corrections = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'correction_requests'")->fetchColumn();
            if ($target >= 10 && (((int) $version < 10 && $corrections !== 0) || ((int) $version >= 10 && $corrections !== 1))) {
                throw new \RuntimeException('The correction migration is incomplete. Restore the verified backup.');
            }
            $receiptRemoval = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'expense_receipts' AND column_name IN ('removed_at', 'removed_by')")->fetchColumn();
            if ($target >= 11 && (((int) $version < 11 && $receiptRemoval !== 0) || ((int) $version >= 11 && $receiptRemoval !== 2))) {
                throw new \RuntimeException('The receipt removal migration is incomplete. Restore the verified backup.');
            }
            $userLanguage = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'users' AND column_name = 'interface_language'")->fetchColumn();
            if ($target >= 12 && (((int) $version < 12 && $userLanguage !== 0) || ((int) $version >= 12 && $userLanguage !== 1))) {
                throw new \RuntimeException('The user language migration is incomplete. Restore the verified backup.');
            }
            $correctionSetting = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name = 'corrections_enabled'")->fetchColumn();
            if ($target >= 13 && (((int) $version < 13 && $correctionSetting !== 0) || ((int) $version >= 13 && $correctionSetting !== 1))) {
                throw new \RuntimeException('The correction settings migration is incomplete. Restore the verified backup.');
            }
            $dateSettings = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name IN ('date_format', 'time_format')")->fetchColumn();
            if ($target >= 14 && (((int) $version < 14 && $dateSettings !== 0) || ((int) $version >= 14 && $dateSettings !== 2))) {
                throw new \RuntimeException('The date and time settings migration is incomplete. Restore the verified backup.');
            }
            $dashboardPreferences = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'user_dashboard_preferences'")->fetchColumn();
            if ($target >= 15 && (((int) $version < 15 && $dashboardPreferences !== 0) || ((int) $version >= 15 && $dashboardPreferences !== 1))) {
                throw new \RuntimeException('The dashboard preferences migration is incomplete. Restore the verified backup.');
            }
            $userFundAccess = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'user_fund_access'")->fetchColumn();
            if ($target >= 16 && (((int) $version < 16 && $userFundAccess !== 0) || ((int) $version >= 16 && $userFundAccess !== 1))) {
                throw new \RuntimeException('The user fund access migration is incomplete. Restore the verified backup.');
            }
            if ($target >= 17) {
                $hasTableName = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'information_schema' AND TABLE_NAME = 'CHECK_CONSTRAINTS' AND COLUMN_NAME = 'TABLE_NAME'")->fetchColumn() === 1;
                $tableJoin = $hasTableName ? ' AND cc.TABLE_NAME = tc.TABLE_NAME' : '';
                $checks = $this->db->query("SELECT cc.CHECK_CLAUSE FROM information_schema.TABLE_CONSTRAINTS tc
                    JOIN information_schema.CHECK_CONSTRAINTS cc ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME$tableJoin
                    WHERE tc.CONSTRAINT_SCHEMA = DATABASE() AND tc.TABLE_NAME = 'users' AND tc.CONSTRAINT_TYPE = 'CHECK'")->fetchAll(PDO::FETCH_COLUMN);
                $roleChecks = array_values(array_filter($checks, static fn (string $clause): bool => preg_match('/\\brole\\b/i', $clause) === 1));
                if (count($roleChecks) !== 1 || (str_contains(strtolower($roleChecks[0]), 'data_entry') !== ((int) $version >= 17))) {
                    throw new \RuntimeException('The data entry role migration is incomplete. Restore the verified backup.');
                }
                $hasScopedRoles = str_contains(strtolower($roleChecks[0]), 'fund_lead') && str_contains(strtolower($roleChecks[0]), 'board_viewer');
                if ($hasScopedRoles !== ((int) $version >= 21)) {
                    throw new \RuntimeException('The scoped fund role migration is incomplete. Restore the verified backup.');
                }
            }
            $cashFlow = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'cash_flow_classifications'")->fetchColumn();
            if ($target >= 18 && (((int) $version < 18 && $cashFlow !== 0) || ((int) $version >= 18 && $cashFlow !== 1))) {
                throw new \RuntimeException('The cash-flow classification migration is incomplete. Restore the verified backup.');
            }
            $entryDashboard = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'data_entry_dashboard_preferences'")->fetchColumn();
            if ($target >= 19 && (((int) $version < 19 && $entryDashboard !== 0) || ((int) $version >= 19 && $entryDashboard !== 1))) {
                throw new \RuntimeException('The data entry dashboard migration is incomplete. Restore the verified backup.');
            }
            $equityClassifications = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'equity_classifications'")->fetchColumn();
            if ($target >= 20 && (((int) $version < 20 && $equityClassifications !== 0) || ((int) $version >= 20 && $equityClassifications !== 1))) {
                throw new \RuntimeException('The equity classification migration is incomplete. Restore the verified backup.');
            }
            $categoryMerges = (int) $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'category_merges'")->fetchColumn();
            if ($target >= 22 && (((int) $version < 22 && $categoryMerges !== 0) || ((int) $version >= 22 && $categoryMerges !== 1))) {
                throw new \RuntimeException('The category merge migration is incomplete. Restore the verified backup.');
            }
            if ((int) $version === 1 && $target >= 2 && $target <= 22) {
                $tables = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name IN ('invoices', 'invoice_lines')")->fetchColumn();
                $columns = $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name = 'sales_enabled'")->fetchColumn();
                $money = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'money_accounts'")->fetchColumn();
                $experience = $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name IN ('experience_mode', 'foreign_currency_enabled')")->fetchColumn();
                if ((int) $tables === 0 && (int) $columns === 0 && (int) $money === 0 && (int) $experience === 0 && (int) $fundTables === 0 && (int) $moneyType === 0) {
                    return true;
                }
            }
            if ((int) $version === 2 && $target >= 3 && $target <= 22) {
                $money = $this->db->query("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema = DATABASE() AND table_name = 'money_accounts'")->fetchColumn();
                $experience = $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name IN ('experience_mode', 'foreign_currency_enabled')")->fetchColumn();
                if ((int) $money === 0 && (int) $experience === 0 && (int) $fundTables === 0 && (int) $moneyType === 0) {
                    return true;
                }
            }
            if ((int) $version === 3 && $target >= 4 && $target <= 22) {
                $columns = $this->db->query("SELECT COUNT(*) FROM information_schema.columns WHERE table_schema = DATABASE() AND table_name = 'company' AND column_name IN ('experience_mode', 'foreign_currency_enabled')")->fetchColumn();
                if ((int) $columns === 0 && (int) $fundTables === 0 && (int) $moneyType === 0) {
                    return true;
                }
            }
            if ((int) $version === 4 && $target >= 5 && $target <= 22 && (int) $fundTables === 0 && (int) $moneyType === 0) {
                return true;
            }
            if ((int) $version === 5 && $target >= 6 && $target <= 22 && $draftTable === 0) {
                return true;
            }
            if ((int) $version === 6 && $target >= 7 && $target <= 22 && $fundActive === 0) {
                return true;
            }
            if ((int) $version === 7 && $target >= 8 && $target <= 22 && $fundOwner === 0 && $allocations === 0) {
                return true;
            }
            if ((int) $version === 8 && $target >= 9 && $target <= 22 && $receipts === 0) {
                return true;
            }
            if ((int) $version === 9 && $target >= 10 && $target <= 22 && $corrections === 0) {
                return true;
            }
            if ((int) $version === 10 && $target >= 11 && $target <= 22 && $receiptRemoval === 0) {
                return true;
            }
            if ((int) $version === 11 && $target >= 12 && $target <= 22 && $userLanguage === 0) {
                return true;
            }
            if ((int) $version === 12 && $target >= 13 && $target <= 22 && $correctionSetting === 0) {
                return true;
            }
            if ((int) $version === 13 && $target >= 14 && $target <= 22 && $dateSettings === 0) {
                return true;
            }
            if ((int) $version === 14 && $target >= 15 && $target <= 22 && $dashboardPreferences === 0) {
                return true;
            }
            if ((int) $version === 15 && $target >= 16 && $target <= 22 && $userFundAccess === 0) {
                return true;
            }
            if ((int) $version === 16 && $target >= 17 && $target <= 22) {
                return true;
            }
            if ((int) $version === 17 && $target >= 18 && $target <= 22) {
                return true;
            }
            if ((int) $version === 18 && $target >= 19 && $target <= 22) {
                return true;
            }
            if ((int) $version === 19 && $target >= 20 && $target <= 22) {
                return true;
            }
            if ((int) $version === 20 && $target >= 21 && $target <= 22) {
                return true;
            }
            if ((int) $version === 21 && $target === 22) {
                return true;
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
            if (array_diff($tables, ['installation', 'users', 'company', 'accounts', 'periods', 'exchange_rates', 'journals', 'journal_lines', 'audit_events', 'invoices', 'invoice_lines', 'money_accounts', 'funds', 'journal_funds', 'money_drafts', 'fund_transfers', 'journal_account_funds', 'money_conversions', 'money_batches', 'expense_receipts', 'correction_requests', 'user_dashboard_preferences', 'user_fund_access', 'cash_flow_classifications', 'data_entry_dashboard_preferences', 'equity_classifications', 'category_merges']) !== []) {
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
