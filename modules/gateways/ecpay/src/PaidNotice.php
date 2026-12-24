<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 入帳通知：款項入帳後，將帳單編號、付款方式與金額傳送至 Webhook。由 WHMCS 排程執行。
 *
 * 不在綠界的通知流程中連線；入帳後的下一次排程執行時傳送，同一筆交易僅傳送一次。
 * 啟用之前入帳的交易不傳送；排程中斷期間入帳的交易於恢復後補送，以 LOOKBACK 秒為限。
 * 訊息不含客戶資料，不計入事件通知的每小時上限。
 */
final class PaidNotice
{
    /** 總覽 addon 模組的設定名稱。 */
    public const SETTING = 'WebhookPaid';
    public const MIN_SETTING = 'WebhookPaidMin';

    /** 自訂 Webhook 的 category 欄位。 */
    public const CATEGORY = 'paid';

    /** 已傳送的交易在狀態紀錄表中的名稱前綴。 */
    public const STATE_PREFIX = 'paid:';

    /** 處理進度在狀態紀錄表中的名稱。 */
    public const CURSOR = 'paid-cursor';

    /** 排程中斷後補送的範圍（秒）。 */
    public const LOOKBACK = 86400;

    /** 已傳送紀錄的保留時間（秒），須長於 LOOKBACK。 */
    public const KEEP_SECONDS = 3 * 86400;

    /** 每次排程傳送的數量上限。 */
    public const MAX_PER_RUN = 10;

    /** 金額門檻的上限（新臺幣）。 */
    public const MIN_AMOUNT_MAX = 99999999;

    /** 連續兩則之間的間隔（毫秒），避免超出接收端的頻率限制。 */
    public const PAUSE_MS = 400;

    /** 每次排程的執行時間上限（秒）。 */
    private const TIME_BUDGET = 15;

    /** 每次查詢與前一次重疊的秒數，涵蓋查詢當下尚未寫入完成的交易。 */
    private const OVERLAP = 600;

    private const BATCH = 200;

    /**
     * @param int                      $minAmount 金額門檻（新臺幣）；低於此金額的交易不傳送
     * @param (\Closure(): float)|null $clock     目前時間（秒）；未指定時使用系統時間
     * @param (\Closure(): void)|null  $pause     連續兩則之間的等待；未指定時不等待
     */
    public function __construct(
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly Webhook $webhook,
        private readonly int $minAmount = 0,
        private readonly ?\Closure $clock = null,
        private readonly ?\Closure $pause = null,
    ) {
    }

    /**
     * 由總覽 addon 模組的設定決定是否傳送。
     *
     * @return int 送達至少一個對象的則數
     */
    public static function runFromWhmcs(int $now): int
    {
        $values = Digest::values();
        $state = StateStore::fromWhmcs();
        $webhook = MonthlyNotice::enabled($values[self::SETTING] ?? null)
            ? Webhook::fromValues($values, null, $state)
            : null;

        if ($webhook === null) {
            // 停用期間不保留進度，重新啟用時自當時起算。
            $state->remove(self::CURSOR);

            return 0;
        }

        return (new self(
            TradeStore::fromWhmcs(),
            $state,
            $webhook,
            self::minAmount($values[self::MIN_SETTING] ?? null),
            null,
            static function (): void {
                usleep(self::PAUSE_MS * 1000);
            }
        ))->run($now);
    }

    /** 金額門檻的設定值；未填寫或格式不符時為 0。 */
    public static function minAmount(mixed $value): int
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/\A[0-9]{1,8}\z/', $value) === 1 ? min((int) $value, self::MIN_AMOUNT_MAX) : 0;
    }

    /**
     * @return int 送達至少一個對象的則數
     */
    public function run(int $now): int
    {
        $cursor = $this->state->read(self::CURSOR);
        if ($cursor === null || !ctype_digit($cursor) || (int) $cursor > $now) {
            // 啟用後的第一次執行僅記錄起點：此刻之後入帳的交易才傳送。進度晚於目前時間時亦自此刻起算。
            $this->state->put(self::CURSOR, (string) $now, $now);

            return 0;
        }

        // 起點只往後移動，不早於啟用的時間。
        $since = max((int) $cursor, $now - self::LOOKBACK);
        $rows = $this->store->bookedSince($since, self::BATCH);

        $done = [];
        foreach ($this->state->recent(self::STATE_PREFIX, self::BATCH) as $record) {
            $done[$record['name']] = true;
        }

        $started = $this->now();
        $attempts = 0;
        $delivered = 0;
        $next = $now - self::OVERLAP;

        foreach ($rows as $row) {
            $name = self::STATE_PREFIX . $row['merchantTradeNo'];
            if (isset($done[$name]) || $row['amount'] < $this->minAmount) {
                continue;
            }
            if ($attempts >= self::MAX_PER_RUN || $this->now() - $started > self::TIME_BUDGET) {
                // 其餘的交易留待下一次執行。
                $next = min($next, $row['bookedAt']);

                break;
            }
            if (!$this->state->claim($name, $now)) {
                continue;
            }

            if ($attempts > 0 && $this->pause !== null) {
                ($this->pause)();
            }
            $attempts++;
            if ($this->send($row, $now)) {
                $delivered++;
            }
        }

        if ($attempts > $delivered && function_exists('logActivity')) {
            logActivity('ECPay 總覽：入帳通知 ' . ($attempts - $delivered) . ' 則未送達 Webhook');
        }

        if (count($rows) >= self::BATCH) {
            $next = min($next, $rows[count($rows) - 1]['bookedAt']);
        }
        $this->state->put(self::CURSOR, (string) max($since, $next), $now);

        return $delivered;
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, gateway: string, merchantId: string, tradeNo: string, amount: int, bookedAt: int} $row
     */
    private function send(array $row, int $now): bool
    {
        try {
            $method = PaymentMethod::fromModule($row['gateway'])->label();
        } catch (\Throwable) {
            $method = $row['gateway'];
        }

        $facts = ['付款方式' => $method]
            + Alerts::tradeFacts($row['invoiceId'], $row['merchantTradeNo'], $row['tradeNo'], $row['amount'])
            + ['環境' => in_array($row['merchantId'], Settings::publicTestMerchants(), true) ? '測試' : '正式'];

        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $html = '<p>' . $e('帳單 #' . $row['invoiceId'] . ' 已入帳。') . '</p><table cellpadding="4" cellspacing="0" border="0">';
        foreach ($facts as $label => $value) {
            $html .= '<tr><td>' . $e($label) . '</td><td><strong>' . $e($value) . '</strong></td></tr>';
        }
        $html .= '</table>';

        try {
            return $this->webhook->deliver(
                '綠界入帳通知：帳單 #' . $row['invoiceId'] . '，NT$ ' . number_format($row['amount']),
                $html,
                self::CATEGORY,
                $now,
                true
            );
        } catch (\Throwable) {
            return false;
        }
    }

    private function now(): float
    {
        return $this->clock === null ? microtime(true) : ($this->clock)();
    }
}
