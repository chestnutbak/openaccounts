<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('CREATE TABLE data_entry_dashboard_preferences (
        user_id BIGINT UNSIGNED NOT NULL PRIMARY KEY,
        widgets_json TEXT NOT NULL,
        FOREIGN KEY (user_id) REFERENCES users(id) ON DELETE CASCADE
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
};
