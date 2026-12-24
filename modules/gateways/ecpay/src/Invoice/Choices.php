<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use PDO;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 客戶於客戶中心選擇的發票開立方式。
 *
 * 每位客戶一筆，內容為開立方式與對應的載具條碼、捐贈碼或統一編號。
 */
final class Choices
{
    public const TABLE = 'mod_ecpay_invoice_choices';

    /** 資料表的欄位與索引，供診斷報告檢查資料表結構。 */
    public const COLUMNS = ['client_id', 'kind', 'value', 'title', 'checks', 'checks_since', 'updated_at'];
    public const INDEXES = ['PRIMARY'];

    public const KINDS = [Buyer::MEMBER, Buyer::MOBILE, Buyer::CITIZEN, Buyer::DONATION, Buyer::COMPANY];

    /** 每位客戶於期間內可向綠界驗證的次數。 */
    private const CHECK_LIMIT = 5;
    private const CHECK_SECONDS = 600;

    private bool $tableReady = false;

    public function __construct(private readonly PDO $pdo)
    {
    }

    /**
     * 檢查開立方式與內容。
     *
     * @return array{kind: string, value: string, title: string}|string 格式不符時回傳原因的代碼
     */
    public static function normalize(string $kind, string $value, string $title): array|string
    {
        $value = trim($value);

        switch ($kind) {
            case Buyer::MEMBER:
                return ['kind' => $kind, 'value' => '', 'title' => ''];
            case Buyer::MOBILE:
                $barcode = Buyer::barcode($value);

                return $barcode === null ? 'barcode' : ['kind' => $kind, 'value' => $barcode, 'title' => ''];
            case Buyer::CITIZEN:
                $certificate = Buyer::certificate($value);

                return $certificate === null ? 'certificate' : ['kind' => $kind, 'value' => $certificate, 'title' => ''];
            case Buyer::DONATION:
                return Buyer::validLoveCode($value) ? ['kind' => $kind, 'value' => $value, 'title' => ''] : 'love_code';
            case Buyer::COMPANY:
                return TaxId::valid($value)
                    ? ['kind' => $kind, 'value' => $value, 'title' => Payload::text($title, Buyer::NAME_MAX)]
                    : 'tax_id';
            default:
                return 'kind';
        }
    }

    /**
     * @return array{kind: string, value: string, title: string}|null 客戶尚未選擇時回傳 null
     */
    public function find(int $clientId): ?array
    {
        try {
            $row = $this->pdo->prepare('SELECT kind, value, title FROM ' . self::TABLE . ' WHERE client_id = ? LIMIT 1');
            $row->execute([$clientId]);
            $row = $row->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        if (!is_array($row) || !in_array($row['kind'], self::KINDS, true)) {
            return null;
        }

        return ['kind' => (string) $row['kind'], 'value' => (string) $row['value'], 'title' => (string) $row['title']];
    }

    /**
     * @param array{kind: string, value: string, title: string} $choice
     */
    public function save(int $clientId, array $choice, int $now): void
    {
        $this->ensureTable();

        $updated = $this->pdo->prepare('UPDATE ' . self::TABLE . ' SET kind = ?, value = ?, title = ?, updated_at = ? WHERE client_id = ?');
        $updated->execute([$choice['kind'], $choice['value'], $choice['title'], $now, $clientId]);
        if ($updated->rowCount() > 0 || $this->exists($clientId)) {
            return;
        }

        try {
            $this->pdo->prepare(
                'INSERT INTO ' . self::TABLE . ' (client_id, kind, value, title, checks, checks_since, updated_at) VALUES (?, ?, ?, ?, 0, 0, ?)'
            )->execute([$clientId, $choice['kind'], $choice['value'], $choice['title'], $now]);
        } catch (\Throwable) {
            // 同時送出的另一個請求已新增，以其內容為準。
        }
    }

    /**
     * 刪除客戶的紀錄。資料表不存在時不處理。
     *
     * @return bool 是否有刪除
     */
    public function delete(int $clientId): bool
    {
        try {
            $deleted = $this->pdo->prepare('DELETE FROM ' . self::TABLE . ' WHERE client_id = ?');
            $deleted->execute([$clientId]);

            return $deleted->rowCount() > 0;
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 登記一次向綠界的驗證。期間內超過次數上限時回傳 false，不計入。
     */
    public function allowCheck(int $clientId, int $now): bool
    {
        $this->ensureTable();

        if (!$this->exists($clientId)) {
            try {
                $this->pdo->prepare(
                    'INSERT INTO ' . self::TABLE . ' (client_id, kind, value, title, checks, checks_since, updated_at) VALUES (?, ?, ?, ?, 0, 0, ?)'
                )->execute([$clientId, '', '', '', $now]);
            } catch (\Throwable) {
                // 已由另一個請求新增。
            }
        }

        $reset = $this->pdo->prepare('UPDATE ' . self::TABLE . ' SET checks = 0, checks_since = ? WHERE client_id = ? AND checks_since < ?');
        $reset->execute([$now, $clientId, $now - self::CHECK_SECONDS]);

        $counted = $this->pdo->prepare('UPDATE ' . self::TABLE . ' SET checks = checks + 1 WHERE client_id = ? AND checks < ?');
        $counted->execute([$clientId, self::CHECK_LIMIT]);

        return $counted->rowCount() === 1;
    }

    public function ensureTable(): void
    {
        if ($this->tableReady) {
            return;
        }

        try {
            $this->pdo->query('SELECT client_id FROM ' . self::TABLE . ' LIMIT 1');
        } catch (\Throwable) {
            $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
            $this->pdo->exec(
                'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                    client_id INT NOT NULL,
                    kind VARCHAR(10) NOT NULL DEFAULT \'\',
                    value VARCHAR(20) NOT NULL DEFAULT \'\',
                    title VARCHAR(' . Buyer::NAME_MAX . ') NOT NULL DEFAULT \'\',
                    checks INT NOT NULL DEFAULT 0,
                    checks_since BIGINT NOT NULL DEFAULT 0,
                    updated_at BIGINT NOT NULL,
                    PRIMARY KEY (client_id)
                )' . ($mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '')
            );
        }

        $this->tableReady = true;
    }

    private function exists(int $clientId): bool
    {
        $row = $this->pdo->prepare('SELECT client_id FROM ' . self::TABLE . ' WHERE client_id = ? LIMIT 1');
        $row->execute([$clientId]);

        return $row->fetchColumn() !== false;
    }
}
