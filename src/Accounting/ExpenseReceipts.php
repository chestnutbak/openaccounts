<?php

declare(strict_types=1);

namespace OpenAccounts\Accounting;

use OpenAccounts\Infrastructure\Database;
use OpenAccounts\Authorization\DataEntryScope;
use OpenAccounts\Authorization\ScopedFundAccess;
use PDO;
use Psr\Http\Message\UploadedFileInterface;

final class ExpenseReceipts
{
    public function __construct(private PDO $db)
    {
    }

    public function isAttachable(int $journal): bool
    {
        $query = $this->db->prepare("SELECT 1 FROM journals j JOIN journal_lines l ON l.journal_id = j.id
            JOIN accounts a ON a.id = l.account_id
            WHERE j.id = ? AND j.status = 'posted' AND (
                (l.side = 'debit' AND a.category = 'expense') OR
                (l.side = 'credit' AND a.category = 'income' AND EXISTS (
                    SELECT 1 FROM journal_lines m JOIN money_accounts ma ON ma.account_id = m.account_id
                    WHERE m.journal_id = j.id AND m.side = 'debit'
                ))
            ) LIMIT 1");
        $query->execute([$journal]);
        return (bool) $query->fetchColumn();
    }

    /** @return list<array{id: int, created_at: string, media_type: string, size_bytes: int}> */
    public function forJournal(int $journal, bool $includeRemoved = false): array
    {
        $journals = [$journal];
        if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 10) {
            $parent = $this->db->prepare("SELECT target_id FROM correction_requests WHERE target_type = 'journal' AND status = 'approved' AND replacement_id = ?");
            while (true) {
                $parent->execute([$journal]);
                $previous = $parent->fetchColumn();
                if ($previous === false) {
                    break;
                }
                $journal = (int) $previous;
                if (in_array($journal, $journals, true)) {
                    throw new \RuntimeException('Correction history contains a cycle.');
                }
                $journals[] = $journal;
            }
        }
        $active = !$includeRemoved && (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 11 ? ' AND removed_at IS NULL' : '';
        $query = $this->db->prepare('SELECT id, created_at, media_type, OCTET_LENGTH(image_data) AS size_bytes FROM expense_receipts WHERE journal_id IN ('.implode(',', array_fill(0, count($journals), '?')).')'.$active.' ORDER BY id');
        $query->execute($journals);
        return $query->fetchAll();
    }

    /** @return list<array{id: int, created_at: string, media_type: string, size_bytes: int}> */
    public function forJournalOnly(int $journal): array
    {
        $query = $this->db->prepare('SELECT id, created_at, media_type, OCTET_LENGTH(image_data) AS size_bytes FROM expense_receipts WHERE journal_id = ? AND removed_at IS NULL ORDER BY id');
        $query->execute([$journal]);
        return $query->fetchAll();
    }

    /** @return array{media_type: string, image_data: string} */
    public function image(int $id): array
    {
        $active = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() >= 11 ? ' AND removed_at IS NULL' : '';
        $query = $this->db->prepare('SELECT media_type, image_data FROM expense_receipts WHERE id = ?'.$active);
        $query->execute([$id]);
        $image = $query->fetch();
        if (!$image) {
            throw new AccountingError('Receipt image not found.');
        }
        return $image;
    }

    /** @return array{media_type: string, image_data: string} */
    public function imageForCreator(int $actor, int $id): array
    {
        $query = $this->db->prepare('SELECT r.media_type, r.image_data FROM expense_receipts r JOIN journals j ON j.id = r.journal_id WHERE r.id = ? AND j.created_by = ? AND r.created_by = ? AND r.removed_at IS NULL AND '.DataEntryScope::JOURNAL);
        $query->execute([$id, $actor, $actor]);
        $image = $query->fetch();
        if (!$image) {
            throw new AccountingError('Receipt image not found.');
        }
        return $image;
    }

    public function add(int $actor, int $journal, UploadedFileInterface $upload, string $key): int
    {
        if (!preg_match('/^[a-f0-9]{64}$/D', $key)) {
            throw new AccountingError('Reload the form before adding a receipt.');
        }
        if ($upload->getError() !== UPLOAD_ERR_OK || $upload->getSize() === null || $upload->getSize() < 1 || $upload->getSize() > 4 * 1024 * 1024) {
            throw new AccountingError('Choose a JPEG, PNG, or PDF receipt no larger than 4 MB.');
        }
        $stream = $upload->getStream();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }
        $data = $stream->getContents();
        if (strlen($data) !== $upload->getSize()) {
            throw new AccountingError('The receipt image could not be read completely.');
        }
        if (str_starts_with($data, '%PDF-') && preg_match('/%%EOF\s*$/D', $data)) {
            $mediaType = 'application/pdf';
        } else {
            $info = @getimagesizefromstring($data);
            $type = is_array($info) ? $info[2] : null;
            if (!in_array($type, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true) || $info[0] < 1 || $info[1] < 1 || $info[0] * $info[1] > 12000000) {
                throw new AccountingError('Choose a valid JPEG, PNG, or PDF receipt. Images may be at most 12 megapixels.');
            }
            $decoded = @imagecreatefromstring($data);
            if ($decoded === false) {
                throw new AccountingError('The receipt image could not be decoded.');
            }
            imagedestroy($decoded);
            $mediaType = $type === IMAGETYPE_JPEG ? 'image/jpeg' : 'image/png';
        }
        $hash = hash('sha256', $data);
        return Database::transaction($this->db, function () use ($actor, $journal, $key, $data, $mediaType, $hash): int {
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $user = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $user->execute([$actor]);
            $role = $user->fetchColumn();
            if ($role === 'data_entry') {
                if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 17) {
                    throw new AccountingError('You do not have permission to add receipts.');
                }
                $owner = $this->db->prepare('SELECT j.id FROM journals j WHERE j.id = ? AND j.created_by = ? AND '.DataEntryScope::JOURNAL.' FOR UPDATE');
                $owner->execute([$journal, $actor]);
                if (!$owner->fetchColumn()) {
                    throw new AccountingError('You do not have permission to add receipts.');
                }
            } elseif ($role === 'fund_lead') {
                if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 21
                    || !(new ScopedFundAccess($this->db))->canCreateExpenseOnJournal($actor, $journal)) {
                    throw new AccountingError('You do not have permission to add receipts.');
                }
            } elseif (!in_array($role, ['admin', 'accountant'], true)) {
                throw new AccountingError('You do not have permission to add receipts.');
            }
            $version = (int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn();
            if ($mediaType === 'application/pdf' && $version < 11) {
                throw new AccountingError('PDF receipts need a database update.');
            }
            $existing = $this->db->prepare('SELECT id, journal_id, sha256, created_by'.($version >= 11 ? ', removed_at' : '').' FROM expense_receipts WHERE request_key = ?');
            $existing->execute([$key]);
            $receipt = $existing->fetch();
            if ($receipt) {
                if ((int) $receipt['journal_id'] !== $journal || (int) $receipt['created_by'] !== $actor || !hash_equals($receipt['sha256'], $hash)) {
                    throw new AccountingError('This receipt request was already used for different data.');
                }
                if ($version >= 11 && $receipt['removed_at'] !== null) {
                    throw new AccountingError('This receipt was removed; choose it again to add it.');
                }
                return (int) $receipt['id'];
            }
            if (!$this->isAttachable($journal)) {
                throw new AccountingError('Receipts can only be attached to a posted income or expense.');
            }
            $insert = $this->db->prepare('INSERT INTO expense_receipts (journal_id, media_type, image_data, sha256, request_key, created_by) VALUES (?, ?, ?, ?, ?, ?)');
            $insert->execute([$journal, $mediaType, $data, $hash, $key, $actor]);
            $id = (int) $this->db->lastInsertId();
            Database::audit($this->db, $actor, 'expense.receipt_added', ['journal' => $journal, 'receipt' => $id]);
            return $id;
        });
    }

    public function remove(int $actor, int $journal, int $receipt): void
    {
        Database::transaction($this->db, function () use ($actor, $journal, $receipt): void {
            $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
            $user = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
            $user->execute([$actor]);
            if (!in_array($user->fetchColumn(), ['admin', 'accountant'], true)) {
                throw new AccountingError('You do not have permission to remove receipts.');
            }
            if ((int) $this->db->query('SELECT schema_version FROM installation WHERE id = 1')->fetchColumn() < 11) {
                throw new AccountingError('Removing receipts needs a database update.');
            }
            if (!in_array($receipt, array_map('intval', array_column($this->forJournal($journal, true), 'id')), true)) {
                throw new AccountingError('Receipt not found on this expense.');
            }
            $update = $this->db->prepare('UPDATE expense_receipts SET removed_at = CURRENT_TIMESTAMP, removed_by = ? WHERE id = ? AND removed_at IS NULL');
            $update->execute([$actor, $receipt]);
            if ($update->rowCount() === 1) {
                Database::audit($this->db, $actor, 'expense.receipt_removed', ['journal' => $journal, 'receipt' => $receipt]);
            }
        });
    }
}
