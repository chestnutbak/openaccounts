<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $db->exec("CREATE TABLE cash_flow_classifications (
        account_id BIGINT UNSIGNED PRIMARY KEY,
        classification VARCHAR(16) NOT NULL,
        FOREIGN KEY (account_id) REFERENCES accounts(id),
        CONSTRAINT cash_flow_classification_allowed CHECK (classification IN ('operating', 'investing', 'financing'))
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
};
