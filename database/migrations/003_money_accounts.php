<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('CREATE TABLE money_accounts (
        account_id BIGINT UNSIGNED PRIMARY KEY,
        request_key CHAR(64) NOT NULL UNIQUE,
        request_digest CHAR(64) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY (created_by) REFERENCES users(id),
        FOREIGN KEY (account_id) REFERENCES accounts(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
};
