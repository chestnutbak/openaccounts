<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Infrastructure\Database;
use PDO;

final class Auth
{
    public function __construct(private PDO $db)
    {
    }

    /** @return ?array{id: int, name: string, email: string, role: string, interface_language: string} */
    public function user(): ?array
    {
        if (!isset($_SESSION['user']) || !is_int($_SESSION['user'])) {
            return null;
        }
        $schema = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
        $language = $schema >= 12 ? 'interface_language' : "'en' AS interface_language";
        $statement = $this->db->prepare("SELECT id, name, email, role, $language FROM users WHERE id = ?");
        $statement->execute([$_SESSION['user']]);
        return $statement->fetch() ?: null;
    }

    public function login(string $email, string $password): void
    {
        $result = Database::transaction($this->db, function () use ($email, $password): ?int {
            $statement = $this->db->prepare('SELECT * FROM users WHERE email = ? FOR UPDATE');
            $statement->execute([$email]);
            $user = $statement->fetch();
            if (!$user) {
                password_verify($password, '$2y$12$C6UzMDM.H6dfI/f/IKcEe.9QF8fi7MiMzUFvPkBVSDNAsvdLFnq3q');
                return null;
            }
            if ($user['locked_until'] !== null && $user['locked_until'] > gmdate('Y-m-d H:i:s')) {
                return null;
            }
            if (!password_verify($password, $user['password_hash'])) {
                $failures = (int) $user['failures'] + 1;
                $this->db->prepare('UPDATE users SET failures = ?, locked_until = ? WHERE id = ?')->execute([$failures, $failures >= 5 ? gmdate('Y-m-d H:i:s', time() + 900) : null, $user['id']]);
                Database::audit($this->db, (int) $user['id'], 'login.failed', []);
                return null;
            }
            $this->db->prepare('UPDATE users SET failures = 0, locked_until = NULL WHERE id = ?')->execute([$user['id']]);
            Database::audit($this->db, (int) $user['id'], 'login.succeeded', []);
            return (int) $user['id'];
        });
        if ($result === null) {
            throw new AccountingError('Invalid login or account temporarily locked. Try again later.');
        }
        session_regenerate_id(true);
        $_SESSION['user'] = $result;
        $_SESSION['csrf'] = bin2hex(random_bytes(32));
    }

    public function logout(): void
    {
        $_SESSION = [];
        session_regenerate_id(true);
    }
}
