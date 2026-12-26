<?php

declare(strict_types=1);

namespace WhmcsEcpay;

use PDO;
use PDOException;
use PDOStatement;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 資料庫存取：模組的交易紀錄表，以及 WHMCS 的帳單與入帳紀錄。
 *
 * 交易紀錄於收到通過驗證的通知時寫入；啟用排程查詢時，
 * 產生付款表單時也會先記錄交易編號。
 */
final class TradeStore
{
    public const TABLE = 'mod_ecpay_trades';

    /** 資料表的欄位與索引，供診斷報告檢查資料表結構。索引僅建立於 MySQL 與 MariaDB。 */
    public const COLUMNS = [
        'merchant_trade_no', 'invoice_id', 'gateway', 'merchant_id', 'trade_no', 'trade_amt', 'payment_type', 'status',
        'info', 'expire_at', 'created_at', 'updated_at', 'next_check_at', 'checks', 'refund_hold', 'details', 'mailed_at',
        'barcode', 'refund_pending', 'reminded_at', 'simulated_at', 'paid_at', 'base_amount',
    ];
    public const INDEXES = ['PRIMARY', 'idx_invoice', 'idx_trade', 'idx_check'];

    /** 已產生付款表單，尚未收到通知 */
    public const STATUS_CREATED = 'created';
    /** 已取號（或已送出無卡分期申請），尚未付款 */
    public const STATUS_PENDING = 'pending';
    /** 入帳處理中 */
    public const STATUS_PROCESSING = 'processing';
    /** 已入帳（最終狀態） */
    public const STATUS_PAID = 'paid';

    /** 入帳中斷後，後續通知可接手的等待時間（秒）。 */
    private const STALE_CLAIM_SECONDS = 120;

    /** 入帳中斷且無通知接手時，由排程處理的等待時間（秒）。 */
    private const STALE_SWEEP_SECONDS = 600;
    private const STALE_SWEEP_LIMIT = 20;

    /** 同一張帳單、同一付款方式保留的未通知紀錄筆數上限。 */
    private const KEEP_CREATED = 10;

    /** 目前版本的資料表應有的欄位，用於判斷是否需要補欄位。 */
    private const CURRENT_COLUMNS = 'next_check_at, checks, refund_hold, details, mailed_at, barcode, refund_pending, '
        . 'reminded_at, simulated_at, paid_at, base_amount';

    private bool $tableReady = false;

    /** 交易搜尋的字串長度上限，即特店交易編號的長度上限。 */
    public const SEARCH_MAX = 20;

    /** 交易清單的篩選條件。 */
    public const LIST_ALL = 'all';
    public const LIST_OPEN = 'open';
    public const LIST_EXPIRED = 'expired';
    public const LIST_PAID = 'paid';
    public const LIST_PROCESSING = 'processing';
    public const LIST_REFUND = 'refund';

    public const LISTS = [
        self::LIST_ALL, self::LIST_OPEN, self::LIST_EXPIRED, self::LIST_PAID, self::LIST_PROCESSING, self::LIST_REFUND,
    ];

    public function __construct(private readonly PDO $pdo)
    {
    }

    public static function fromWhmcs(): self
    {
        return new self(\WHMCS\Database\Capsule::connection()->getPdo());
    }

    /** 使用同一個資料庫連線的狀態紀錄表。 */
    public function state(): StateStore
    {
        return new StateStore($this->pdo);
    }

    /**
     * @return array{id: int, status: string, currency: string, clientId: int}|null
     */
    public function invoice(int $invoiceId): ?array
    {
        $row = $this->run(
            'SELECT i.id AS id, i.status AS status, i.userid AS userid, c.code AS currency
               FROM tblinvoices i
               LEFT JOIN tblclients cl ON cl.id = i.userid
               LEFT JOIN tblcurrencies c ON c.id = cl.currency
              WHERE i.id = ?
              LIMIT 1',
            [$invoiceId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row)) {
            return null;
        }

        return [
            'id' => (int) $row['id'],
            'status' => (string) $row['status'],
            'currency' => strtoupper(trim((string) ($row['currency'] ?? ''))),
            'clientId' => (int) ($row['userid'] ?? 0),
        ];
    }

    /** 帳單指定的付款方式（模組名稱）；找不到帳單時為 null。 */
    public function invoiceGateway(int $invoiceId): ?string
    {
        $row = $this->run(
            'SELECT paymentmethod FROM tblinvoices WHERE id = ? LIMIT 1',
            [$invoiceId]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (string) ($row['paymentmethod'] ?? '') : null;
    }

    /** 客戶設定的語系（WHMCS 的語系名稱，小寫）；未設定或無法取得時為空字串。 */
    public function clientLanguage(int $clientId): string
    {
        try {
            $row = $this->run('SELECT language FROM tblclients WHERE id = ? LIMIT 1', [$clientId])->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return '';
        }

        return is_array($row) ? strtolower(trim((string) ($row['language'] ?? ''))) : '';
    }

    /**
     * 帳單總額與尚未付清的餘額（xxx.xx）。
     *
     * @return array{total: string, balance: string}|null
     */
    public function invoiceAmounts(int $invoiceId): ?array
    {
        $row = $this->run(
            'SELECT i.total AS total,
                    (SELECT COALESCE(SUM(a.amountin - a.amountout), 0)
                       FROM tblaccounts a
                      WHERE a.invoiceid = i.id) AS paid
               FROM tblinvoices i
              WHERE i.id = ?
              LIMIT 1',
            [$invoiceId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || !is_numeric($row['total']) || !is_numeric($row['paid'])) {
            return null;
        }

        $total = round((float) $row['total'], 2);
        $balance = round($total - (float) $row['paid'], 2);

        return [
            'total' => number_format($total, 2, '.', ''),
            'balance' => number_format($balance, 2, '.', ''),
        ];
    }

    /**
     * WHMCS 的幣別匯率（tblcurrencies 的 rate）。
     *
     * @param list<string> $codes
     *
     * @return array<string, float> 以幣別代碼為鍵，僅含匯率大於 0 者；讀取失敗時為空陣列
     */
    public function currencyRates(array $codes): array
    {
        if ($codes === []) {
            return [];
        }

        try {
            $rows = $this->run(
                'SELECT code, rate FROM tblcurrencies WHERE code IN (' . implode(', ', array_fill(0, count($codes), '?')) . ')',
                $codes
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return [];
        }

        $rates = [];
        foreach ($rows as $row) {
            if (is_numeric($row['rate']) && (float) $row['rate'] > 0) {
                $rates[strtoupper(trim((string) $row['code']))] = (float) $row['rate'];
            }
        }

        return $rates;
    }

    /**
     * WHMCS 是否已有這個交易編號的入帳紀錄。
     *
     * @phpstan-impure
     */
    public function transactionExists(string $transactionId): bool
    {
        $row = $this->run(
            'SELECT id FROM tblaccounts WHERE transid = ? LIMIT 1',
            [$transactionId]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row);
    }

    /**
     * 記錄剛產生的付款表單，供排程查詢使用。
     * 同一張帳單、同一付款方式只保留最近數筆。
     */
    public function recordCheckout(
        string $merchantTradeNo,
        int $invoiceId,
        string $gateway,
        string $merchantId,
        int $amount,
        int $now,
        ?int $nextCheckAt,
        string $base = ''
    ): void {
        $this->ensureTable();

        $inserted = $this->insert([
            $merchantTradeNo, $invoiceId, $gateway, $merchantId, '', $amount,
            '', self::STATUS_CREATED, null, null, $now, $now, $nextCheckAt,
        ], $base);
        if (!$inserted) {
            return;
        }

        $oldest = $this->run(
            'SELECT created_at FROM ' . self::TABLE . '
              WHERE invoice_id = ? AND gateway = ? AND status = ?
              ORDER BY created_at DESC, merchant_trade_no DESC
              LIMIT 1 OFFSET ' . self::KEEP_CREATED,
            [$invoiceId, $gateway, self::STATUS_CREATED]
        )->fetch(PDO::FETCH_ASSOC);

        if (is_array($oldest)) {
            $this->run(
                'DELETE FROM ' . self::TABLE . '
                  WHERE invoice_id = ? AND gateway = ? AND status = ? AND created_at <= ?',
                [$invoiceId, $gateway, self::STATUS_CREATED, (int) $oldest['created_at']]
            );
        }
    }

    /**
     * 儲存取號結果。重送時更新內容；已付款的交易不變動。
     *
     * @param array<string, string> $info
     *
     * @return bool 是否有寫入。交易已在入帳或已入帳時不會更新，回傳 false
     */
    public function saveInfo(
        string $merchantTradeNo,
        int $invoiceId,
        string $gateway,
        string $merchantId,
        string $tradeNo,
        int $tradeAmt,
        string $paymentType,
        array $info,
        int $expireAt,
        int $now,
        ?int $nextCheckAt = null,
        string $base = ''
    ): bool {
        $this->ensureTable();
        $json = json_encode($info, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $inserted = $this->insert([
            $merchantTradeNo, $invoiceId, $gateway, $merchantId, $tradeNo, $tradeAmt,
            $paymentType, self::STATUS_PENDING, $json, $expireAt, $now, $now, $nextCheckAt,
        ], $base);
        if ($inserted) {
            return true;
        }

        // 「已產生付款表單」的紀錄未經驗證，付款方式以通過驗證的通知為準。
        // 同一秒以兩種付款方式產生表單時交易編號相同，先記錄的未必是實際使用的那一筆。
        $this->run(
            'UPDATE ' . self::TABLE . '
                SET status = ?, gateway = ?, merchant_id = ?, trade_no = ?, trade_amt = ?, payment_type = ?,
                    info = ?, expire_at = ?, updated_at = ?, next_check_at = ?, base_amount = ?
              WHERE merchant_trade_no = ? AND invoice_id = ?
                AND (status = ? OR (gateway = ? AND status = ?))',
            [self::STATUS_PENDING, $gateway, $merchantId, $tradeNo, $tradeAmt, $paymentType,
                $json, $expireAt, $now, $nextCheckAt, $base,
                $merchantTradeNo, $invoiceId,
                self::STATUS_CREATED, $gateway, self::STATUS_PENDING]
        );

        // MySQL 對內容相同的更新回報 0 筆異動，改以查詢確認。
        $row = $this->run(
            'SELECT status FROM ' . self::TABLE . ' WHERE merchant_trade_no = ? AND invoice_id = ? AND gateway = ? LIMIT 1',
            [$merchantTradeNo, $invoiceId, $gateway]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $row['status'] === self::STATUS_PENDING;
    }

    /** 這筆交易是否已完成入帳。 */
    public function isPaid(string $merchantTradeNo): bool
    {
        $this->ensureTable();

        $row = $this->run(
            'SELECT status FROM ' . self::TABLE . ' WHERE merchant_trade_no = ? LIMIT 1',
            [$merchantTradeNo]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) && $row['status'] === self::STATUS_PAID;
    }

    /**
     * 取得交易的入帳權。僅回傳 true 的一方可入帳；
     * 同時到達的通知只有一個取得，已入帳的交易無法取得。
     */
    public function claimPayment(
        string $merchantTradeNo,
        int $invoiceId,
        string $gateway,
        string $merchantId,
        string $tradeNo,
        int $tradeAmt,
        string $paymentType,
        int $now,
        string $base = ''
    ): bool {
        $this->ensureTable();

        $inserted = $this->insert([
            $merchantTradeNo, $invoiceId, $gateway, $merchantId, $tradeNo, $tradeAmt,
            $paymentType, self::STATUS_PROCESSING, null, null, $now, $now, null,
        ], $base);
        if ($inserted) {
            return true;
        }

        // 既有紀錄改為入帳中；前次入帳中斷且超過時限時允許接手。
        // 「已產生付款表單」的紀錄處理方式同 saveInfo()。
        $updated = $this->run(
            'UPDATE ' . self::TABLE . '
                SET status = ?, gateway = ?, merchant_id = ?, trade_no = ?, trade_amt = ?, payment_type = ?, updated_at = ?,
                    base_amount = ?
              WHERE merchant_trade_no = ? AND invoice_id = ?
                AND (status = ?
                     OR (gateway = ? AND (status = ? OR (status = ? AND updated_at < ?))))',
            [self::STATUS_PROCESSING, $gateway, $merchantId, $tradeNo, $tradeAmt, $paymentType, $now, $base,
                $merchantTradeNo, $invoiceId,
                self::STATUS_CREATED,
                $gateway, self::STATUS_PENDING,
                self::STATUS_PROCESSING, $now - self::STALE_CLAIM_SECONDS]
        );

        return $updated->rowCount() === 1;
    }

    /** 標記為已入帳並停止排程查詢。 */
    public function completePayment(string $merchantTradeNo, int $now): void
    {
        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . '
                SET status = ?, updated_at = ?, next_check_at = NULL
              WHERE merchant_trade_no = ? AND status <> ?',
            [self::STATUS_PAID, $now, $merchantTradeNo, self::STATUS_PAID]
        );
    }

    /**
     * 儲存付款明細。已有明細的交易不覆寫。
     *
     * @param array<string, string> $details PaidDetails::fromFields() 的結果
     */
    public function saveDetails(string $merchantTradeNo, array $details): void
    {
        if ($details === []) {
            return;
        }

        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . ' SET details = ? WHERE merchant_trade_no = ? AND details IS NULL',
            [json_encode($details, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR), $merchantTradeNo]
        );
    }

    /** 記錄綠界回報的付款時間，供每日對帳使用。已有紀錄的交易不覆寫。 */
    public function savePaidAt(string $merchantTradeNo, int $paidAt): void
    {
        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . ' SET paid_at = ? WHERE merchant_trade_no = ? AND paid_at IS NULL',
            [$paidAt, $merchantTradeNo]
        );
    }

    /** 入帳失敗時釋放入帳權，供重送的通知或下次排程查詢重試。 */
    public function releasePayment(string $merchantTradeNo, int $now): void
    {
        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . '
                SET status = CASE WHEN info IS NULL THEN ? ELSE ? END, updated_at = ?
              WHERE merchant_trade_no = ? AND status = ?',
            [self::STATUS_CREATED, self::STATUS_PENDING, $now, $merchantTradeNo, self::STATUS_PROCESSING]
        );
    }

    /**
     * 取得帳單目前有效的繳費資訊：同一特店、金額相同、未過期、未付款。
     *
     * @param int|null $amount 新臺幣金額；為 null 時僅比對帳單幣別金額
     * @param string   $base   外幣帳單換算收款時的帳單幣別金額，新臺幣帳單為空字串
     *
     * @return array{merchantTradeNo: string, info: array<string, string>, expireAt: int, paymentType: string}|null
     */
    public function findActiveInfo(int $invoiceId, string $gateway, string $merchantId, ?int $amount, int $now, string $base = ''): ?array
    {
        $args = [$invoiceId, $gateway, $merchantId, self::STATUS_PENDING, $base, $now];
        if ($amount !== null) {
            $args[] = $amount;
        }

        // 資料表不存在時視為沒有繳費資訊，不建表。
        try {
            $row = $this->run(
                'SELECT merchant_trade_no, info, expire_at, payment_type
                   FROM ' . self::TABLE . '
                  WHERE invoice_id = ? AND gateway = ? AND merchant_id = ? AND status = ?
                    AND info IS NOT NULL AND base_amount = ? AND expire_at >= ?'
                    . ($amount === null ? '' : ' AND trade_amt = ?') . '
                  ORDER BY created_at DESC, merchant_trade_no DESC
                  LIMIT 1',
                $args
            )->fetch(PDO::FETCH_ASSOC);
        } catch (PDOException $e) {
            if ($this->isMissingTable($e)) {
                return null;
            }
            // 其他錯誤向上拋出，避免對同一張帳單重複取號。
            throw $e;
        }

        if (!is_array($row)) {
            return null;
        }

        $info = json_decode((string) $row['info'], true);
        if (!is_array($info)) {
            return null;
        }

        $clean = [];
        foreach ($info as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $clean[$key] = $value;
            }
        }

        return [
            'merchantTradeNo' => (string) $row['merchant_trade_no'],
            'info' => $clean,
            'expireAt' => (int) $row['expire_at'],
            'paymentType' => (string) $row['payment_type'],
        ];
    }

    /**
     * 取得寄送繳費資訊信件的權利。同一筆交易僅第一次呼叫回傳 true。
     */
    public function claimMail(string $merchantTradeNo, int $now): bool
    {
        $this->ensureTable();

        $updated = $this->run(
            'UPDATE ' . self::TABLE . '
                SET mailed_at = ?
              WHERE merchant_trade_no = ? AND status = ? AND mailed_at IS NULL',
            [$now, $merchantTradeNo, self::STATUS_PENDING]
        );

        return $updated->rowCount() === 1;
    }

    /**
     * 繳費期限落在指定區間、尚未提醒的交易，期限最近者優先。
     * 繳費期間短於 $minPeriod 的交易不列入。資料表不存在時回傳空陣列。
     *
     * @return list<array{merchantTradeNo: string, invoiceId: int, amount: int, paymentType: string, info: array<string, string>, expireAt: int}>
     */
    public function dueReminders(
        string $gateway,
        string $merchantId,
        int $now,
        int $until,
        int $minPeriod,
        int $limit
    ): array {
        $rows = $this->select(
            'SELECT merchant_trade_no, invoice_id, trade_amt, payment_type, info, expire_at
               FROM ' . self::TABLE . '
              WHERE gateway = ? AND merchant_id = ? AND status = ?
                AND info IS NOT NULL AND reminded_at IS NULL
                AND expire_at > ? AND expire_at <= ? AND created_at <= expire_at - ?
              ORDER BY expire_at ASC, merchant_trade_no ASC
              LIMIT ' . max(1, min(100, $limit)),
            [$gateway, $merchantId, self::STATUS_PENDING, $now, $until, $minPeriod]
        );
        if ($rows === null) {
            return [];
        }

        $due = [];
        foreach ($rows as $row) {
            $due[] = [
                'merchantTradeNo' => (string) $row['merchant_trade_no'],
                'invoiceId' => (int) $row['invoice_id'],
                'amount' => (int) $row['trade_amt'],
                'paymentType' => (string) $row['payment_type'],
                'info' => self::stringMap($row['info']),
                'expireAt' => (int) $row['expire_at'],
            ];
        }

        return $due;
    }

    /**
     * 取得寄送繳費期限提醒的權利。同一筆交易僅第一次呼叫回傳 true。
     */
    public function claimReminder(string $merchantTradeNo, int $now): bool
    {
        $updated = $this->run(
            'UPDATE ' . self::TABLE . '
                SET reminded_at = ?
              WHERE merchant_trade_no = ? AND status = ? AND reminded_at IS NULL',
            [$now, $merchantTradeNo, self::STATUS_PENDING]
        );

        return $updated->rowCount() === 1;
    }

    /**
     * 繳費期限於指定範圍內屆滿、仍未繳費的取號交易，依期限與特店交易編號由先到後。資料表不存在時為空陣列。
     *
     * @param int    $after   期限晚於此時間
     * @param string $afterNo 非空白時，另包含期限等於 $after、特店交易編號排在此編號之後的交易
     * @param int    $until   期限不晚於此時間
     *
     * @return list<array{merchantTradeNo: string, invoiceId: int, amount: int, paymentType: string, expireAt: int}>
     */
    public function expiredInfo(
        string $gateway,
        string $merchantId,
        int $after,
        string $afterNo,
        int $until,
        int $limit,
        ?bool $barcode = null
    ): array {
        $kind = match ($barcode) {
            true => " AND payment_type LIKE 'BARCODE%'",
            false => " AND COALESCE(payment_type, '') NOT LIKE 'BARCODE%'",
            null => '',
        };

        $rows = $this->select(
            'SELECT merchant_trade_no, invoice_id, trade_amt, payment_type, expire_at
               FROM ' . self::TABLE . '
              WHERE gateway = ? AND merchant_id = ? AND status = ?
                AND info IS NOT NULL AND expire_at <= ?' . $kind . '
                AND ' . ($afterNo === '' ? 'expire_at > ?' : '(expire_at > ? OR (expire_at = ? AND merchant_trade_no > ?))') . '
              ORDER BY expire_at ASC, merchant_trade_no ASC
              LIMIT ' . max(1, min(200, $limit)),
            array_merge(
                [$gateway, $merchantId, self::STATUS_PENDING, $until, $after],
                $afterNo === '' ? [] : [$after, $afterNo]
            )
        );

        $expired = [];
        foreach ($rows ?? [] as $row) {
            $expired[] = [
                'merchantTradeNo' => (string) $row['merchant_trade_no'],
                'invoiceId' => (int) $row['invoice_id'],
                'amount' => (int) $row['trade_amt'],
                'paymentType' => (string) $row['payment_type'],
                'expireAt' => (int) $row['expire_at'],
            ];
        }

        return $expired;
    }

    /**
     * 帳單已取號、尚未繳費的交易，不限付款方式，含無卡分期的申請。資料表不存在時為空陣列。
     *
     * @return list<array{merchantTradeNo: string, gateway: string, paymentType: string, expireAt: int}>
     */
    public function pendingInfo(int $invoiceId): array
    {
        $rows = $this->select(
            'SELECT merchant_trade_no, gateway, payment_type, expire_at
               FROM ' . self::TABLE . '
              WHERE invoice_id = ? AND status = ? AND info IS NOT NULL
              ORDER BY expire_at DESC
              LIMIT 50',
            [$invoiceId, self::STATUS_PENDING]
        );

        $pending = [];
        foreach ($rows ?? [] as $row) {
            $pending[] = [
                'merchantTradeNo' => (string) $row['merchant_trade_no'],
                'gateway' => (string) $row['gateway'],
                'paymentType' => (string) $row['payment_type'],
                'expireAt' => (int) $row['expire_at'],
            ];
        }

        return $pending;
    }

    /**
     * 於指定時間之後入帳的交易，依入帳時間由先到後。資料表不存在時為空陣列。
     *
     * @return list<array{merchantTradeNo: string, invoiceId: int, gateway: string, merchantId: string, tradeNo: string, amount: int, bookedAt: int}>
     */
    public function bookedSince(int $since, int $limit): array
    {
        $rows = $this->select(
            'SELECT merchant_trade_no, invoice_id, gateway, merchant_id, trade_no, trade_amt, updated_at
               FROM ' . self::TABLE . '
              WHERE status = ? AND updated_at >= ?
              ORDER BY updated_at ASC, merchant_trade_no ASC
              LIMIT ' . max(1, min(500, $limit)),
            [self::STATUS_PAID, $since]
        );

        $booked = [];
        foreach ($rows ?? [] as $row) {
            $booked[] = [
                'merchantTradeNo' => (string) $row['merchant_trade_no'],
                'invoiceId' => (int) $row['invoice_id'],
                'gateway' => (string) $row['gateway'],
                'merchantId' => (string) $row['merchant_id'],
                'tradeNo' => (string) $row['trade_no'],
                'amount' => (int) $row['trade_amt'],
                'bookedAt' => (int) $row['updated_at'],
            ];
        }

        return $booked;
    }

    /**
     * 暫存的超商條碼；已逾有效時間或沒有暫存時回傳 null。
     *
     * @return array{codes: array<string, string>, until: int}|null
     */
    public function cachedBarcode(string $merchantTradeNo, int $now): ?array
    {
        $this->ensureTable();

        $row = $this->run(
            'SELECT barcode FROM ' . self::TABLE . ' WHERE merchant_trade_no = ? AND status = ? LIMIT 1',
            [$merchantTradeNo, self::STATUS_PENDING]
        )->fetch(PDO::FETCH_ASSOC);

        $cached = is_array($row) && is_string($row['barcode']) ? json_decode($row['barcode'], true) : null;
        if (!is_array($cached) || !is_array($cached['codes'] ?? null) || (int) ($cached['until'] ?? 0) <= $now) {
            return null;
        }

        $codes = [];
        foreach (['Barcode1', 'Barcode2', 'Barcode3'] as $name) {
            if (!is_string($cached['codes'][$name] ?? null)) {
                return null;
            }
            $codes[$name] = $cached['codes'][$name];
        }

        return ['codes' => $codes, 'until' => (int) $cached['until']];
    }

    /**
     * @param array<string, string> $codes
     */
    public function cacheBarcode(string $merchantTradeNo, array $codes, int $until): void
    {
        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . ' SET barcode = ? WHERE merchant_trade_no = ? AND status = ?',
            [
                json_encode(['codes' => $codes, 'until' => $until], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                $merchantTradeNo,
                self::STATUS_PENDING,
            ]
        );
    }

    /** 是否有到期待查詢的交易。資料表不存在時回傳 false，不建表。 */
    public function hasDueChecks(int $now): bool
    {
        try {
            $row = $this->run(
                'SELECT merchant_trade_no FROM ' . self::TABLE . '
                  WHERE status IN (?, ?) AND next_check_at IS NOT NULL AND next_check_at <= ?
                  LIMIT 1',
                [self::STATUS_CREATED, self::STATUS_PENDING, $now]
            )->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            if ($this->isMissingSchema($e)) {
                return false;
            }
            throw $e;
        }

        return is_array($row);
    }

    /**
     * 到期待查詢的交易，最久未查詢者優先。
     *
     * @return list<array{merchantTradeNo: string, invoiceId: int, status: string, amount: int, createdAt: int, expireAt: ?int, checks: int, base: string}>
     */
    public function dueChecks(string $gateway, string $merchantId, int $now, int $limit): array
    {
        $this->ensureTable();

        $rows = $this->run(
            'SELECT merchant_trade_no, invoice_id, status, trade_amt, created_at, expire_at, checks, base_amount
               FROM ' . self::TABLE . '
              WHERE gateway = ? AND merchant_id = ? AND status IN (?, ?)
                AND next_check_at IS NOT NULL AND next_check_at <= ?
              ORDER BY next_check_at ASC, merchant_trade_no ASC
              LIMIT ' . max(1, min(100, $limit)),
            [$gateway, $merchantId, self::STATUS_CREATED, self::STATUS_PENDING, $now]
        )->fetchAll(PDO::FETCH_ASSOC);

        $due = [];
        foreach ($rows as $row) {
            $due[] = [
                'merchantTradeNo' => (string) $row['merchant_trade_no'],
                'invoiceId' => (int) $row['invoice_id'],
                'status' => (string) $row['status'],
                'amount' => (int) $row['trade_amt'],
                'createdAt' => (int) $row['created_at'],
                'expireAt' => $row['expire_at'] === null ? null : (int) $row['expire_at'],
                'checks' => (int) $row['checks'],
                'base' => (string) $row['base_amount'],
            ];
        }

        return $due;
    }

    /** 記錄一次查詢並排定下次時間；null 表示停止查詢。 */
    public function scheduleCheck(string $merchantTradeNo, ?int $nextCheckAt): void
    {
        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . '
                SET next_check_at = ?, checks = checks + 1
              WHERE merchant_trade_no = ? AND status IN (?, ?)',
            [$nextCheckAt, $merchantTradeNo, self::STATUS_CREATED, self::STATUS_PENDING]
        );
    }

    /**
     * 標記為收過模擬付款通知並停止排程查詢；僅標記同一特店編號的交易。
     * 查詢訂單與對帳檔無法分辨模擬付款，已標記的交易不經查詢入帳，亦不列入對帳差異。
     *
     * @param bool $create 沒有這筆交易的紀錄時是否新增
     */
    public function markSimulated(
        string $merchantTradeNo,
        int $invoiceId,
        string $gateway,
        string $merchantId,
        int $amount,
        int $now,
        bool $create
    ): void {
        $this->ensureTable();

        if ($create) {
            $this->insert([
                $merchantTradeNo, $invoiceId, $gateway, $merchantId, '', $amount,
                '', self::STATUS_CREATED, null, null, $now, $now, null,
            ]);
        }

        $this->run(
            'UPDATE ' . self::TABLE . '
                SET next_check_at = NULL, simulated_at = ?
              WHERE merchant_trade_no = ? AND invoice_id = ? AND merchant_id = ? AND status IN (?, ?)',
            [$now, $merchantTradeNo, $invoiceId, $merchantId, self::STATUS_CREATED, self::STATUS_PENDING]
        );
    }

    /**
     * 單筆交易，格式同 dueChecks()，另含付款方式、特店編號與模擬付款標記。
     *
     * @return array{merchantTradeNo: string, invoiceId: int, status: string, amount: int, createdAt: int, expireAt: ?int, checks: int, base: string, gateway: string, merchantId: string, simulated: bool}|null
     */
    public function findTrade(string $merchantTradeNo): ?array
    {
        $rows = $this->select(
            'SELECT merchant_trade_no, invoice_id, status, trade_amt, created_at, expire_at, checks,
                    gateway, merchant_id, simulated_at, base_amount
               FROM ' . self::TABLE . '
              WHERE merchant_trade_no = ?
              LIMIT 1',
            [$merchantTradeNo]
        );
        $row = $rows[0] ?? null;
        if (!is_array($row)) {
            return null;
        }

        return [
            'merchantTradeNo' => (string) $row['merchant_trade_no'],
            'invoiceId' => (int) $row['invoice_id'],
            'status' => (string) $row['status'],
            'amount' => (int) $row['trade_amt'],
            'createdAt' => (int) $row['created_at'],
            'expireAt' => $row['expire_at'] === null ? null : (int) $row['expire_at'],
            'checks' => (int) $row['checks'],
            'base' => (string) $row['base_amount'],
            'gateway' => (string) $row['gateway'],
            'merchantId' => (string) $row['merchant_id'],
            'simulated' => $row['simulated_at'] !== null,
        ];
    }

    /**
     * 帳單的交易紀錄，最近建立者優先，供後台帳單頁顯示。
     * 資料表不存在時回傳空陣列。
     *
     * @return list<array{merchantTradeNo: string, gateway: string, merchantId: string, tradeNo: string, amount: int, paymentType: string, status: string, info: array<string, string>, expireAt: ?int, createdAt: int, updatedAt: int, nextCheckAt: ?int, details: array<string, string>, simulated: bool, paidAt: ?int, refundPending: bool, base: string, invoiceId: int}>
     */
    public function tradesForInvoice(int $invoiceId, int $limit): array
    {
        $rows = $this->select(
            'SELECT merchant_trade_no, gateway, merchant_id, trade_no, trade_amt, payment_type, status, info,
                    expire_at, created_at, updated_at, next_check_at, details, simulated_at, paid_at, refund_pending,
                    base_amount, invoice_id
               FROM ' . self::TABLE . '
              WHERE invoice_id = ?
              ORDER BY created_at DESC, merchant_trade_no DESC
              LIMIT ' . max(1, min(100, $limit)),
            [$invoiceId]
        );

        return self::tradeList($rows);
    }

    /**
     * 依特店交易編號、綠界交易編號或帳單編號尋找交易，最近建立者優先。
     *
     * 編號須完整相符並區分大小寫。字串為 9 碼以內的數字時另比對帳單編號。
     * 字串不符格式或資料表不存在時回傳空陣列。
     *
     * @param string $term 英數字，至多 SEARCH_MAX 碼
     *
     * @return list<array{merchantTradeNo: string, gateway: string, merchantId: string, tradeNo: string, amount: int, paymentType: string, status: string, info: array<string, string>, expireAt: ?int, createdAt: int, updatedAt: int, nextCheckAt: ?int, details: array<string, string>, simulated: bool, paidAt: ?int, refundPending: bool, base: string, invoiceId: int}>
     */
    public function search(string $term, int $limit): array
    {
        if (preg_match('/\A[0-9A-Za-z]{1,' . self::SEARCH_MAX . '}\z/', $term) !== 1) {
            return [];
        }

        $where = 'merchant_trade_no = ? OR trade_no = ?';
        $args = [$term, $term];
        if (preg_match('/\A[1-9][0-9]{0,8}\z/', $term) === 1) {
            $where .= ' OR invoice_id = ?';
            $args[] = (int) $term;
        }

        $rows = $this->select(
            'SELECT merchant_trade_no, gateway, merchant_id, trade_no, trade_amt, payment_type, status, info,
                    expire_at, created_at, updated_at, next_check_at, details, simulated_at, paid_at, refund_pending,
                    base_amount, invoice_id
               FROM ' . self::TABLE . '
              WHERE ' . $where . '
              ORDER BY created_at DESC, merchant_trade_no DESC
              LIMIT ' . max(1, min(100, $limit)),
            $args
        );
        if ($rows === null) {
            return [];
        }

        // 資料表的定序不分大小寫時，排除僅大小寫不同的編號
        return self::tradeList(array_values(array_filter(
            $rows,
            static fn (array $row): bool => (string) $row['merchant_trade_no'] === $term
                || (string) $row['trade_no'] === $term
                || (string) $row['invoice_id'] === $term
        )));
    }

    /**
     * 依狀態、付款方式與期間列出交易。資料表不存在時回傳空陣列。
     *
     * 「待繳費」為已取號而尚未逾繳費期限者，繳費期限較近者優先；「入帳處理中」與「退款待確認」不受期間限制。
     *
     * @param string $list    LISTS 之一；不是已知的條件時視為全部
     * @param string $gateway 付款方式的模組名稱；空字串時不限
     * @param int    $since   期間的起點
     *
     * @return list<array{merchantTradeNo: string, gateway: string, merchantId: string, tradeNo: string, amount: int, paymentType: string, status: string, info: array<string, string>, expireAt: ?int, createdAt: int, updatedAt: int, nextCheckAt: ?int, details: array<string, string>, simulated: bool, paidAt: ?int, refundPending: bool, base: string, invoiceId: int}>
     */
    public function listing(string $list, string $gateway, int $since, int $now, int $limit, int $offset = 0): array
    {
        [$where, $args, $order] = self::listingFilter($list, $gateway, $since, $now);

        return self::tradeList($this->select(
            'SELECT merchant_trade_no, gateway, merchant_id, trade_no, trade_amt, payment_type, status, info,
                    expire_at, created_at, updated_at, next_check_at, details, simulated_at, paid_at, refund_pending,
                    base_amount, invoice_id
               FROM ' . self::TABLE . '
              WHERE ' . $where . '
              ORDER BY ' . $order . '
              LIMIT ' . max(1, min($limit, 20000)) . ' OFFSET ' . max(0, $offset),
            $args
        ));
    }

    /** listing() 的條件下的筆數。資料表不存在時為 0。 */
    public function listingCount(string $list, string $gateway, int $since, int $now): int
    {
        [$where, $args] = self::listingFilter($list, $gateway, $since, $now);
        $rows = $this->select('SELECT COUNT(*) AS total FROM ' . self::TABLE . ' WHERE ' . $where, $args);

        return (int) ($rows[0]['total'] ?? 0);
    }

    /**
     * @return array{0: string, 1: list<int|string>, 2: string} WHERE 的條件、參數與排序
     */
    private static function listingFilter(string $list, string $gateway, int $since, int $now): array
    {
        [$where, $args, $order] = match ($list) {
            self::LIST_OPEN => [
                'status = ? AND (expire_at IS NULL OR expire_at >= ?)',
                [self::STATUS_PENDING, $now],
                'CASE WHEN expire_at IS NULL THEN 1 ELSE 0 END ASC, expire_at ASC, merchant_trade_no ASC',
            ],
            self::LIST_EXPIRED => [
                'status = ? AND expire_at < ? AND expire_at >= ?',
                [self::STATUS_PENDING, $now, $since],
                'expire_at DESC, merchant_trade_no DESC',
            ],
            self::LIST_PAID => [
                'status = ? AND (paid_at >= ? OR (paid_at IS NULL AND updated_at >= ?))',
                [self::STATUS_PAID, $since, $since],
                'COALESCE(paid_at, updated_at) DESC, merchant_trade_no DESC',
            ],
            self::LIST_PROCESSING => ['status = ?', [self::STATUS_PROCESSING], 'updated_at DESC, merchant_trade_no DESC'],
            self::LIST_REFUND => ['refund_pending IS NOT NULL', [], 'updated_at DESC, merchant_trade_no DESC'],
            default => ['(created_at >= ? OR paid_at >= ?)', [$since, $since], 'created_at DESC, merchant_trade_no DESC'],
        };

        if ($gateway !== '') {
            $where = '(' . $where . ') AND gateway = ?';
            $args[] = $gateway;
        }

        return [$where, $args, $order];
    }

    /**
     * 各帳單於 WHMCS 的狀態。帳單不存在時不含該鍵；讀取失敗時回傳 null。
     *
     * @param list<int> $invoiceIds
     *
     * @return array<int, string>|null
     */
    public function invoiceStatuses(array $invoiceIds): ?array
    {
        $invoiceIds = array_values(array_unique($invoiceIds));
        if ($invoiceIds === []) {
            return [];
        }

        try {
            $rows = $this->run(
                'SELECT id, status FROM tblinvoices WHERE id IN (' . implode(', ', array_fill(0, count($invoiceIds), '?')) . ')',
                $invoiceIds
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        $statuses = [];
        foreach ($rows as $row) {
            $statuses[(int) $row['id']] = (string) $row['status'];
        }

        return $statuses;
    }

    /**
     * 付款時間落在指定區間的已入帳交易，依付款方式彙總。資料表不存在時回傳空陣列。
     *
     * @param list<string> $excluded 不計入的特店編號
     *
     * @return list<array{gateway: string, count: int, amount: int}>
     */
    public function paidByGateway(int $from, int $until, array $excluded = []): array
    {
        $skip = $excluded === [] ? '' : ' AND merchant_id NOT IN (' . implode(', ', array_fill(0, count($excluded), '?')) . ')';

        $rows = $this->select(
            'SELECT gateway, COUNT(*) AS trades, SUM(trade_amt) AS amount
               FROM ' . self::TABLE . '
              WHERE status = ?
                AND ((paid_at >= ? AND paid_at < ?) OR (paid_at IS NULL AND updated_at >= ? AND updated_at < ?))' . $skip . '
              GROUP BY gateway
              ORDER BY gateway ASC',
            [self::STATUS_PAID, $from, $until, $from, $until, ...$excluded]
        );

        return array_map(static fn (array $row): array => [
            'gateway' => (string) $row['gateway'],
            'count' => (int) $row['trades'],
            'amount' => (int) $row['amount'],
        ], $rows ?? []);
    }

    /**
     * 最近一筆已入帳的交易，不含收過模擬付款通知的交易。沒有交易或資料表不存在時回傳 null。
     *
     * @param list<string> $excluded 不計入的特店編號
     *
     * @return array{gateway: string, at: int}|null
     */
    public function latestPaid(array $excluded = []): ?array
    {
        $skip = $excluded === [] ? '' : ' AND merchant_id NOT IN (' . implode(', ', array_fill(0, count($excluded), '?')) . ')';

        $rows = $this->select(
            'SELECT gateway, COALESCE(paid_at, updated_at) AS booked_at
               FROM ' . self::TABLE . '
              WHERE status = ? AND simulated_at IS NULL' . $skip . '
              ORDER BY COALESCE(paid_at, updated_at) DESC
              LIMIT 1',
            [self::STATUS_PAID, ...$excluded]
        );
        if ($rows === null || $rows === []) {
            return null;
        }

        return ['gateway' => (string) $rows[0]['gateway'], 'at' => (int) $rows[0]['booked_at']];
    }

    /**
     * WHMCS 的退款交易（tblaccounts 的 amountout 大於 0 者），依付款方式與帳單的幣別彙總。
     *
     * @param string       $from     交易日期的起點（含），格式同 tblaccounts 的 date 欄位
     * @param string       $until    交易日期的終點（不含）
     * @param list<string> $gateways 計入的付款方式模組名稱
     *
     * @return list<array{gateway: string, currency: string, count: int, amount: float}>|null 讀取失敗時回傳 null
     */
    public function refundsByGateway(string $from, string $until, array $gateways): ?array
    {
        if ($gateways === []) {
            return [];
        }

        try {
            $rows = $this->run(
                'SELECT a.gateway AS gateway, c.code AS currency, COUNT(*) AS refunds, SUM(a.amountout) AS amount
                   FROM tblaccounts a
                   LEFT JOIN tblinvoices i ON i.id = a.invoiceid
                   LEFT JOIN tblclients cl ON cl.id = i.userid
                   LEFT JOIN tblcurrencies c ON c.id = cl.currency
                  WHERE a.amountout + 0 > 0 AND a.date >= ? AND a.date < ?
                    AND a.gateway IN (' . implode(', ', array_fill(0, count($gateways), '?')) . ')
                  GROUP BY a.gateway, c.code
                  ORDER BY a.gateway ASC, c.code ASC',
                [$from, $until, ...$gateways]
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable) {
            return null;
        }

        return array_map(static fn (array $row): array => [
            'gateway' => (string) $row['gateway'],
            'currency' => strtoupper(trim((string) ($row['currency'] ?? ''))),
            'count' => (int) $row['refunds'],
            'amount' => round((float) $row['amount'], 2),
        ], $rows);
    }

    /**
     * @param list<array<string, mixed>>|null $rows
     *
     * @return list<array{merchantTradeNo: string, gateway: string, merchantId: string, tradeNo: string, amount: int, paymentType: string, status: string, info: array<string, string>, expireAt: ?int, createdAt: int, updatedAt: int, nextCheckAt: ?int, details: array<string, string>, simulated: bool, paidAt: ?int, refundPending: bool, base: string, invoiceId: int}>
     */
    private static function tradeList(?array $rows): array
    {
        if ($rows === null) {
            return [];
        }

        $trades = [];
        foreach ($rows as $row) {
            $trades[] = [
                'merchantTradeNo' => (string) $row['merchant_trade_no'],
                'gateway' => (string) $row['gateway'],
                'merchantId' => (string) $row['merchant_id'],
                'tradeNo' => (string) $row['trade_no'],
                'amount' => (int) $row['trade_amt'],
                'paymentType' => (string) $row['payment_type'],
                'status' => (string) $row['status'],
                'info' => self::stringMap($row['info']),
                'expireAt' => $row['expire_at'] === null ? null : (int) $row['expire_at'],
                'createdAt' => (int) $row['created_at'],
                'updatedAt' => (int) $row['updated_at'],
                'nextCheckAt' => $row['next_check_at'] === null ? null : (int) $row['next_check_at'],
                'details' => PaidDetails::decode($row['details']),
                'simulated' => $row['simulated_at'] !== null,
                'paidAt' => $row['paid_at'] === null ? null : (int) $row['paid_at'],
                'refundPending' => $row['refund_pending'] !== null,
                'base' => (string) $row['base_amount'],
                'invoiceId' => (int) $row['invoice_id'],
            ];
        }

        return $trades;
    }

    /**
     * 依交易編號取得同一特店的交易，供每日對帳比對。
     *
     * @param list<string> $merchantTradeNos
     *
     * @return array<string, array{status: string, amount: int, tradeNo: string, invoiceId: int, gateway: string, simulated: bool}> 以交易編號為鍵
     */
    public function tradesByNumbers(string $merchantId, array $merchantTradeNos): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($merchantTradeNos)), 200) as $chunk) {
            $rows = $this->select(
                'SELECT merchant_trade_no, status, trade_amt, trade_no, invoice_id, gateway, simulated_at
                   FROM ' . self::TABLE . '
                  WHERE merchant_id = ?
                    AND merchant_trade_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                array_merge([$merchantId], $chunk)
            );
            if ($rows === null) {
                return [];
            }

            foreach ($rows as $row) {
                $found[(string) $row['merchant_trade_no']] = [
                    'status' => (string) $row['status'],
                    'amount' => (int) $row['trade_amt'],
                    'tradeNo' => (string) $row['trade_no'],
                    'invoiceId' => (int) $row['invoice_id'],
                    'gateway' => (string) $row['gateway'],
                    'simulated' => $row['simulated_at'] !== null,
                ];
            }
        }

        return $found;
    }

    /**
     * 依綠界交易編號取得同一特店的交易，供撥款對帳比對。
     *
     * @param list<string> $tradeNos
     *
     * @return array<string, array{merchantTradeNo: string, status: string, amount: int, tradeNo: string, invoiceId: int, gateway: string, simulated: bool}> 以綠界交易編號為鍵
     */
    public function tradesByTradeNos(string $merchantId, array $tradeNos): array
    {
        $found = [];

        foreach (array_chunk(array_values(array_unique($tradeNos)), 200) as $chunk) {
            $rows = $this->select(
                'SELECT merchant_trade_no, status, trade_amt, trade_no, invoice_id, gateway, simulated_at
                   FROM ' . self::TABLE . '
                  WHERE merchant_id = ?
                    AND trade_no IN (' . implode(', ', array_fill(0, count($chunk), '?')) . ')',
                array_merge([$merchantId], $chunk)
            );
            if ($rows === null) {
                return [];
            }

            foreach ($rows as $row) {
                $found[(string) $row['trade_no']] = [
                    'merchantTradeNo' => (string) $row['merchant_trade_no'],
                    'status' => (string) $row['status'],
                    'amount' => (int) $row['trade_amt'],
                    'tradeNo' => (string) $row['trade_no'],
                    'invoiceId' => (int) $row['invoice_id'],
                    'gateway' => (string) $row['gateway'],
                    'simulated' => $row['simulated_at'] !== null,
                ];
            }
        }

        return $found;
    }

    /**
     * 入帳交易於 WHMCS 記錄的金額與手續費，以及該交易已記錄的退款金額與已沖回的手續費，以帳單的幣別計。
     *
     * 查無該交易的入帳紀錄時回傳 null。
     *
     * @return array{amount: float, fees: float, refunded: float, reversed: float}|null
     */
    public function feeBasis(string $transactionId): ?array
    {
        $row = $this->run(
            'SELECT id, amountin, fees FROM tblaccounts WHERE transid = ? ORDER BY id LIMIT 1',
            [$transactionId]
        )->fetch(PDO::FETCH_ASSOC);

        if (!is_array($row) || !is_numeric($row['amountin']) || (float) $row['amountin'] <= 0) {
            return null;
        }

        // WHMCS 的退款交易以 refundid 指向原交易，手續費記為負值。
        $refunds = $this->run(
            'SELECT COALESCE(SUM(amountout), 0) AS refunded, COALESCE(SUM(fees), 0) AS fees FROM tblaccounts WHERE refundid = ?',
            [(int) $row['id']]
        )->fetch(PDO::FETCH_ASSOC);

        return [
            'amount' => round((float) $row['amountin'], 2),
            'fees' => is_numeric($row['fees']) ? round((float) $row['fees'], 2) : 0.0,
            'refunded' => is_array($refunds) ? round((float) $refunds['refunded'], 2) : 0.0,
            'reversed' => is_array($refunds) ? round(-1 * (float) $refunds['fees'], 2) : 0.0,
        ];
    }

    /** 帳單於 WHMCS 的退款交易合計，以帳單的幣別計。 */
    public function refundedAmount(int $invoiceId): float
    {
        $row = $this->run(
            'SELECT COALESCE(SUM(amountout), 0) AS refunded FROM tblaccounts WHERE invoiceid = ?',
            [$invoiceId]
        )->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? (float) $row['refunded'] : 0.0;
    }

    /**
     * 清除指定客戶各帳單的繳費資訊、付款明細與超商條碼。交易編號、金額與狀態不變。
     *
     * @return int 清除的筆數
     */
    public function forgetClient(int $clientId): int
    {
        try {
            $statement = $this->run(
                'UPDATE ' . self::TABLE . '
                    SET info = NULL, details = NULL, barcode = NULL
                  WHERE invoice_id IN (SELECT id FROM tblinvoices WHERE userid = ?)
                    AND (info IS NOT NULL OR details IS NOT NULL OR barcode IS NOT NULL)',
                [$clientId]
            );
        } catch (\Throwable $e) {
            if ($this->isMissingSchema($e)) {
                return 0;
            }
            throw $e;
        }

        return $statement->rowCount();
    }

    /**
     * 付款時間落在指定區間的已入帳交易，供每日對帳比對。
     *
     * @return list<array{merchantTradeNo: string, tradeNo: string, amount: int, invoiceId: int, gateway: string, paidAt: int}>
     */
    public function paidBetween(string $merchantId, int $from, int $until, int $limit): array
    {
        $rows = $this->select(
            'SELECT merchant_trade_no, trade_no, trade_amt, invoice_id, gateway, paid_at
               FROM ' . self::TABLE . '
              WHERE merchant_id = ? AND status = ? AND paid_at IS NOT NULL AND paid_at >= ? AND paid_at <= ?
              ORDER BY paid_at ASC, merchant_trade_no ASC
              LIMIT ' . max(1, min(5000, $limit)),
            [$merchantId, self::STATUS_PAID, $from, $until]
        );
        if ($rows === null) {
            return [];
        }

        $paid = [];
        foreach ($rows as $row) {
            $paid[] = [
                'merchantTradeNo' => (string) $row['merchant_trade_no'],
                'tradeNo' => (string) $row['trade_no'],
                'amount' => (int) $row['trade_amt'],
                'invoiceId' => (int) $row['invoice_id'],
                'gateway' => (string) $row['gateway'],
                'paidAt' => (int) $row['paid_at'],
            ];
        }

        return $paid;
    }

    /**
     * 綠界暫時無法查詢時，延後到期的查詢。
     *
     * @param string|null $gateway 只延後這個付款方式；null 表示全部
     */
    public function deferChecks(?string $gateway, int $until): void
    {
        $this->ensureTable();

        $sql = 'UPDATE ' . self::TABLE . '
                   SET next_check_at = ?
                 WHERE status IN (?, ?) AND next_check_at IS NOT NULL AND next_check_at < ?';
        $args = [$until, self::STATUS_CREATED, self::STATUS_PENDING, $until];
        if ($gateway !== null) {
            $sql .= ' AND gateway = ?';
            $args[] = $gateway;
        }

        $this->run($sql, $args);
    }

    /**
     * 刪除逾期且未收到任何通知的付款表單紀錄。
     * 保留期限長於最長的查詢時間表。
     */
    public function pruneCreated(int $before): void
    {
        try {
            $this->run(
                'DELETE FROM ' . self::TABLE . ' WHERE status = ? AND created_at < ?',
                [self::STATUS_CREATED, $before]
            );
        } catch (\Throwable $e) {
            if (!$this->isMissingSchema($e)) {
                throw $e;
            }
        }
    }

    /**
     * 刪除保留期限之前、已結束的交易紀錄：已入帳的交易，以及未入帳且已逾繳費期限的交易。
     * 入帳中、退款處理中或有結果不明退款的交易不刪除。
     *
     * @param int $before 建立與最後更新時間皆早於此時間者才刪除
     *
     * @return int 刪除的筆數
     */
    public function purge(string $gateway, int $before, int $now, int $limit): int
    {
        $rows = $this->select(
            'SELECT merchant_trade_no FROM ' . self::TABLE . '
              WHERE gateway = ? AND created_at < ? AND updated_at < ?
                AND refund_pending IS NULL
                AND (refund_hold IS NULL OR refund_hold < ?)
                AND (status = ? OR (status IN (?, ?) AND (expire_at IS NULL OR expire_at < ?)))
              ORDER BY created_at ASC
              LIMIT ' . max(1, min($limit, 1000)),
            [$gateway, $before, $before, $now, self::STATUS_PAID, self::STATUS_CREATED, self::STATUS_PENDING, $now]
        );
        if ($rows === null || $rows === []) {
            return 0;
        }

        $numbers = array_map(static fn (array $row): string => (string) $row['merchant_trade_no'], $rows);
        $deleted = $this->run(
            'DELETE FROM ' . self::TABLE . '
              WHERE gateway = ? AND merchant_trade_no IN (' . implode(', ', array_fill(0, count($numbers), '?')) . ')',
            array_merge([$gateway], $numbers)
        );

        return $deleted->rowCount();
    }

    /**
     * 指定時間之後建立或付款的交易，由新到舊，供匯出使用。資料表不存在時回傳空陣列。
     *
     * @return list<array{merchantTradeNo: string, tradeNo: string, invoiceId: int, gateway: string, merchantId: string, amount: int, paymentType: string, status: string, createdAt: int, paidAt: ?int, expireAt: ?int, base: string}>
     */
    public function exportRows(int $since, int $limit): array
    {
        $rows = $this->select(
            'SELECT merchant_trade_no, trade_no, invoice_id, gateway, merchant_id, trade_amt, payment_type, status,
                    created_at, paid_at, expire_at, base_amount
               FROM ' . self::TABLE . '
              WHERE created_at >= ? OR paid_at >= ?
              ORDER BY created_at DESC, merchant_trade_no ASC
              LIMIT ' . max(1, min($limit, 20000)),
            [$since, $since]
        );

        return array_map(static fn (array $row): array => [
            'merchantTradeNo' => (string) $row['merchant_trade_no'],
            'tradeNo' => (string) $row['trade_no'],
            'invoiceId' => (int) $row['invoice_id'],
            'gateway' => (string) $row['gateway'],
            'merchantId' => (string) $row['merchant_id'],
            'amount' => (int) $row['trade_amt'],
            'paymentType' => (string) $row['payment_type'],
            'status' => (string) $row['status'],
            'createdAt' => (int) $row['created_at'],
            'paidAt' => $row['paid_at'] === null ? null : (int) $row['paid_at'],
            'expireAt' => $row['expire_at'] === null ? null : (int) $row['expire_at'],
            'base' => (string) $row['base_amount'],
        ], $rows ?? []);
    }

    /**
     * 各付款方式的交易統計，供後台總覽頁顯示。資料表不存在時回傳 null。
     *
     * @param int $since 已入帳與已逾期的統計起點
     *
     * @return list<array{gateway: string, paidCount: int, paidAmount: int, openCount: int, openAmount: int, expiredCount: int, refundCount: int}>|null
     */
    public function summary(int $since, int $now): ?array
    {
        $paid = '(status = ? AND (paid_at >= ? OR (paid_at IS NULL AND updated_at >= ?)))';
        $open = '(status = ? AND (expire_at IS NULL OR expire_at >= ?))';

        $rows = $this->select(
            'SELECT gateway,
                    SUM(CASE WHEN ' . $paid . ' THEN 1 ELSE 0 END) AS paid_count,
                    SUM(CASE WHEN ' . $paid . ' THEN trade_amt ELSE 0 END) AS paid_amount,
                    SUM(CASE WHEN ' . $open . ' THEN 1 ELSE 0 END) AS open_count,
                    SUM(CASE WHEN ' . $open . ' THEN trade_amt ELSE 0 END) AS open_amount,
                    SUM(CASE WHEN status = ? AND expire_at < ? AND expire_at >= ? THEN 1 ELSE 0 END) AS expired_count,
                    SUM(CASE WHEN refund_pending IS NOT NULL THEN 1 ELSE 0 END) AS refund_count
               FROM ' . self::TABLE . '
              GROUP BY gateway
              ORDER BY gateway ASC',
            [
                self::STATUS_PAID, $since, $since,
                self::STATUS_PAID, $since, $since,
                self::STATUS_PENDING, $now,
                self::STATUS_PENDING, $now,
                self::STATUS_PENDING, $now, $since,
            ]
        );
        if ($rows === null) {
            return null;
        }

        return array_map(static fn (array $row): array => [
            'gateway' => (string) $row['gateway'],
            'paidCount' => (int) $row['paid_count'],
            'paidAmount' => (int) $row['paid_amount'],
            'openCount' => (int) $row['open_count'],
            'openAmount' => (int) $row['open_amount'],
            'expiredCount' => (int) $row['expired_count'],
            'refundCount' => (int) $row['refund_count'],
        ], $rows);
    }

    /** 停止查詢建立已久的交易（例如付款方式停用後留下的紀錄）。 */
    public function expireChecks(int $before): void
    {
        try {
            $this->run(
                'UPDATE ' . self::TABLE . '
                    SET next_check_at = NULL
                  WHERE status IN (?, ?) AND next_check_at IS NOT NULL AND created_at < ?',
                [self::STATUS_CREATED, self::STATUS_PENDING, $before]
            );
        } catch (\Throwable $e) {
            if (!$this->isMissingSchema($e)) {
                throw $e;
            }
        }
    }

    /**
     * 處理長時間停在「入帳中」的交易：WHMCS 已有入帳紀錄者標記為已入帳；
     * 沒有的恢復原狀態並排入查詢，由排程向綠界確認。
     */
    public function settleStaleClaims(int $now): void
    {
        try {
            $rows = $this->run(
                'SELECT merchant_trade_no, trade_no, next_check_at FROM ' . self::TABLE . '
                  WHERE status = ? AND updated_at < ?
                  LIMIT ' . self::STALE_SWEEP_LIMIT,
                [self::STATUS_PROCESSING, $now - self::STALE_SWEEP_SECONDS]
            )->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            if ($this->isMissingSchema($e)) {
                return;
            }
            throw $e;
        }

        foreach ($rows as $row) {
            $merchantTradeNo = (string) $row['merchant_trade_no'];
            $tradeNo = (string) $row['trade_no'];

            if ($tradeNo !== '' && $this->transactionExists($tradeNo)) {
                $this->completePayment($merchantTradeNo, $now);
                continue;
            }

            $this->run(
                'UPDATE ' . self::TABLE . '
                    SET status = CASE WHEN info IS NULL THEN ? ELSE ? END, updated_at = ?, next_check_at = ?
                  WHERE merchant_trade_no = ? AND status = ? AND updated_at < ?',
                [self::STATUS_CREATED, self::STATUS_PENDING, $now, $now,
                    $merchantTradeNo, self::STATUS_PROCESSING, $now - self::STALE_SWEEP_SECONDS]
            );
        }
    }

    /**
     * 款項已寫入 WHMCS 但交易紀錄仍為「入帳中」時，補正為已入帳。
     *
     * @return bool 是否補上了
     */
    public function recoverBooked(string $tradeNo, string $gateway, int $now): bool
    {
        try {
            $row = $this->run(
                'SELECT merchant_trade_no FROM ' . self::TABLE . '
                  WHERE trade_no = ? AND gateway = ? AND status = ? AND updated_at < ?
                  LIMIT 1',
                [$tradeNo, $gateway, self::STATUS_PROCESSING, $now - self::STALE_CLAIM_SECONDS]
            )->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            if ($this->isMissingSchema($e)) {
                return false;
            }
            throw $e;
        }

        if (!is_array($row) || !$this->transactionExists($tradeNo)) {
            return false;
        }

        $this->completePayment((string) $row['merchant_trade_no'], $now);

        return true;
    }

    /**
     * 已啟用的付款模組（tblpaymentgateways 中有設定值者）。
     *
     * @return list<string>|null 查不到時回傳 null
     */
    public function activeGateways(): ?array
    {
        try {
            $rows = $this->run('SELECT DISTINCT gateway FROM tblpaymentgateways')->fetchAll(PDO::FETCH_COLUMN);
        } catch (\Throwable) {
            return null;
        }

        return array_values(array_map('strval', $rows));
    }

    /**
     * 以綠界交易編號（即 WHMCS 的交易編號）取得已入帳的交易，供退款使用。
     *
     * @return array{merchantTradeNo: string, invoiceId: int, merchantId: string, amount: int, paymentType: string, base: string}|null
     */
    public function findPaidByTradeNo(string $tradeNo, string $gateway): ?array
    {
        try {
            // 較早版本建立的資料表沒有 base_amount 欄位，退款不因此受阻。
            $row = $this->run(
                'SELECT *
                   FROM ' . self::TABLE . '
                  WHERE trade_no = ? AND gateway = ? AND status = ?
                  LIMIT 1',
                [$tradeNo, $gateway, self::STATUS_PAID]
            )->fetch(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            if ($this->isMissingSchema($e)) {
                return null;
            }
            throw $e;
        }

        if (!is_array($row)) {
            return null;
        }

        return [
            'merchantTradeNo' => (string) $row['merchant_trade_no'],
            'invoiceId' => (int) $row['invoice_id'],
            'merchantId' => (string) $row['merchant_id'],
            'amount' => (int) $row['trade_amt'],
            'paymentType' => (string) $row['payment_type'],
            'base' => (string) ($row['base_amount'] ?? ''),
        ];
    }

    /**
     * 已入帳交易的付款明細，以及結果不明、尚待確認的退款請求。
     *
     * @return array{details: array<string, string>, pending: ?array{amount: int, action: string, refunded: ?int, at: int}, pendingRaw: ?string}
     */
    public function tradeExtras(string $merchantTradeNo): array
    {
        $this->ensureTable();

        $row = $this->run(
            'SELECT details, refund_pending FROM ' . self::TABLE . ' WHERE merchant_trade_no = ? LIMIT 1',
            [$merchantTradeNo]
        )->fetch(PDO::FETCH_ASSOC);

        $raw = is_array($row) && is_string($row['refund_pending']) ? $row['refund_pending'] : null;
        $decoded = $raw === null ? null : json_decode($raw, true);
        $pending = null;
        if (is_array($decoded)
            && is_int($decoded['amount'] ?? null)
            && is_string($decoded['action'] ?? null)
            && is_int($decoded['at'] ?? null)
        ) {
            $pending = [
                'amount' => $decoded['amount'],
                'action' => $decoded['action'],
                'refunded' => is_int($decoded['refunded'] ?? null) ? $decoded['refunded'] : null,
                'at' => $decoded['at'],
            ];
        }

        return [
            'details' => PaidDetails::decode(is_array($row) ? $row['details'] : null),
            'pending' => $pending,
            'pendingRaw' => $raw,
        ];
    }

    /**
     * 退款前鎖定交易，同一時間僅一個退款請求可取得。
     * 結果不明的退款持續鎖定至時限屆滿；屆滿後取得鎖定時一併清除待確認的紀錄。
     */
    public function holdRefund(string $merchantTradeNo, int $now, int $until): bool
    {
        $this->ensureTable();

        $updated = $this->run(
            'UPDATE ' . self::TABLE . '
                SET refund_hold = ?, refund_pending = NULL
              WHERE merchant_trade_no = ? AND status = ? AND (refund_hold IS NULL OR refund_hold < ?)',
            [$until, $merchantTradeNo, self::STATUS_PAID, $now]
        );

        return $updated->rowCount() === 1;
    }

    /**
     * 記錄結果不明的退款請求，供下次退款時向綠界確認。
     *
     * @param array{amount: int, action: string, refunded: ?int, at: int} $pending
     */
    public function markRefundPending(string $merchantTradeNo, array $pending): void
    {
        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . ' SET refund_pending = ? WHERE merchant_trade_no = ?',
            [json_encode($pending, JSON_THROW_ON_ERROR), $merchantTradeNo]
        );
    }

    /**
     * 接手待確認的退款請求並重新鎖定交易。同時到達的請求僅一個取得。
     *
     * @param string $pendingRaw tradeExtras() 回傳的 pendingRaw
     */
    public function claimRefundPending(string $merchantTradeNo, string $pendingRaw, int $until): bool
    {
        $this->ensureTable();

        $updated = $this->run(
            'UPDATE ' . self::TABLE . '
                SET refund_pending = NULL, refund_hold = ?
              WHERE merchant_trade_no = ? AND status = ? AND refund_pending = ?',
            [$until, $merchantTradeNo, self::STATUS_PAID, $pendingRaw]
        );

        return $updated->rowCount() === 1;
    }

    public function releaseRefund(string $merchantTradeNo): void
    {
        $this->ensureTable();
        $this->run(
            'UPDATE ' . self::TABLE . ' SET refund_hold = NULL WHERE merchant_trade_no = ?',
            [$merchantTradeNo]
        );
    }

    /**
     * 查詢交易紀錄表。資料表不存在時回傳 null，不建表；
     * 資料表為較早版本的結構時，補上欄位後再查詢。
     *
     * @param list<mixed> $args
     *
     * @return list<array<string, mixed>>|null
     */
    private function select(string $sql, array $args): ?array
    {
        try {
            return $this->run($sql, $args)->fetchAll(PDO::FETCH_ASSOC);
        } catch (\Throwable $e) {
            if (!$this->isMissingSchema($e)) {
                throw $e;
            }
            if ($this->tableState() !== 'outdated') {
                return null;
            }
        }

        $this->ensureTable();

        return $this->run($sql, $args)->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * 將 JSON 物件還原為字串對照表；非字串的鍵或值略過。
     *
     * @return array<string, string>
     */
    private static function stringMap(mixed $json): array
    {
        $data = is_string($json) ? json_decode($json, true) : null;
        if (!is_array($data)) {
            return [];
        }

        $clean = [];
        foreach ($data as $key => $value) {
            if (is_string($key) && is_string($value)) {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    public function ensureTable(): void
    {
        if ($this->tableReady) {
            return;
        }

        // 先檢查資料表結構，已是最新即不送出建表語法。
        if (!$this->schemaIsCurrent()) {
            $this->createTable();
            if (!$this->schemaIsCurrent()) {
                $this->addMissingColumns();
            }
        }

        $this->tableReady = true;
    }

    /**
     * 資料表狀態，供設定頁的環境檢查顯示。不建表、不變更結構。
     *
     * @return string current、outdated 或 missing
     */
    public function tableState(): string
    {
        if ($this->schemaIsCurrent()) {
            return 'current';
        }

        try {
            $this->run('SELECT merchant_trade_no FROM ' . self::TABLE . ' LIMIT 1');
        } catch (\Throwable) {
            return 'missing';
        }

        return 'outdated';
    }

    private function schemaIsCurrent(): bool
    {
        try {
            $this->run('SELECT ' . self::CURRENT_COLUMNS . ' FROM ' . self::TABLE . ' LIMIT 1');
        } catch (\Throwable) {
            return false;
        }

        return true;
    }

    private function createTable(): void
    {
        $columns = '
            merchant_trade_no VARCHAR(20) NOT NULL,
            invoice_id INT NOT NULL,
            gateway VARCHAR(20) NOT NULL,
            merchant_id VARCHAR(10) NOT NULL,
            trade_no VARCHAR(20) NOT NULL,
            trade_amt INT NOT NULL,
            payment_type VARCHAR(50) NOT NULL,
            status VARCHAR(10) NOT NULL,
            info TEXT NULL,
            expire_at BIGINT NULL,
            created_at BIGINT NOT NULL,
            updated_at BIGINT NOT NULL,
            next_check_at BIGINT NULL,
            checks INT NOT NULL DEFAULT 0,
            refund_hold BIGINT NULL,
            details TEXT NULL,
            mailed_at BIGINT NULL,
            barcode TEXT NULL,
            refund_pending TEXT NULL,
            reminded_at BIGINT NULL,
            simulated_at BIGINT NULL,
            paid_at BIGINT NULL,
            base_amount VARCHAR(20) NOT NULL DEFAULT \'\',
            PRIMARY KEY (merchant_trade_no)';

        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            // 交易編號區分大小寫，使用二進位比對。
            $this->run(
                'CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (' . $columns . ',
                    KEY idx_invoice (invoice_id, gateway),
                    KEY idx_trade (trade_no),
                    KEY idx_check (next_check_at)
                ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_bin'
            );
        } else {
            $this->run('CREATE TABLE IF NOT EXISTS ' . self::TABLE . ' (' . $columns . ')');
        }
    }

    /** 為較早版本建立的資料表補上新增的欄位與索引。 */
    private function addMissingColumns(): void
    {
        $changes = [
            'ADD COLUMN next_check_at BIGINT NULL',
            'ADD COLUMN checks INT NOT NULL DEFAULT 0',
            'ADD COLUMN refund_hold BIGINT NULL',
            'ADD COLUMN details TEXT NULL',
            'ADD COLUMN mailed_at BIGINT NULL',
            'ADD COLUMN barcode TEXT NULL',
            'ADD COLUMN refund_pending TEXT NULL',
            'ADD COLUMN reminded_at BIGINT NULL',
            'ADD COLUMN simulated_at BIGINT NULL',
            'ADD COLUMN paid_at BIGINT NULL',
            'ADD COLUMN base_amount VARCHAR(20) NOT NULL DEFAULT \'\'',
        ];
        if ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME) === 'mysql') {
            $changes[] = 'ADD INDEX idx_check (next_check_at)';
        }

        foreach ($changes as $change) {
            try {
                $this->run('ALTER TABLE ' . self::TABLE . ' ' . $change);
            } catch (\Throwable) {
                // 欄位已存在
            }
        }

        // 再次確認，仍不符則向上拋出錯誤。
        $this->run('SELECT ' . self::CURRENT_COLUMNS . ' FROM ' . self::TABLE . ' LIMIT 1');
    }

    /**
     * @param list<mixed> $values
     * @param string      $base   外幣帳單換算收款時的帳單幣別金額（BaseAmount::field()）
     *
     * @return bool 交易編號已存在時回傳 false
     */
    private function insert(array $values, string $base = ''): bool
    {
        $sql = 'INSERT INTO ' . self::TABLE . '
            (merchant_trade_no, invoice_id, gateway, merchant_id, trade_no, trade_amt,
             payment_type, status, info, expire_at, created_at, updated_at, next_check_at, base_amount)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
        $values[] = $base;

        try {
            $statement = $this->pdo->prepare($sql);
            if ($statement === false) {
                throw new \RuntimeException('Database query failed');
            }
            if ($statement->execute($values) === false) {
                if ($this->isDuplicateKey($statement->errorInfo())) {
                    return false;
                }
                throw new \RuntimeException('Database query failed');
            }
        } catch (PDOException $e) {
            if ($this->isDuplicateKey($e->errorInfo ?? [])) {
                return false;
            }
            throw $e;
        }

        return true;
    }

    /**
     * 僅將主鍵重複視為交易已存在；同屬 SQLSTATE 23000 的其他錯誤不算。
     *
     * @param array<int, mixed> $errorInfo PDO 的 errorInfo：[SQLSTATE, 驅動程式錯誤碼, 訊息]
     */
    private function isDuplicateKey(array $errorInfo): bool
    {
        if ((string) ($errorInfo[0] ?? '') !== '23000') {
            return false;
        }

        $code = (int) ($errorInfo[1] ?? 0);

        return match ($this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME)) {
            'mysql' => $code === 1062,
            'sqlite' => $code === 19 && str_contains((string) ($errorInfo[2] ?? ''), 'UNIQUE'),
            default => true,
        };
    }

    private function isMissingTable(PDOException $e): bool
    {
        return (string) $e->getCode() === '42S02' || str_contains($e->getMessage(), 'no such table');
    }

    /** 資料表不存在，或為較早版本建立、缺少新欄位。 */
    private function isMissingSchema(\Throwable $e): bool
    {
        if (!$e instanceof PDOException) {
            return false;
        }

        return $this->isMissingTable($e)
            || (string) $e->getCode() === '42S22'
            || str_contains($e->getMessage(), 'no such column');
    }

    /**
     * @param list<mixed> $args
     */
    private function run(string $sql, array $args = []): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);
        if ($statement === false || $statement->execute($args) === false) {
            throw new \RuntimeException('Database query failed');
        }

        return $statement;
    }
}
