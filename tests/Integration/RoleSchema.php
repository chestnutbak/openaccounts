<?php

declare(strict_types=1);

namespace OpenAccounts\Tests\Integration;

use PDO;

final class RoleSchema
{
    public static function legacy(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS category_merges, equity_classifications, data_entry_dashboard_preferences, cash_flow_classifications');
        $drop = str_contains((string) $db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $db->exec("ALTER TABLE users $drop users_role_allowed, ADD CONSTRAINT users_role_legacy CHECK (role IN ('admin', 'accountant', 'reader'))");
    }

    public static function withoutScopedRoles(PDO $db): void
    {
        $db->exec('DROP TABLE IF EXISTS category_merges');
        $drop = str_contains((string) $db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $db->exec("ALTER TABLE users $drop users_role_allowed, ADD CONSTRAINT users_role_allowed CHECK (role IN ('admin', 'accountant', 'reader', 'data_entry'))");
    }

    public static function permitUnexpectedRoles(PDO $db): void
    {
        $drop = str_contains((string) $db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB') ? 'DROP CONSTRAINT' : 'DROP CHECK';
        $db->exec("ALTER TABLE users $drop users_role_allowed, ADD CONSTRAINT users_role_test CHECK (role IN ('admin', 'accountant', 'reader', 'data_entry', 'fund_lead', 'board_viewer', 'unexpected'))");
    }
}
