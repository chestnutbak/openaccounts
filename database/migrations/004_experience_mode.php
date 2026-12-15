<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("ALTER TABLE company ADD COLUMN experience_mode VARCHAR(16) NOT NULL DEFAULT 'simple', ADD COLUMN foreign_currency_enabled TINYINT NOT NULL DEFAULT 0");
    $db->exec("UPDATE company SET foreign_currency_enabled = 1 WHERE EXISTS (SELECT id FROM accounts WHERE currency IS NOT NULL AND currency <> company.base_currency) OR EXISTS (SELECT id FROM exchange_rates WHERE currency <> company.base_currency) OR EXISTS (SELECT id FROM journal_lines WHERE currency <> company.base_currency)");
};
