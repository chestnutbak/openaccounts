CREATE TABLE IF NOT EXISTS installation (
    id TINYINT PRIMARY KEY,
    schema_version INT NOT NULL,
    installed_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS users (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    email VARCHAR(254) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    role VARCHAR(16) NOT NULL,
    failures INT NOT NULL DEFAULT 0,
    locked_until DATETIME NULL,
    CHECK (role IN ('admin', 'accountant', 'reader'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS company (
    id TINYINT PRIMARY KEY,
    name VARCHAR(160) NOT NULL,
    base_currency CHAR(3) NOT NULL,
    locale VARCHAR(40) NOT NULL,
    timezone VARCHAR(64) NOT NULL,
    fiscal_start CHAR(5) NOT NULL,
    CHECK (id = 1)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS accounts (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    code VARCHAR(32) NOT NULL UNIQUE,
    name VARCHAR(160) NOT NULL,
    category VARCHAR(16) NOT NULL,
    parent_id BIGINT UNSIGNED NULL,
    currency CHAR(3) NULL,
    active BOOLEAN NOT NULL DEFAULT 1,
    is_group BOOLEAN NOT NULL DEFAULT 0,
    FOREIGN KEY (parent_id) REFERENCES accounts(id),
    CHECK (category IN ('asset', 'liability', 'equity', 'income', 'expense'))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS periods (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    start_date DATE NOT NULL,
    end_date DATE NOT NULL,
    locked BOOLEAN NOT NULL DEFAULT 0,
    CHECK (start_date <= end_date)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS exchange_rates (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    currency CHAR(3) NOT NULL,
    rate_date DATE NOT NULL,
    rate DECIMAL(28,12) NOT NULL,
    UNIQUE (currency, rate_date),
    CHECK (rate > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS journals (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    entry_date DATE NOT NULL,
    description VARCHAR(255) NOT NULL,
    status VARCHAR(8) NOT NULL DEFAULT 'draft',
    kind VARCHAR(24) NOT NULL DEFAULT 'normal',
    request_key CHAR(64) NOT NULL UNIQUE,
    request_digest CHAR(64) NOT NULL,
    reversal_of BIGINT UNSIGNED NULL UNIQUE,
    created_by BIGINT UNSIGNED NOT NULL,
    posted_by BIGINT UNSIGNED NULL,
    posted_at DATETIME NULL,
    FOREIGN KEY (reversal_of) REFERENCES journals(id),
    FOREIGN KEY (created_by) REFERENCES users(id),
    FOREIGN KEY (posted_by) REFERENCES users(id),
    INDEX (status, entry_date),
    CHECK (status IN ('draft', 'posted')),
    CHECK (kind IN ('normal', 'reversal', 'fx_settlement', 'fx_revaluation')),
    CHECK ((status = 'draft' AND posted_by IS NULL AND posted_at IS NULL) OR
           (status = 'posted' AND posted_by IS NOT NULL AND posted_at IS NOT NULL))
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS journal_lines (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    journal_id BIGINT UNSIGNED NOT NULL,
    account_id BIGINT UNSIGNED NOT NULL,
    side VARCHAR(6) NOT NULL,
    currency CHAR(3) NOT NULL,
    amount DECIMAL(24,8) NOT NULL,
    rate DECIMAL(28,12) NOT NULL,
    base_amount DECIMAL(24,8) NOT NULL,
    position_delta DECIMAL(24,8) NOT NULL,
    FOREIGN KEY (journal_id) REFERENCES journals(id),
    FOREIGN KEY (account_id) REFERENCES accounts(id),
    INDEX (account_id, journal_id),
    CHECK (side IN ('debit', 'credit')),
    CHECK (amount >= 0 AND base_amount >= 0 AND rate > 0)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS audit_events (
    id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY,
    actor_id BIGINT UNSIGNED NOT NULL,
    action VARCHAR(48) NOT NULL,
    details LONGTEXT NOT NULL,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (actor_id) REFERENCES users(id)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;
