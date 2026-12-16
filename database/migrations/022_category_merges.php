<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE category_merges (
        source_id BIGINT UNSIGNED PRIMARY KEY,
        target_id BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY (source_id) REFERENCES accounts(id),
        FOREIGN KEY (target_id) REFERENCES accounts(id),
        INDEX (target_id),
        CHECK (source_id <> target_id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
