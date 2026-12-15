<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec('ALTER TABLE company ADD COLUMN corrections_enabled BOOLEAN NOT NULL DEFAULT 0');
};
