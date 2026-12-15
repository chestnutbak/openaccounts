<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('CREATE TABLE expense_receipts (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        journal_id BIGINT UNSIGNED NOT NULL,
        media_type VARCHAR(32) NOT NULL,
        image_data MEDIUMBLOB NOT NULL,
        sha256 CHAR(64) NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        created_by BIGINT UNSIGNED NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (journal_id) REFERENCES journals(id),
        FOREIGN KEY (created_by) REFERENCES users(id),
        INDEX (journal_id, id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
};
