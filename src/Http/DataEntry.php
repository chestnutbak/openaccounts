<?php

declare(strict_types=1);

namespace OpenAccounts\Http;

use OpenAccounts\Accounting\AccountingError;
use OpenAccounts\Authorization\DataEntryScope;
use PDO;

final class DataEntry
{
    public function __construct(private PDO $db)
    {
    }

    /** @return array<string, mixed> */
    public function options(): array
    {
        $accounts = $this->db->query('SELECT a.id, a.name FROM accounts a JOIN money_accounts m ON m.account_id = a.id WHERE a.active = 1 AND a.is_group = 0 ORDER BY a.name, a.id')->fetchAll();
        $funds = $this->db->query('SELECT f.id, f.name, f.account_id FROM funds f JOIN accounts a ON a.id = f.account_id WHERE f.active = 1 AND a.active = 1 ORDER BY f.name, f.id')->fetchAll();
        $categories = $this->db->query("SELECT id, name, category FROM accounts WHERE active = 1 AND is_group = 0 AND currency IS NULL AND category IN ('income', 'expense') AND code NOT IN ('4100', '4200', '5100', '5200', '5300') ORDER BY name, id")->fetchAll();
        return ['accounts' => $accounts, 'funds' => $funds, 'categories' => $categories];
    }

    /** @return array<string, mixed> */
    public function dashboard(int $actor, string $start, string $end): array
    {
        $count = $this->db->prepare('SELECT COUNT(*) FROM journals j WHERE j.created_by = ? AND j.entry_date BETWEEN ? AND ? AND '.DataEntryScope::JOURNAL);
        $count->execute([$actor, $start, $end]);
        $recent = $this->db->prepare('SELECT j.id, j.entry_date, j.description, j.status FROM journals j WHERE j.created_by = ? AND j.entry_date BETWEEN ? AND ? AND '.DataEntryScope::JOURNAL.' ORDER BY j.entry_date DESC, j.id DESC LIMIT 10');
        $recent->execute([$actor, $start, $end]);
        $missing = $this->db->prepare("SELECT j.id, j.entry_date, j.description FROM journals j
            WHERE j.created_by = ? AND j.entry_date BETWEEN ? AND ? AND ".DataEntryScope::JOURNAL."
              AND EXISTS (SELECT 1 FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.journal_id = j.id AND l.side = 'debit' AND a.category = 'expense')
              AND NOT EXISTS (SELECT 1 FROM expense_receipts r WHERE r.journal_id = j.id AND r.created_by = j.created_by AND r.removed_at IS NULL)
            ORDER BY j.entry_date DESC, j.id DESC LIMIT 10");
        $missing->execute([$actor, $start, $end]);
        return ['posted_count' => (int) $count->fetchColumn(), 'recent' => $recent->fetchAll(), 'missing' => $missing->fetchAll()];
    }

    /** @return array<string, mixed> */
    public function journal(int $actor, int $id): array
    {
        $query = $this->db->prepare('SELECT j.id, j.entry_date, j.description, j.status FROM journals j WHERE j.id = ? AND j.created_by = ? AND '.DataEntryScope::JOURNAL);
        $query->execute([$id, $actor]);
        $journal = $query->fetch();
        if (!$journal) {
            throw new AccountingError('Entry not found.');
        }
        $lines = $this->db->prepare('SELECT a.name, l.side, l.currency, l.amount FROM journal_lines l JOIN accounts a ON a.id = l.account_id WHERE l.journal_id = ? ORDER BY l.id');
        $lines->execute([$id]);
        $receipts = $this->db->prepare('SELECT id, media_type, created_at, OCTET_LENGTH(image_data) AS size_bytes FROM expense_receipts WHERE journal_id = ? AND created_by = ? AND removed_at IS NULL ORDER BY id');
        $receipts->execute([$id, $actor]);
        return ['journal' => $journal, 'lines' => $lines->fetchAll(), 'receipts' => $receipts->fetchAll()];
    }
}
