<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE equity_classifications (
        account_id BIGINT UNSIGNED PRIMARY KEY,
        classification VARCHAR(16) NOT NULL,
        FOREIGN KEY (account_id) REFERENCES accounts(id),
        CONSTRAINT equity_classification_allowed CHECK (classification IN ('unrestricted', 'designated'))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
