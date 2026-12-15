<?php

declare(strict_types=1);

namespace OpenAccounts\Infrastructure;

use OpenAccounts\Accounting\AccountingError;
use PDO;

final class DataEntryPreferences
{
    private const TYPES = ['summary', 'missing', 'recent'];

    public function __construct(private PDO $db)
    {
    }

    /** @return list<array{type: string, visible: bool}> */
    public static function defaults(): array
    {
        return array_map(static fn (string $type): array => ['type' => $type, 'visible' => true], self::TYPES);
    }

    /** @param array<string, mixed> $input
     * @return list<array{type: string, visible: bool}>
     */
    public static function fromInput(array $input): array
    {
        if (array_diff(array_keys($input), ['csrf', 'action', 'order', 'visible']) !== []
            || !isset($input['order']) || !is_array($input['order']) || count($input['order']) !== count(self::TYPES)
            || array_diff(array_keys($input['order']), self::TYPES) !== []) {
            throw new \InvalidArgumentException('Invalid dashboard configuration.');
        }
        $visible = $input['visible'] ?? [];
        if (!is_array($visible) || array_diff(array_keys($visible), self::TYPES) !== []) {
            throw new \InvalidArgumentException('Invalid dashboard configuration.');
        }
        foreach ($visible as $value) {
            if ($value !== '1') {
                throw new \InvalidArgumentException('Invalid dashboard configuration.');
            }
        }
        $ordered = [];
        foreach (self::TYPES as $type) {
            $rank = $input['order'][$type] ?? null;
            if (!is_string($rank) || !in_array($rank, ['1', '2', '3'], true) || isset($ordered[$rank])) {
                throw new \InvalidArgumentException('Invalid dashboard configuration.');
            }
            $ordered[$rank] = ['type' => $type, 'visible' => isset($visible[$type])];
        }
        ksort($ordered);
        return array_values($ordered);
    }

    /** @return list<array{type: string, visible: bool}>|null */
    public function load(int $actor): ?array
    {
        $statement = $this->db->prepare('SELECT widgets_json FROM data_entry_dashboard_preferences WHERE user_id = ?');
        $statement->execute([$actor]);
        $json = $statement->fetchColumn();
        if ($json === false) {
            return null;
        }
        try {
            if (!is_string($json) || strlen($json) > 1024) {
                throw new \InvalidArgumentException('Invalid dashboard configuration.');
            }
            $widgets = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
            return self::validate($widgets);
        } catch (\JsonException|\InvalidArgumentException $e) {
            throw new \UnexpectedValueException('Stored dashboard configuration is invalid.', 0, $e);
        }
    }

    /** @param array<mixed> $widgets */
    public function save(int $actor, array $widgets): void
    {
        $validated = self::validate($widgets);
        Database::transaction($this->db, function () use ($actor, $validated): void {
            $this->authorize($actor);
            $query = $this->db->prepare('INSERT INTO data_entry_dashboard_preferences (user_id, widgets_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE widgets_json = VALUES(widgets_json)');
            $query->execute([$actor, json_encode($validated, JSON_THROW_ON_ERROR)]);
        });
    }

    public function reset(int $actor): void
    {
        Database::transaction($this->db, function () use ($actor): void {
            $this->authorize($actor);
            $this->db->prepare('DELETE FROM data_entry_dashboard_preferences WHERE user_id = ?')->execute([$actor]);
        });
    }

    private function authorize(int $actor): void
    {
        $this->db->query('SELECT id FROM company WHERE id = 1 FOR UPDATE')->fetch();
        $query = $this->db->prepare('SELECT role FROM users WHERE id = ? FOR UPDATE');
        $query->execute([$actor]);
        if ($query->fetchColumn() !== 'data_entry') {
            throw new AccountingError('You do not have permission to change this dashboard.');
        }
    }

    /** @return list<array{type: string, visible: bool}> */
    private static function validate(mixed $widgets): array
    {
        if (!is_array($widgets) || !array_is_list($widgets) || count($widgets) !== count(self::TYPES)) {
            throw new \InvalidArgumentException('Invalid dashboard configuration.');
        }
        $seen = [];
        foreach ($widgets as $widget) {
            if (!is_array($widget) || count($widget) !== 2 || !isset($widget['type'], $widget['visible'])
                || !is_string($widget['type']) || !in_array($widget['type'], self::TYPES, true)
                || !is_bool($widget['visible']) || isset($seen[$widget['type']])) {
                throw new \InvalidArgumentException('Invalid dashboard configuration.');
            }
            $seen[$widget['type']] = true;
        }
        return $widgets;
    }
}
