<?php

declare(strict_types=1);

namespace OpenAccounts\Infrastructure;

use PDO;

/**
 * Stores preferences only; callers must authorize the user ID themselves.
 *
 * Widgets have a "type" and a "filters" map. Snapshot requires 2–4 distinct
 * metric_keys. Spotlight requires exactly one positive account_id or fund_id.
 * Categories requires direction (income or expense) and optionally
 * fund_id. Recent activity accepts at most one account_id or fund_id and an
 * optional integer limit from 5 to 10. Funds/accounts, attention and upcoming
 * have no filters. The active Home period is not stored here.
 *
 * An empty list is a saved configuration; null means none exists.
 *
 * @phpstan-type Widget array{type: string, filters: array<string, int|string|list<string>>}
 */
final class DashboardPreferences
{
    private const MAX_WIDGETS = 24;
    private const MAX_BYTES = 16384;
    private const TYPES = [
        'snapshot', 'spotlight', 'funds_accounts', 'categories', 'recent_activity', 'attention', 'upcoming',
    ];
    private const METRIC_KEYS = [
        'cash_balance', 'general_fund_available', 'designated_funds_total',
        'period_income', 'period_expenses', 'net_change', 'bank_fund_sync',
    ];

    public function __construct(private PDO $db)
    {
    }

    /** @param array<mixed> $widgets */
    public function save(int $userId, array $widgets): void
    {
        self::userId($userId);
        $validated = self::validate($widgets);
        $encoded = json_encode(array_map(
            static fn (array $widget): array => ['type' => $widget['type'], 'filters' => (object) $widget['filters']],
            $validated,
        ), JSON_THROW_ON_ERROR);
        if (strlen($encoded) > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Dashboard preferences are too large.');
        }
        $statement = $this->db->prepare('INSERT INTO user_dashboard_preferences (user_id, widgets_json) VALUES (?, ?) ON DUPLICATE KEY UPDATE widgets_json = VALUES(widgets_json)');
        $statement->execute([$userId, $encoded]);
    }

    /** @return list<Widget>|null */
    public function load(int $userId): ?array
    {
        self::userId($userId);
        $statement = $this->db->prepare('SELECT widgets_json FROM user_dashboard_preferences WHERE user_id = ?');
        $statement->execute([$userId]);
        $json = $statement->fetchColumn();
        if ($json === false) {
            return null;
        }
        if (!is_string($json) || strlen($json) > self::MAX_BYTES) {
            throw new \UnexpectedValueException('Stored dashboard preferences are invalid.');
        }
        try {
            $decoded = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
            if (!is_array($decoded)) {
                throw new \InvalidArgumentException('Expected a widget list.');
            }
            $widgets = [];
            foreach ($decoded as $widget) {
                if (!$widget instanceof \stdClass || !isset($widget->filters) || !$widget->filters instanceof \stdClass) {
                    throw new \InvalidArgumentException('Expected widget and filter objects.');
                }
                $entry = get_object_vars($widget);
                $entry['filters'] = get_object_vars($widget->filters);
                $widgets[] = $entry;
            }
            return self::validate($widgets);
        } catch (\JsonException|\InvalidArgumentException $e) {
            throw new \UnexpectedValueException('Stored dashboard preferences are invalid.', 0, $e);
        }
    }

    public function reset(int $userId): void
    {
        self::userId($userId);
        $statement = $this->db->prepare('DELETE FROM user_dashboard_preferences WHERE user_id = ?');
        $statement->execute([$userId]);
    }

    private static function userId(int $userId): void
    {
        if ($userId < 1) {
            throw new \InvalidArgumentException('User ID must be positive.');
        }
    }

    /** @param array<mixed> $widgets
     * @return list<Widget>
     */
    private static function validate(array $widgets): array
    {
        if (!array_is_list($widgets) || count($widgets) > self::MAX_WIDGETS) {
            throw new \InvalidArgumentException('Invalid dashboard widget list.');
        }
        foreach ($widgets as $widget) {
            if (!is_array($widget) || count($widget) !== 2 || !array_key_exists('type', $widget) || !array_key_exists('filters', $widget)
                || !is_string($widget['type']) || !in_array($widget['type'], self::TYPES, true) || !is_array($widget['filters'])) {
                throw new \InvalidArgumentException('Invalid dashboard widget.');
            }
            $filters = $widget['filters'];
            $allowed = match ($widget['type']) {
                'snapshot' => ['metric_keys'],
                'spotlight' => ['account_id', 'fund_id'],
                'categories' => ['direction', 'fund_id'],
                'recent_activity' => ['account_id', 'fund_id', 'limit'],
                default => [],
            };
            foreach ($filters as $name => $value) {
                if (!in_array($name, $allowed, true)) {
                    throw new \InvalidArgumentException('Invalid dashboard widget filter.');
                }
                if (in_array($name, ['account_id', 'fund_id'], true) && (!is_int($value) || $value < 1)) {
                    throw new \InvalidArgumentException('Invalid dashboard widget filter.');
                }
            }
            if ($widget['type'] === 'snapshot') {
                $metrics = $filters['metric_keys'] ?? null;
                if (!is_array($metrics) || !array_is_list($metrics) || count($metrics) < 2 || count($metrics) > 4) {
                    throw new \InvalidArgumentException('Invalid snapshot metrics.');
                }
                foreach ($metrics as $metric) {
                    if (!is_string($metric) || !in_array($metric, self::METRIC_KEYS, true)) {
                        throw new \InvalidArgumentException('Invalid snapshot metrics.');
                    }
                }
                if (count(array_unique($metrics)) !== count($metrics)) {
                    throw new \InvalidArgumentException('Duplicate snapshot metric.');
                }
            }
            if ($widget['type'] === 'spotlight' && count($filters) !== 1) {
                throw new \InvalidArgumentException('Spotlight requires one account or fund.');
            }
            if ($widget['type'] === 'categories' && (!isset($filters['direction']) || !in_array($filters['direction'], ['income', 'expense'], true))) {
                throw new \InvalidArgumentException('Invalid category direction.');
            }
            if ($widget['type'] === 'recent_activity') {
                if (isset($filters['account_id'], $filters['fund_id'])) {
                    throw new \InvalidArgumentException('Activity accepts one account or fund.');
                }
                if (array_key_exists('limit', $filters) && (!is_int($filters['limit']) || $filters['limit'] < 5 || $filters['limit'] > 10)) {
                    throw new \InvalidArgumentException('Invalid activity limit.');
                }
            }
        }
        return $widgets;
    }
}
