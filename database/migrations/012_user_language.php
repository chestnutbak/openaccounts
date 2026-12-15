<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("ALTER TABLE users ADD COLUMN interface_language VARCHAR(8) NOT NULL DEFAULT 'en'");
};
