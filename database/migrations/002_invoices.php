<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE invoices (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        number VARCHAR(64) NOT NULL UNIQUE,
        customer VARCHAR(160) NOT NULL,
        invoice_date DATE NOT NULL,
        due_date DATE NOT NULL,
        currency CHAR(3) NOT NULL,
        receivable_account_id BIGINT UNSIGNED NOT NULL,
        journal_id BIGINT UNSIGNED NULL UNIQUE,
        request_key CHAR(64) NOT NULL UNIQUE,
        request_digest CHAR(64) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY (receivable_account_id) REFERENCES accounts(id),
        FOREIGN KEY (journal_id) REFERENCES journals(id),
        FOREIGN KEY (created_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec("CREATE TABLE invoice_lines (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        invoice_id BIGINT UNSIGNED NOT NULL,
        income_account_id BIGINT UNSIGNED NOT NULL,
        description VARCHAR(255) NOT NULL,
        amount DECIMAL(24,8) NOT NULL,
        FOREIGN KEY (invoice_id) REFERENCES invoices(id),
        FOREIGN KEY (income_account_id) REFERENCES accounts(id),
        CHECK (amount > 0)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $db->exec('ALTER TABLE company ADD COLUMN sales_enabled TINYINT NOT NULL DEFAULT 1 CHECK (sales_enabled IN (0, 1))');
};
