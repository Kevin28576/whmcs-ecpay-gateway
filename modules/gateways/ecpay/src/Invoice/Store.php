<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use PDO;
use PDOException;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 電子發票紀錄表與折讓紀錄表。
 *
 * 同一張帳單同時間僅能有一筆待開立或已開立的紀錄，由 active_key 的唯一索引限制；
 * 開立失敗或作廢後清除 active_key，該帳單即可再次開立；開立失敗後再次開立時沿用原紀錄與自訂編號。
 */
final class Store
{
    public const TABLE = 'mod_ecpay_invoices';
    public const ALLOWANCE_TABLE = 'mod_ecpay_invoice_allowances';

    /** 資料表的欄位與索引，供診斷報告檢查資料表結構。具名的索引僅建立於 MySQL 與 MariaDB。 */
    public const COLUMNS = [
        'id', 'invoice_id', 'active_key', 'relate_number', 'merchant_id', 'status', 'amount', 'tax_type', 'taxable_amount',
        'base_cents', 'refund_checked_at', 'refund_checked_amount', 'buyer', 'invoice_no', 'invoice_date', 'random_number',
        'message', 'attempts', 'next_try_at', 'locked_until', 'created_at', 'updated_at',
    ];
    public const INDEXES = ['PRIMARY', 'uq_relate', 'uq_active', 'idx_invoice', 'idx_queue'];
    public const ALLOWANCE_COLUMNS = ['id', 'record_id', 'allowance_no', 'amount', 'reason', 'status', 'tax_type', 'created_at', 'updated_at'];
    public const ALLOWANCE_INDEXES = ['PRIMARY', 'uq_allowance', 'idx_record'];

    public const QUEUED = 'queued';
    public const ISSUED = 'issued';
    public const FAILED = 'failed';
    public const VOID = 'void';

    /** 線上折讓：待買方同意、已取消、逾期未同意。 */
    public const PENDING = 'pending';
    public const CANCELLED = 'cancelled';
    public const EXPIRED = 'expired';

    /** 列表的篩選條件：已開立，但帳單已不是 Paid 狀態，或已退款的金額尚未折讓。 */
    public const ATTENTION = 'attention';

    private const MESSAGE_MAX = 255;

    private bool $tablesReady = false;

    /** tblaccounts 是否有 billingnoteid 欄位；尚未查詢時為 null。 */
    private ?bool $billingNotes = null;

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromWhmcs(): self
    {
        return new self(\WHMCS\Database\Capsule::connection()->getPdo());
    }

    /**
     * 新增一筆待開立的紀錄。
     *
     * @return int|null 紀錄編號；該帳單已有待開立或已開立的紀錄時回傳 null
     */
    public function enqueue(
        int $invoiceId,
        string $relateNumber,
        string $merchantId,
        int $now,
        ?int $nextTryAt = null,
        string $message = '',
    ): ?int {
        $this->ensureTables();

        $sql = 'INSERT INTO ' . self::TABLE . '
            (invoice_id, active_key, relate_number, merchant_id, status, message, next_try_at, created_at, updated_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)';

        $inserted = $this->write($sql, [
            $invoiceId, (string) $invoiceId, $relateNumber, $merchantId, self::QUEUED,
            mb_substr($message, 0, 255, 'UTF-8'), $nextTryAt ?? $now, $now, $now,
        ]);

        return $inserted === null ? null : (int) $this->pdo->lastInsertId();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function find(int $id): ?array
    {
        $this->ensureTables();
        $row = $this->run('SELECT * FROM ' . self::TABLE . ' WHERE id = ? LIMIT 1', [$id])->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::record($row) : null;
    }

    /**
     * 帳單的發票紀錄，由新到舊。
     *
     * @return list<array<string, mixed>>
     */
    public function forInvoice(int $invoiceId, int $limit = 20): array
    {
        $this->ensureTables();
        $rows = $this->run(
            'SELECT * FROM ' . self::TABLE . ' WHERE invoice_id = ? ORDER BY id DESC LIMIT ' . max(1, min($limit, 100)),
            [$invoiceId]
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::record(...), $rows);
    }

    /**
     * 取得處理權。同一筆紀錄於鎖定期間內僅一方取得。
     *
     * @param bool $countAttempt 是否計入開立的嘗試次數
     */
    public function claim(int $id, string $status, int $now, int $seconds, bool $countAttempt = false): bool
    {
        $this->ensureTables();
        $statement = $this->run(
            'UPDATE ' . self::TABLE . '
                SET locked_until = ?, updated_at = ?' . ($countAttempt ? ', attempts = attempts + 1' : '') . '
              WHERE id = ? AND status = ? AND (locked_until IS NULL OR locked_until < ?)',
            [$now + $seconds, $now, $id, $status, $now]
        );

        return $statement->rowCount() === 1;
    }

    /**
     * 帳單的退款金額換算為新臺幣。外幣帳單依發票金額與帳單幣別金額的比例換算。
     *
     * @param array<string, mixed> $record
     */
    public static function refundedTwd(array $record, float $refunded): int
    {
        if ($record['baseCents'] > 0 && $record['amount'] > 0) {
            $refunded = $refunded * $record['amount'] * 100 / $record['baseCents'];
        }

        return (int) round($refunded);
    }

    public function release(int $id, int $now): void
    {
        $this->run('UPDATE ' . self::TABLE . ' SET locked_until = NULL, updated_at = ? WHERE id = ?', [$now, $id]);
    }

    /**
     * 到期待處理的紀錄。
     *
     * @return list<array<string, mixed>>
     */
    public function due(int $now, int $limit): array
    {
        $this->ensureTables();
        $rows = $this->run(
            'SELECT * FROM ' . self::TABLE . '
              WHERE status = ? AND next_try_at <= ? AND (locked_until IS NULL OR locked_until < ?)
              ORDER BY next_try_at ASC, id ASC
              LIMIT ' . max(1, min($limit, 200)),
            [self::QUEUED, $now, $now]
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::record(...), $rows);
    }

    public function markIssued(
        int $id,
        string $merchantId,
        string $invoiceNo,
        string $invoiceDate,
        string $randomNumber,
        int $amount,
        string $buyer,
        int $now,
        string $taxType = '',
        int $taxableAmount = 0,
        int $baseCents = 0,
    ): void {
        $this->run(
            'UPDATE ' . self::TABLE . '
                SET status = ?, merchant_id = ?, invoice_no = ?, invoice_date = ?, random_number = ?, amount = ?, buyer = ?,
                    tax_type = ?, taxable_amount = ?, base_cents = ?,
                    message = ?, next_try_at = NULL, locked_until = NULL, updated_at = ?
              WHERE id = ?',
            [
                self::ISSUED, $merchantId, $invoiceNo, $invoiceDate, $randomNumber, $amount, mb_substr($buyer, 0, 60, 'UTF-8'),
                $taxType, $taxableAmount, $baseCents, '', $now, $id,
            ]
        );
    }

    /**
     * 已開立、帳單有退款交易且退款金額高於已折讓金額的發票，不含已依相同退款金額處理過者。
     *
     * @return list<array<string, mixed>>
     */
    public function refundCandidates(string $merchantId, int $limit): array
    {
        $this->ensureTables();

        $allowed = '(SELECT COALESCE(SUM(w.amount), 0) FROM ' . self::ALLOWANCE_TABLE . ' w
                      WHERE w.record_id = ' . self::TABLE . '.id AND w.status IN (?, ?))';
        $refunded = $this->refundedSql();

        $rows = $this->run(
            'SELECT * FROM ' . self::TABLE . '
              WHERE status = ? AND merchant_id = ?
                AND ' . $refunded . ' - ' . $allowed . ' >= 1
                AND (refund_checked_at IS NULL OR ' . $refunded . ' >= refund_checked_amount + 0.5)
              ORDER BY id ASC
              LIMIT ' . max(1, min($limit, 100)),
            [self::ISSUED, $merchantId, self::ISSUED, self::PENDING]
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::record(...), $rows);
    }

    /**
     * 記錄已依此退款金額處理。說明為空字串時保留原有的說明。
     */
    public function markRefundChecked(int $id, int $refunded, string $message, int $now): void
    {
        $this->run(
            'UPDATE ' . self::TABLE . ' SET refund_checked_at = ?, refund_checked_amount = ?'
                . ($message === '' ? '' : ', message = ?') . ' WHERE id = ?',
            $message === '' ? [$now, $refunded, $id] : [$now, $refunded, self::message($message), $id]
        );
    }

    public function reschedule(int $id, string $message, int $nextTryAt, int $now): void
    {
        $this->run(
            'UPDATE ' . self::TABLE . ' SET message = ?, next_try_at = ?, locked_until = NULL, updated_at = ? WHERE id = ?',
            [self::message($message), $nextTryAt, $now, $id]
        );
    }

    public function markFailed(int $id, string $message, int $now): void
    {
        $this->run(
            'UPDATE ' . self::TABLE . '
                SET status = ?, active_key = NULL, message = ?, next_try_at = NULL, locked_until = NULL, updated_at = ?
              WHERE id = ?',
            [self::FAILED, self::message($message), $now, $id]
        );
    }

    /**
     * 客戶刪除前的處理：該客戶尚未開立的紀錄列為開立失敗，其餘紀錄清除買方欄位。發票號碼與金額不變。
     *
     * @return int 變更的筆數
     */
    public function forgetClient(int $clientId, string $message, int $now): int
    {
        $invoices = 'invoice_id IN (SELECT id FROM tblinvoices WHERE userid = ?)';

        try {
            $cancelled = $this->run(
                'UPDATE ' . self::TABLE . '
                    SET status = ?, active_key = NULL, message = ?, next_try_at = NULL, locked_until = NULL, updated_at = ?
                  WHERE status = ? AND ' . $invoices,
                [self::FAILED, self::message($message), $now, self::QUEUED, $clientId]
            )->rowCount();
            $cleared = $this->run(
                'UPDATE ' . self::TABLE . ' SET buyer = ? WHERE buyer <> ? AND ' . $invoices,
                ['', '', $clientId]
            )->rowCount();
        } catch (\Throwable) {
            return 0;
        }

        return $cancelled + $cleared;
    }

    public function markVoid(int $id, string $message, int $now): void
    {
        $this->run(
            'UPDATE ' . self::TABLE . '
                SET status = ?, active_key = NULL, message = ?, next_try_at = NULL, locked_until = NULL, updated_at = ?
              WHERE id = ?',
            [self::VOID, self::message($message), $now, $id]
        );
    }

    /**
     * 將開立失敗的紀錄改回待開立，自訂編號不變。
     *
     * 綠界以自訂編號判斷重複：先前的請求已開立時，再次開立會得到重複的回覆，並依查詢結果登錄。
     *
     * @return bool 該帳單已有其他待開立或已開立的紀錄，或此筆不是失敗狀態時回傳 false
     */
    public function requeue(int $id, int $invoiceId, int $now, ?int $nextTryAt = null, string $message = ''): bool
    {
        $statement = $this->write(
            'UPDATE ' . self::TABLE . '
                SET status = ?, active_key = ?, attempts = 0, message = ?, next_try_at = ?, locked_until = NULL, updated_at = ?
              WHERE id = ? AND status = ?',
            [self::QUEUED, (string) $invoiceId, self::message($message), $nextTryAt ?? $now, $now, $id, self::FAILED]
        );

        return $statement !== null && $statement->rowCount() === 1;
    }

    /**
     * 帳單於指定特店開立失敗的紀錄，由新到舊。
     *
     * @return list<array<string, mixed>>
     */
    public function failedFor(int $invoiceId, string $merchantId, int $limit = 5): array
    {
        $this->ensureTables();
        $rows = $this->run(
            'SELECT * FROM ' . self::TABLE . '
              WHERE invoice_id = ? AND merchant_id = ? AND status = ?
              ORDER BY id DESC LIMIT ' . max(1, min($limit, 20)),
            [$invoiceId, $merchantId, self::FAILED]
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::record(...), $rows);
    }

    /**
     * @param string $filter 空字串、狀態，或 self::ATTENTION
     *
     * @return list<array<string, mixed>>
     */
    public function page(string $filter, string $search, int $limit, int $offset): array
    {
        $this->ensureTables();
        [$where, $args] = $this->conditions($filter, $search);

        $rows = $this->run(
            'SELECT * FROM ' . self::TABLE . $where . '
              ORDER BY id DESC
              LIMIT ' . max(1, min($limit, 200)) . ' OFFSET ' . max(0, $offset),
            $args
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::record(...), $rows);
    }

    public function count(string $filter, string $search = ''): int
    {
        $this->ensureTables();
        [$where, $args] = $this->conditions($filter, $search);

        return (int) $this->run('SELECT COUNT(*) FROM ' . self::TABLE . $where, $args)->fetchColumn();
    }

    /** 折讓單號已存在時不重複新增。 */
    public function addAllowance(
        int $recordId,
        string $allowanceNo,
        int $amount,
        string $reason,
        int $now,
        string $status = self::ISSUED,
        string $taxType = '',
    ): void {
        $this->ensureTables();

        $this->write(
            'INSERT INTO ' . self::ALLOWANCE_TABLE . '
                (record_id, allowance_no, amount, reason, status, tax_type, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
            [$recordId, $allowanceNo, $amount, mb_substr($reason, 0, 100, 'UTF-8'), $status, $taxType, $now, $now]
        );
    }

    /**
     * 依綠界的資料新增或更新折讓紀錄。
     */
    public function syncAllowance(int $recordId, string $allowanceNo, int $amount, bool $void, int $now): void
    {
        $this->addAllowance($recordId, $allowanceNo, $amount, '', $now);

        // 綠界未回傳金額時保留原有的金額。
        $this->run(
            'UPDATE ' . self::ALLOWANCE_TABLE . ' SET ' . ($amount > 0 ? 'amount = ' . $amount . ', ' : '')
                . 'status = ?, updated_at = ? WHERE allowance_no = ? AND record_id = ?',
            [$void ? self::VOID : self::ISSUED, $now, $allowanceNo, $recordId]
        );
    }

    /**
     * 已開立、屬於指定特店且發票號碼相符的紀錄。
     *
     * @return array<string, mixed>|null
     */
    public function findIssued(string $invoiceNo, string $merchantId): ?array
    {
        $this->ensureTables();
        $row = $this->run(
            'SELECT * FROM ' . self::TABLE . ' WHERE invoice_no = ? AND merchant_id = ? AND status = ? ORDER BY id DESC LIMIT 1',
            [$invoiceNo, $merchantId, self::ISSUED]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::record($row) : null;
    }

    /**
     * @return list<array{id: int, recordId: int, allowanceNo: string, amount: int, reason: string, status: string, taxType: string, createdAt: int}>
     */
    public function allowances(int $recordId): array
    {
        $this->ensureTables();
        $rows = $this->run(
            'SELECT * FROM ' . self::ALLOWANCE_TABLE . ' WHERE record_id = ? ORDER BY id ASC',
            [$recordId]
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::allowance(...), $rows);
    }

    /**
     * @return array{id: int, recordId: int, allowanceNo: string, amount: int, reason: string, status: string, taxType: string, createdAt: int}|null
     */
    public function findAllowance(int $id): ?array
    {
        $this->ensureTables();
        $row = $this->run('SELECT * FROM ' . self::ALLOWANCE_TABLE . ' WHERE id = ? LIMIT 1', [$id])->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::allowance($row) : null;
    }

    /**
     * @return array{id: int, recordId: int, allowanceNo: string, amount: int, reason: string, status: string, taxType: string, createdAt: int}|null
     */
    public function findAllowanceByNo(string $allowanceNo): ?array
    {
        $this->ensureTables();
        $row = $this->run('SELECT * FROM ' . self::ALLOWANCE_TABLE . ' WHERE allowance_no = ? LIMIT 1', [$allowanceNo])->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? self::allowance($row) : null;
    }

    /**
     * 已開立與待買方同意的折讓金額合計。
     *
     * @phpstan-impure
     */
    public function allowanceTotal(int $recordId): int
    {
        return $this->allowanceTotals([$recordId])[$recordId] ?? 0;
    }

    /**
     * 已開立與待買方同意的折讓金額，依課稅別合計。課稅別不明的折讓以空字串為鍵。
     *
     * @return array<string, int>
     */
    public function allowanceTotalsByTax(int $recordId): array
    {
        $this->ensureTables();
        $rows = $this->run(
            'SELECT tax_type, SUM(amount) AS total FROM ' . self::ALLOWANCE_TABLE . '
              WHERE record_id = ? AND status IN (?, ?)
              GROUP BY tax_type
              ORDER BY tax_type ASC',
            [$recordId, self::ISSUED, self::PENDING]
        )->fetchAll(PDO::FETCH_ASSOC);

        $totals = [];
        foreach ($rows as $row) {
            $totals[(string) $row['tax_type']] = (int) $row['total'];
        }

        return $totals;
    }

    /**
     * @param list<int> $recordIds
     *
     * @return array<int, int> 以紀錄編號為鍵，僅含有折讓的紀錄
     */
    public function allowanceTotals(array $recordIds): array
    {
        if ($recordIds === []) {
            return [];
        }

        $this->ensureTables();
        $rows = $this->run(
            'SELECT record_id, SUM(amount) AS total FROM ' . self::ALLOWANCE_TABLE . '
              WHERE record_id IN (' . implode(', ', array_fill(0, count($recordIds), '?')) . ') AND status IN (?, ?)
              GROUP BY record_id',
            [...$recordIds, self::ISSUED, self::PENDING]
        )->fetchAll(PDO::FETCH_ASSOC);

        $totals = [];
        foreach ($rows as $row) {
            $totals[(int) $row['record_id']] = (int) $row['total'];
        }

        return $totals;
    }

    public function voidAllowance(int $id, int $now): void
    {
        $this->setAllowanceStatus($id, self::VOID, $now);
    }

    /**
     * 變更折讓的狀態。
     *
     * @param list<string>|null $from 僅於目前狀態為其中之一時變更；null 為不限
     *
     * @return bool 是否有變更
     */
    public function setAllowanceStatus(int $id, string $status, int $now, ?array $from = null): bool
    {
        if ($from === []) {
            return false;
        }

        $statement = $this->run(
            'UPDATE ' . self::ALLOWANCE_TABLE . ' SET status = ?, updated_at = ? WHERE id = ? AND status <> ?'
                . ($from === null ? '' : ' AND status IN (' . implode(', ', array_fill(0, count($from), '?')) . ')'),
            [$status, $now, $id, $status, ...($from ?? [])]
        );

        return $statement->rowCount() > 0;
    }

    /** 記錄折讓的最後處理時間。 */
    public function touchAllowance(int $id, int $now): void
    {
        $this->run('UPDATE ' . self::ALLOWANCE_TABLE . ' SET updated_at = ? WHERE id = ?', [$now, $id]);
    }

    /**
     * 指定特店待買方同意、且建立時間早於指定時間的線上折讓，最久未處理的在前。
     *
     * @return list<array{id: int, recordId: int, allowanceNo: string, amount: int, reason: string, status: string, taxType: string, createdAt: int}>
     */
    public function pendingAllowances(int $before, int $limit, string $merchantId): array
    {
        $this->ensureTables();
        $rows = $this->run(
            'SELECT a.* FROM ' . self::ALLOWANCE_TABLE . ' a
              WHERE a.status = ? AND a.created_at <= ?
                AND a.record_id IN (SELECT r.id FROM ' . self::TABLE . ' r WHERE r.merchant_id = ?)
              ORDER BY a.updated_at ASC, a.id ASC LIMIT ' . max(1, min($limit, 50)),
            [self::PENDING, $before, $merchantId]
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::allowance(...), $rows);
    }

    /**
     * 客戶名下已開立或已作廢的發票，由新到舊。
     *
     * @return list<array<string, mixed>>
     */
    public function forClient(int $clientId, int $limit): array
    {
        $this->ensureTables();
        $rows = $this->run(
            'SELECT * FROM ' . self::TABLE . '
              WHERE status IN (?, ?) AND invoice_id IN (SELECT id FROM tblinvoices WHERE userid = ?)
              ORDER BY id DESC LIMIT ' . max(1, min($limit, 200)),
            [self::ISSUED, self::VOID, $clientId]
        )->fetchAll(PDO::FETCH_ASSOC);

        return array_map(self::record(...), $rows);
    }

    /**
     * 各狀態的筆數，供後台總覽頁顯示。資料表不存在時回傳 null，不建表。
     *
     * @param int $since 已開立與已作廢的統計起點（紀錄建立時間）
     *
     * @return array{queued: int, failed: int, issued: int, issuedAmount: int, void: int, attention: int}|null
     */
    public function stats(int $since): ?array
    {
        try {
            $this->run('SELECT id FROM ' . self::TABLE . ' LIMIT 1');
            $this->addMissingColumns();

            $row = $this->run(
                'SELECT SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS queued,
                        SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) AS failed,
                        SUM(CASE WHEN status = ? AND created_at >= ? THEN 1 ELSE 0 END) AS issued,
                        SUM(CASE WHEN status = ? AND created_at >= ? THEN amount ELSE 0 END) AS issued_amount,
                        SUM(CASE WHEN status = ? AND created_at >= ? THEN 1 ELSE 0 END) AS void
                   FROM ' . self::TABLE,
                [self::QUEUED, self::FAILED, self::ISSUED, $since, self::ISSUED, $since, self::VOID, $since]
            )->fetch(PDO::FETCH_ASSOC);

            [$where, $args] = $this->conditions(self::ATTENTION, '');
            $attention = (int) $this->run('SELECT COUNT(*) FROM ' . self::TABLE . $where, $args)->fetchColumn();
        } catch (\Throwable) {
            return null;
        }

        return [
            'queued' => (int) ($row['queued'] ?? 0),
            'failed' => (int) ($row['failed'] ?? 0),
            'issued' => (int) ($row['issued'] ?? 0),
            'issuedAmount' => (int) ($row['issued_amount'] ?? 0),
            'void' => (int) ($row['void'] ?? 0),
            'attention' => $attention,
        ];
    }

    public function ensureTables(): void
    {
        if ($this->tablesReady) {
            return;
        }

        try {
            $this->run('SELECT id FROM ' . self::TABLE . ' LIMIT 1');
            $this->run('SELECT id FROM ' . self::ALLOWANCE_TABLE . ' LIMIT 1');
        } catch (\Throwable) {
            $this->createTables();
        }
        $this->addMissingColumns();

        $this->tablesReady = true;
    }

    /** 較早版本建立的資料表補上後續新增的欄位。 */
    private function addMissingColumns(): void
    {
        $columns = [
            self::TABLE => [
                'tax_type' => 'VARCHAR(2) NOT NULL DEFAULT \'\'',
                'taxable_amount' => 'INT NOT NULL DEFAULT 0',
                'base_cents' => 'BIGINT NOT NULL DEFAULT 0',
                'refund_checked_at' => 'BIGINT NULL',
                'refund_checked_amount' => 'INT NOT NULL DEFAULT 0',
            ],
            self::ALLOWANCE_TABLE => [
                'tax_type' => 'VARCHAR(2) NOT NULL DEFAULT \'\'',
            ],
        ];

        foreach ($columns as $table => $definitions) {
            try {
                $this->run('SELECT ' . implode(', ', array_keys($definitions)) . ' FROM ' . $table . ' LIMIT 1');

                continue;
            } catch (\Throwable) {
            }

            foreach ($definitions as $column => $definition) {
                try {
                    $this->run('ALTER TABLE ' . $table . ' ADD COLUMN ' . $column . ' ' . $definition);
                } catch (\Throwable) {
                    // 欄位已存在。
                }
            }
        }
    }

    private function createTables(): void
    {
        $mysql = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql';
        $id = $mysql ? 'id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT' : 'id INTEGER PRIMARY KEY AUTOINCREMENT';
        $options = $mysql ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';

        $this->run(
            'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (
                ' . $id . ',
                invoice_id INT NOT NULL,
                active_key VARCHAR(20) NULL,
                relate_number VARCHAR(40) NOT NULL,
                merchant_id VARCHAR(10) NOT NULL,
                status VARCHAR(10) NOT NULL,
                amount INT NOT NULL DEFAULT 0,
                tax_type VARCHAR(2) NOT NULL DEFAULT \'\',
                taxable_amount INT NOT NULL DEFAULT 0,
                base_cents BIGINT NOT NULL DEFAULT 0,
                refund_checked_at BIGINT NULL,
                refund_checked_amount INT NOT NULL DEFAULT 0,
                buyer VARCHAR(60) NOT NULL DEFAULT \'\',
                invoice_no VARCHAR(10) NULL,
                invoice_date VARCHAR(19) NULL,
                random_number VARCHAR(4) NULL,
                message VARCHAR(' . self::MESSAGE_MAX . ') NOT NULL DEFAULT \'\',
                attempts INT NOT NULL DEFAULT 0,
                next_try_at BIGINT NULL,
                locked_until BIGINT NULL,
                created_at BIGINT NOT NULL,
                updated_at BIGINT NOT NULL,'
                . ($mysql ? '
                PRIMARY KEY (id),
                UNIQUE KEY uq_relate (relate_number),
                UNIQUE KEY uq_active (active_key),
                KEY idx_invoice (invoice_id),
                KEY idx_queue (status, next_try_at)' : '
                UNIQUE (relate_number),
                UNIQUE (active_key)') . '
            )' . $options
        );

        $this->run(
            'CREATE TABLE IF NOT EXISTS ' . self::ALLOWANCE_TABLE . ' (
                ' . $id . ',
                record_id BIGINT NOT NULL,
                allowance_no VARCHAR(16) NOT NULL,
                amount INT NOT NULL,
                reason VARCHAR(100) NOT NULL DEFAULT \'\',
                status VARCHAR(10) NOT NULL,
                tax_type VARCHAR(2) NOT NULL DEFAULT \'\',
                created_at BIGINT NOT NULL,
                updated_at BIGINT NOT NULL,'
                . ($mysql ? '
                PRIMARY KEY (id),
                UNIQUE KEY uq_allowance (allowance_no),
                KEY idx_record (record_id)' : '
                UNIQUE (allowance_no)') . '
            )' . $options
        );
    }

    /**
     * 帳單的退款金額。外幣帳單依發票金額與帳單幣別金額的比例換算為新臺幣。
     * 借項與貸項通知單的紀錄不計入。
     */
    private function refundedSql(): string
    {
        $this->billingNotes ??= WhmcsData::billingNotes($this->pdo);

        return '((SELECT COALESCE(SUM(t.amountout), 0) FROM tblaccounts t WHERE t.invoiceid = ' . self::TABLE . '.invoice_id'
            . ($this->billingNotes ? ' AND t.billingnoteid = 0' : '') . ')'
            . ' * (CASE WHEN base_cents > 0 THEN amount * 100.0 / base_cents ELSE 1 END))';
    }

    /**
     * @return array{0: string, 1: list<mixed>}
     */
    private function conditions(string $filter, string $search): array
    {
        $where = [];
        $args = [];

        if ($filter === self::ATTENTION) {
            $allowed = '(SELECT COALESCE(SUM(w.amount), 0) FROM ' . self::ALLOWANCE_TABLE . ' w
                          WHERE w.record_id = ' . self::TABLE . '.id AND w.status IN (?, ?))';
            $refunded = $this->refundedSql();

            $where[] = 'status = ? AND (
                (invoice_id NOT IN (SELECT id FROM tblinvoices WHERE status = \'Paid\') AND ' . $allowed . ' < amount)
                OR ' . $refunded . ' - ' . $allowed . ' >= 1
            )';
            array_push($args, self::ISSUED, self::ISSUED, self::PENDING, self::ISSUED, self::PENDING);
        } elseif (in_array($filter, [self::QUEUED, self::ISSUED, self::FAILED, self::VOID], true)) {
            $where[] = 'status = ?';
            $args[] = $filter;
        }

        $search = trim($search);
        if ($search !== '') {
            if (ctype_digit($search) && strlen($search) <= 9) {
                $where[] = 'invoice_id = ?';
                $args[] = (int) $search;
            } else {
                $where[] = '(invoice_no = ? OR relate_number = ?)';
                $args[] = strtoupper($search);
                $args[] = strtoupper($search);
            }
        }

        return [$where === [] ? '' : ' WHERE ' . implode(' AND ', $where), $args];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array<string, mixed>
     */
    private static function record(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'invoiceId' => (int) $row['invoice_id'],
            'relateNumber' => (string) $row['relate_number'],
            'merchantId' => (string) $row['merchant_id'],
            'status' => (string) $row['status'],
            'amount' => (int) $row['amount'],
            'taxType' => (string) ($row['tax_type'] ?? ''),
            'taxableAmount' => (int) ($row['taxable_amount'] ?? 0),
            'baseCents' => (int) ($row['base_cents'] ?? 0),
            'buyer' => (string) $row['buyer'],
            'invoiceNo' => (string) ($row['invoice_no'] ?? ''),
            'invoiceDate' => (string) ($row['invoice_date'] ?? ''),
            'randomNumber' => (string) ($row['random_number'] ?? ''),
            'message' => (string) $row['message'],
            'attempts' => (int) $row['attempts'],
            'nextTryAt' => $row['next_try_at'] === null ? null : (int) $row['next_try_at'],
            'createdAt' => (int) $row['created_at'],
            'updatedAt' => (int) $row['updated_at'],
        ];
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{id: int, recordId: int, allowanceNo: string, amount: int, reason: string, status: string, taxType: string, createdAt: int}
     */
    private static function allowance(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'recordId' => (int) $row['record_id'],
            'allowanceNo' => (string) $row['allowance_no'],
            'amount' => (int) $row['amount'],
            'reason' => (string) $row['reason'],
            'status' => (string) $row['status'],
            'taxType' => (string) ($row['tax_type'] ?? ''),
            'createdAt' => (int) $row['created_at'],
        ];
    }

    private static function message(string $message): string
    {
        return mb_substr($message, 0, self::MESSAGE_MAX, 'UTF-8');
    }

    /**
     * 執行寫入。違反唯一索引時回傳 null。
     *
     * @param list<mixed> $args
     */
    private function write(string $sql, array $args): ?\PDOStatement
    {
        try {
            $statement = $this->pdo->prepare($sql);
            if ($statement === false) {
                throw new \RuntimeException('Database query failed');
            }
            if ($statement->execute($args) === false) {
                if ($this->isDuplicateKey($statement->errorInfo())) {
                    return null;
                }
                throw new \RuntimeException('Database query failed');
            }
        } catch (PDOException $e) {
            if ($this->isDuplicateKey($e->errorInfo ?? [])) {
                return null;
            }
            throw $e;
        }

        return $statement;
    }

    /**
     * @param array<int, mixed> $info PDO 的 errorInfo：[SQLSTATE, 驅動程式錯誤碼, 訊息]
     */
    private function isDuplicateKey(array $info): bool
    {
        if ((string) ($info[0] ?? '') !== '23000') {
            return false;
        }

        $code = (int) ($info[1] ?? 0);

        return match ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => $code === 1062,
            'sqlite' => $code === 19 && str_contains((string) ($info[2] ?? ''), 'UNIQUE'),
            default => true,
        };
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
