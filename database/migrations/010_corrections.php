<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE correction_requests (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        target_type VARCHAR(16) NOT NULL,
        target_id BIGINT UNSIGNED NOT NULL,
        proposal LONGTEXT NOT NULL,
        reason VARCHAR(500) NOT NULL,
        status VARCHAR(16) NOT NULL DEFAULT 'pending',
        request_key CHAR(64) NOT NULL UNIQUE,
        request_digest CHAR(64) NOT NULL,
        requested_by BIGINT UNSIGNED NOT NULL,
        reviewed_by BIGINT UNSIGNED NULL,
        reviewed_at DATETIME NULL,
        reversal_id BIGINT UNSIGNED NULL,
        replacement_id BIGINT UNSIGNED NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (requested_by) REFERENCES users(id),
        FOREIGN KEY (reviewed_by) REFERENCES users(id),
        INDEX (target_type, target_id, status),
        CHECK (target_type IN ('journal', 'fund_transfer')),
        CHECK (status IN ('pending', 'approved', 'rejected'))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
