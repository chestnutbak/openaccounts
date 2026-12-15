<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("ALTER TABLE money_accounts ADD COLUMN account_type VARCHAR(16) NOT NULL DEFAULT 'other'");
    $db->exec('CREATE TABLE funds (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        name VARCHAR(160) NOT NULL UNIQUE,
        request_key CHAR(64) NULL UNIQUE,
        request_digest CHAR(64) NULL,
        created_by BIGINT UNSIGNED NULL,
        FOREIGN KEY (created_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->exec("INSERT INTO funds (id, name) VALUES (1, 'General Fund')");
    $db->exec('CREATE TABLE journal_funds (
        journal_id BIGINT UNSIGNED PRIMARY KEY,
        fund_id BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY (journal_id) REFERENCES journals(id),
        FOREIGN KEY (fund_id) REFERENCES funds(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
};
