<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("ALTER TABLE company ADD COLUMN date_format VARCHAR(3) NOT NULL DEFAULT 'ymd', ADD COLUMN time_format VARCHAR(3) NOT NULL DEFAULT '24h'");
};
