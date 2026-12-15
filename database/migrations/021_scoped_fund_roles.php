<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $maria = str_contains((string) $db->query('SELECT VERSION()')->fetchColumn(), 'MariaDB');
    $hasTableName = (int) $db->query("SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = 'information_schema' AND TABLE_NAME = 'CHECK_CONSTRAINTS' AND COLUMN_NAME = 'TABLE_NAME'")->fetchColumn() === 1;
    $tableJoin = $hasTableName ? ' AND cc.TABLE_NAME = tc.TABLE_NAME' : '';
    $checks = $db->query("SELECT tc.CONSTRAINT_NAME, cc.CHECK_CLAUSE
        FROM information_schema.TABLE_CONSTRAINTS tc
        JOIN information_schema.CHECK_CONSTRAINTS cc
          ON cc.CONSTRAINT_SCHEMA = tc.CONSTRAINT_SCHEMA AND cc.CONSTRAINT_NAME = tc.CONSTRAINT_NAME$tableJoin
        WHERE tc.CONSTRAINT_SCHEMA = DATABASE() AND tc.TABLE_NAME = 'users' AND tc.CONSTRAINT_TYPE = 'CHECK'")->fetchAll();
    $roleChecks = array_values(array_filter($checks, static fn (array $row): bool => preg_match('/\\brole\\b/i', $row['CHECK_CLAUSE']) === 1));
    if (count($roleChecks) !== 1 || !preg_match('/^[A-Za-z0-9_$]+$/D', $roleChecks[0]['CONSTRAINT_NAME'])) {
        throw new RuntimeException('Cannot identify the users role constraint. Restore the verified backup.');
    }
    $name = $roleChecks[0]['CONSTRAINT_NAME'];
    $drop = $maria ? 'DROP CONSTRAINT' : 'DROP CHECK';
    $db->exec("ALTER TABLE users $drop `$name`, ADD CONSTRAINT users_role_allowed CHECK (role IN ('admin', 'accountant', 'reader', 'data_entry', 'fund_lead', 'board_viewer'))");
};
