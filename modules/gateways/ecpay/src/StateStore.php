<?php

declare(strict_types=1);

namespace WhmcsEcpay;

use PDO;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 模組的狀態紀錄表：已寄出的管理員通知、已回報的對帳差異與每日對帳的進度。
 */
final class StateStore
{
    public const TABLE = 'mod_ecpay_state';

    private const NAME_MAX = 100;

    private bool $tableReady = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromWhmcs(): self
    {
        return new self(\WHMCS\Database\Capsule::connection()->getPdo());
    }

    /**
     * 登記一個名稱。同一名稱僅第一次呼叫回傳 true。
     */
    public function claim(string $name, int $now): bool
    {
        $name = self::name($name);
        $this->ensureTable();

        if ($this->exists($name)) {
            return false;
        }

        try {
            $this->run(
                'INSERT INTO ' . self::TABLE . ' (name, value, updated_at) VALUES (?, ?, ?)',
                [$name, '', $now]
            );
        } catch (\Throwable $e) {
            // 同時登記時僅一方寫入成功。
            if ($this->exists($name)) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /** 資料表不存在或沒有這筆紀錄時回傳 null，不建表。 */
    public function get(string $name): ?string
    {
        try {
            $row = $this->run(
                'SELECT value FROM ' . self::TABLE . ' WHERE name = ? LIMIT 1',
                [self::name($name)]
            )->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        return is_array($row) ? (string) $row['value'] : null;
    }

    public function put(string $name, string $value, int $now): void
    {
        $name = self::name($name);
        $this->ensureTable();

        if ($this->exists($name)) {
            $this->run(
                'UPDATE ' . self::TABLE . ' SET value = ?, updated_at = ? WHERE name = ?',
                [$value, $now, $name]
            );

            return;
        }

        try {
            $this->run(
                'INSERT INTO ' . self::TABLE . ' (name, value, updated_at) VALUES (?, ?, ?)',
                [$name, $value, $now]
            );
        } catch (\Throwable $e) {
            if (!$this->exists($name)) {
                throw $e;
            }
            $this->run(
                'UPDATE ' . self::TABLE . ' SET value = ?, updated_at = ? WHERE name = ?',
                [$value, $now, $name]
            );
        }
    }

    /**
     * 名稱以指定字串開頭、且於指定時間之後寫入的筆數。資料表不存在時為 0。
     *
     * @param string|null $value 指定時僅計入內容相同的紀錄
     */
    public function countSince(string $prefix, int $since, ?string $value = null): int
    {
        if (self::like($prefix) === '%') {
            return 0;
        }

        try {
            $row = $this->run(
                'SELECT COUNT(*) AS total FROM ' . self::TABLE . ' WHERE name LIKE ? AND updated_at >= ?'
                    . ($value === null ? '' : ' AND value = ?'),
                $value === null ? [self::like($prefix), $since] : [self::like($prefix), $since, $value]
            )->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return 0;
        }

        return is_array($row) ? (int) $row['total'] : 0;
    }

    /**
     * 名稱以指定字串開頭的紀錄，由新到舊。資料表不存在時為空陣列。
     *
     * @return list<array{name: string, value: string, updatedAt: int}>
     */
    public function recent(string $prefix, int $limit): array
    {
        if (self::like($prefix) === '%') {
            return [];
        }

        try {
            $rows = $this->run(
                'SELECT name, value, updated_at FROM ' . self::TABLE . '
                  WHERE name LIKE ? ORDER BY updated_at DESC, name ASC LIMIT ' . max(1, min($limit, 200)),
                [self::like($prefix)]
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }

        return array_map(static fn (array $row): array => [
            'name' => (string) $row['name'],
            'value' => (string) $row['value'],
            'updatedAt' => (int) $row['updated_at'],
        ], $rows);
    }

    /** 刪除名稱以指定字串開頭、且早於指定時間的紀錄。 */
    public function prune(string $prefix, int $before): void
    {
        if (self::like($prefix) === '%') {
            return;
        }

        try {
            $this->run(
                'DELETE FROM ' . self::TABLE . ' WHERE name LIKE ? AND updated_at < ?',
                [self::like($prefix), $before]
            );
        } catch (\Throwable) {
            // 資料表不存在時沒有可刪除的紀錄
        }
    }

    private function exists(string $name): bool
    {
        $row = $this->run(
            'SELECT name FROM ' . self::TABLE . ' WHERE name = ? LIMIT 1',
            [$name]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row);
    }

    private function ensureTable(): void
    {
        if ($this->tableReady) {
            return;
        }

        try {
            $this->run('SELECT name, value, updated_at FROM ' . self::TABLE . ' LIMIT 1');
        } catch (\Throwable) {
            $columns = '
                name VARCHAR(' . self::NAME_MAX . ') NOT NULL,
                value TEXT NOT NULL,
                updated_at BIGINT NOT NULL,
                PRIMARY KEY (name)';

            $this->run(
                $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql'
                    ? 'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (' . $columns
                        . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
                    : 'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (' . $columns . ')'
            );
        }

        $this->tableReady = true;
    }

    /** 名稱僅保留英數字與少數符號，並限制長度。 */
    private static function name(string $name): string
    {
        return substr((string) preg_replace('/[^0-9A-Za-z:._\-]/', '_', $name), 0, self::NAME_MAX);
    }

    /** 前綴不含 LIKE 的萬用字元。 */
    private static function like(string $prefix): string
    {
        return (string) preg_replace('/[^0-9A-Za-z:.\-]/', '', $prefix) . '%';
    }

    /**
     * @param list<mixed> $args
     */
    private function run(string $sql, array $args = []): \PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false || $statement->execute($args) === false) {
            throw new \RuntimeException('Database query failed');
        }

        return $statement;
    }
}
