<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('CREATE TABLE user_fund_access (
        user_id BIGINT UNSIGNED NOT NULL,
        fund_id BIGINT UNSIGNED NOT NULL,
        can_create_expense BOOLEAN NOT NULL DEFAULT 0,
        PRIMARY KEY (user_id, fund_id),
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE,
        FOREIGN KEY (fund_id) REFERENCES funds(id) ON DELETE CASCADE,
        CHECK (can_create_expense IN (0, 1))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
};
