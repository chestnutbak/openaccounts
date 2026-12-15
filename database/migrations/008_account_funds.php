<?php

declare(strict_types=1);

return static function (PDO $db): void {
    $accounts = array_map('intval', $db->query('SELECT account_id FROM money_accounts ORDER BY account_id')->fetchAll(PDO::FETCH_COLUMN));
    $funds = $db->query('SELECT id, name, active FROM funds ORDER BY id')->fetchAll();
    $uses = $db->query("SELECT DISTINCT COALESCE(jf.fund_id, original.fund_id, 1) AS fund_id, l.account_id
        FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id
        LEFT JOIN journal_funds jf ON jf.journal_id = j.id
        LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of
        WHERE j.status = 'posted'")->fetchAll();
    $owners = [];
    foreach ($uses as $use) {
        $owners[(int) $use['fund_id']][(int) $use['account_id']] = true;
    }
    if (count($accounts) === 1) {
        foreach ($funds as $fund) {
            $owners[(int) $fund['id']][$accounts[0]] = true;
        }
    }
    foreach ($db->query('SELECT from_fund_id, to_fund_id FROM fund_transfers')->fetchAll() as $transfer) {
        $from = array_keys($owners[(int) $transfer['from_fund_id']] ?? []);
        $to = array_keys($owners[(int) $transfer['to_fund_id']] ?? []);
        if (count($from) !== 1 || count($to) !== 1 || $from[0] !== $to[0]) {
            throw new RuntimeException('An earlier fund transfer cannot be assigned to an account automatically. Restore the backup and resolve its account allocation before upgrading.');
        }
    }

    $db->exec('ALTER TABLE funds DROP INDEX name, ADD COLUMN account_id BIGINT UNSIGNED NULL, ADD COLUMN is_default BOOLEAN NOT NULL DEFAULT 0, ADD UNIQUE KEY fund_account_name (account_id, name), ADD CONSTRAINT funds_money_account_fk FOREIGN KEY (account_id) REFERENCES money_accounts(account_id)');
    $db->exec('CREATE TABLE journal_account_funds (
        journal_id BIGINT UNSIGNED NOT NULL,
        account_id BIGINT UNSIGNED NOT NULL,
        fund_id BIGINT UNSIGNED NOT NULL,
        PRIMARY KEY (journal_id, account_id),
        FOREIGN KEY (journal_id) REFERENCES journals(id),
        FOREIGN KEY (account_id) REFERENCES money_accounts(account_id),
        FOREIGN KEY (fund_id) REFERENCES funds(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->exec('ALTER TABLE users ADD COLUMN onboarding_dismissed BOOLEAN NOT NULL DEFAULT 0');
    $db->exec('CREATE TABLE money_conversions (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        kind VARCHAR(16) NOT NULL,
        source_id BIGINT UNSIGNED NOT NULL,
        result_id BIGINT UNSIGNED NOT NULL,
        request_key CHAR(64) NOT NULL UNIQUE,
        request_digest CHAR(64) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        FOREIGN KEY (created_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $db->exec('CREATE TABLE money_batches (
        id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
        request_key CHAR(64) NOT NULL UNIQUE,
        request_digest CHAR(64) NOT NULL,
        created_by BIGINT UNSIGNED NOT NULL,
        row_count INT NOT NULL,
        created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
        FOREIGN KEY (created_by) REFERENCES users(id)
    ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4');
    $map = [];
    $assign = $db->prepare('UPDATE funds SET account_id = ?, is_default = ? WHERE id = ?');
    $copy = $db->prepare('INSERT INTO funds (name, active, account_id, is_default) VALUES (?, ?, ?, ?)');
    foreach ($funds as $fund) {
        $id = (int) $fund['id'];
        $associated = array_keys($owners[$id] ?? []);
        if ($id === 1) {
            $associated = array_values(array_unique(array_merge($associated, $accounts)));
        }
        sort($associated);
        foreach ($associated as $index => $account) {
            if ($index === 0) {
                $assign->execute([$account, (int) ($id === 1), $id]);
                $map[$id][$account] = $id;
            } else {
                $copy->execute([$fund['name'], $fund['active'], $account, (int) ($id === 1)]);
                $map[$id][$account] = (int) $db->lastInsertId();
            }
        }
    }
    $rows = $db->query("SELECT DISTINCT j.id AS journal_id, l.account_id, COALESCE(jf.fund_id, original.fund_id, 1) AS fund_id
        FROM journals j JOIN journal_lines l ON l.journal_id = j.id JOIN money_accounts m ON m.account_id = l.account_id
        LEFT JOIN journal_funds jf ON jf.journal_id = j.id
        LEFT JOIN journal_funds original ON original.journal_id = j.reversal_of
        WHERE j.status = 'posted'")->fetchAll();
    $insert = $db->prepare('INSERT INTO journal_account_funds (journal_id, account_id, fund_id) VALUES (?, ?, ?)');
    foreach ($rows as $row) {
        $insert->execute([(int) $row['journal_id'], (int) $row['account_id'], $map[(int) $row['fund_id']][(int) $row['account_id']]]);
    }
};
