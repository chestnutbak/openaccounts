<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('CREATE TABLE money_drafts (
        user_id BIGINT UNSIGNED NOT NULL,
        kind VARCHAR(24) NOT NULL,
        revision CHAR(64) NOT NULL,
        request_key CHAR(64) NOT NULL,
        values_json TEXT NOT NULL,
        pending BOOLEAN NOT NULL DEFAULT 0,
        PRIMARY KEY (user_id, kind),
        FOREIGN KEY (user_id) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
};
