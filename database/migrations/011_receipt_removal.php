<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('ALTER TABLE expense_receipts ADD COLUMN removed_at DATETIME NULL, ADD COLUMN removed_by BIGINT UNSIGNED NULL, ADD CONSTRAINT receipt_removed_by_fk FOREIGN KEY (removed_by) REFERENCES users(id)');
};
