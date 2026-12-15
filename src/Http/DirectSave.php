<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Infrastructure\Database;
use PDO;

final class DirectSave
{
    public function __construct(private PDO $db, private string $secret)
    {
    }

    /**
     * @param array<string, mixed> $input
     * @param callable(): string $operation
     */
    public function perform(int $actor, string $key, string $path, array $input, callable $operation): string
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new AccountingError('The save request is invalid. Reload and try again.');
        }
        unset($input['csrf'], $input['_direct_key']);
        $identity = $this->db->prepare('SELECT password_hash FROM users WHERE id = ?');
        $identity->execute([$actor]);
        $passwordHash = $identity->fetchColumn();
        if (!is_string($passwordHash) || $passwordHash === '') {
            throw new AccountingError('The save request could not be authenticated.');
        }
        $fingerprint = hash_hmac('sha256', json_encode([$path, $input], JSON_THROW_ON_ERROR), $this->secret.':'.$passwordHash);

        return Database::transaction($this->db, function () use ($actor, $key, $fingerprint, $operation): string {
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $statement = $this->db->prepare("SELECT actor_id, details FROM audit_events WHERE action = 'direct.save' AND JSON_UNQUOTE(JSON_EXTRACT(details, '$.key')) = ? LIMIT 1");
            $statement->execute([$key]);
            $receipt = $statement->fetch();
            if ($receipt) {
                $details = json_decode($receipt['details'], true, 8, JSON_THROW_ON_ERROR);
                if ((int) $receipt['actor_id'] !== $actor || !is_array($details)
                    || !isset($details['fingerprint'], $details['location']) || !is_string($details['fingerprint'])
                    || !is_string($details['location']) || !hash_equals($details['fingerprint'], $fingerprint)) {
                    throw new AccountingError('This save request does not match the previous attempt.');
                }
                return $details['location'];
            }
            $location = $operation();
            Database::audit($this->db, $actor, 'direct.save', [
                'key' => $key, 'fingerprint' => $fingerprint, 'location' => $location,
            ]);
            return $location;
        });
    }
}
