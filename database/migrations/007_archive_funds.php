<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('ALTER TABLE funds ADD COLUMN active BOOLEAN NOT NULL DEFAULT 1');
    $db->exec('CREATE TABLE fund_transfers (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        transfer_date DATE NOT NULL,
        from_fund_id BIGINT UNSIGNED NOT NULL,
        to_fund_id BIGINT UNSIGNED NOT NULL,
        amount DECIMAL(24,8) NOT NULL,
        description VARCHAR(255) NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        request_digest CHAR(64) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY (from_fund_id) REFERENCES funds(id),
        FOREIGN KEY (to_fund_id) REFERENCES funds(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        CHECK (from_fund_id <> to_fund_id AND amount > 0),
        INDEX (transfer_date)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
};
