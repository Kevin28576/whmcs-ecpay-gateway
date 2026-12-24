<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 取號逾期通知：已取號的 ATM、超商代碼或超商條碼於繳費期限屆滿後仍未繳費時，寄送一封通知信給客戶。由 WHMCS 排程執行。
 *
 * 期限屆滿滿 GRACE 秒後才通知，保留綠界付款通知送達的時間；超商條碼為 BARCODE_GRACE 秒。
 * 僅通知帳單仍為 Unpaid 的交易；同一張帳單有多筆取號時，僅通知最晚到達通知時間的一筆。同一筆交易僅通知一次。
 * 啟用之前屆滿的交易不通知；排程中斷期間屆滿的交易於恢復後補寄，以 LOOKBACK 秒為限。
 */
final class ExpiryNotice
{
    /** 已通知的交易在狀態紀錄表中的名稱前綴。 */
    public const STATE_PREFIX = 'expired:';

    /** 各付款方式的處理進度在狀態紀錄表中的名稱前綴。 */
    public const CURSOR_PREFIX = 'expiry-cursor:';

    /** 期限屆滿至通知的等待時間（秒）。 */
    public const GRACE = 3600;

    /**
     * 超商條碼的等待時間（秒）。綠界於消費者繳費兩天後才通知付款結果。
     *
     * @see https://developers.ecpay.com.tw/2878/
     */
    public const BARCODE_GRACE = 3 * 86400;

    /** 排程中斷後補寄的範圍（秒）。 */
    public const LOOKBACK = 86400;

    /** 已通知紀錄的保留時間（秒）。 */
    public const KEEP_SECONDS = 7 * 86400;

    /** 每次排程寄出的通知數量上限。 */
    public const MAX_PER_RUN = 20;

    /** 每次排程的執行時間上限（秒）。 */
    private const TIME_BUDGET = 15;

    private const BATCH = 100;

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly Ledger $ledger,
        private readonly Mailer $mailer,
        private readonly ?Alerts $alerts = null,
    ) {
    }

    /**
     * 排程進入點：逐一處理已啟用且勾選逾期通知的付款方式。
     */
    public static function runAll(int $now): void
    {
        $store = TradeStore::fromWhmcs();
        $state = StateStore::fromWhmcs();
        $active = $store->activeGateways();
        $deadline = microtime(true) + self::TIME_BUDGET;
        $budget = self::MAX_PER_RUN;

        $cursors = [];
        foreach ($state->recent(self::CURSOR_PREFIX, 20) as $record) {
            $cursors[$record['name']] = true;
        }

        foreach (PaymentMethod::cases() as $method) {
            if (!$method->hasPaymentInfo() && $method !== PaymentMethod::All) {
                continue;
            }

            $module = $method->module();

            try {
                $settings = null;
                $params = [];
                if ($active === null || in_array($module, $active, true)) {
                    $params = getGatewayVariables($module);
                    if (is_array($params) && !empty($params['type'])) {
                        $settings = Settings::fromParams($method, $params);
                    }
                }

                if ($settings === null || !$settings->expiredEmail) {
                    // 停用期間不保留進度，重新啟用時自當時起算。
                    foreach (self::cursors($method) as $name) {
                        if (isset($cursors[$name])) {
                            $state->remove($name);
                        }
                    }

                    continue;
                }
                if ($budget < 1 || microtime(true) >= $deadline) {
                    continue;
                }

                $budget -= (new self(
                    $settings,
                    $store,
                    $state,
                    new WhmcsLedger($module, (string) ($params['name'] ?? $module)),
                    new WhmcsMailer(),
                    Alerts::forSettings($settings)
                ))->run($now, $budget, $deadline);
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay expiry notice (' . $module . '): ' . get_class($e));
                }
            }
        }
    }

    /**
     * @return int 這次寄送了幾筆交易的通知，含未能寄出的
     */
    public function run(int $now, int $limit, float $deadline = INF): int
    {
        if (!$this->settings->expiredEmail
            || !$this->settings->isConfigured()
            || !$this->settings->canRecord()
        ) {
            return 0;
        }

        $handled = 0;
        foreach (self::passes($this->settings->method) as [$suffix, $grace, $barcode]) {
            $handled += $this->pass($suffix, $grace, $barcode, $now, $limit - $handled, $deadline);
        }

        return $handled;
    }

    /**
     * 付款方式的處理進度在狀態紀錄表中的名稱。
     *
     * @return list<string>
     */
    public static function cursors(PaymentMethod $method): array
    {
        return array_map(
            static fn (array $pass): string => self::CURSOR_PREFIX . $method->module() . $pass[0],
            self::passes($method)
        );
    }

    /**
     * 付款方式須處理的範圍：進度名稱的後綴、等待時間，以及是否僅限超商條碼（null 為不區分）。
     * 全部付款方式中，超商條碼的等待時間與其他種類不同，進度分開記錄。
     *
     * @return list<array{string, int, ?bool}>
     */
    private static function passes(PaymentMethod $method): array
    {
        return match ($method) {
            PaymentMethod::Barcode => [['', self::BARCODE_GRACE, null]],
            PaymentMethod::All => [['', self::GRACE, false], [':barcode', self::BARCODE_GRACE, true]],
            default => [['', self::GRACE, null]],
        };
    }

    private static function graceOf(PaymentMethod $kind): int
    {
        return $kind === PaymentMethod::Barcode ? self::BARCODE_GRACE : self::GRACE;
    }

    private function pass(string $suffix, int $grace, ?bool $barcode, int $now, int $limit, float $deadline): int
    {
        $method = $this->settings->method;
        $name = self::CURSOR_PREFIX . $method->module() . $suffix;
        $cursor = (string) $this->state->read($name);
        if (preg_match('/\A([0-9]{1,12})(?:\|([0-9A-Za-z]{1,20}))?\z/', $cursor, $found) !== 1 || (int) $found[1] > $now) {
            // 啟用後的第一次執行僅記錄起點：此刻之後屆滿的交易才通知。進度晚於目前時間時亦自此刻起算。
            $this->state->put($name, (string) $now, $now);

            return 0;
        }

        // 進度為（繳費期限、特店交易編號）：期限相同的交易依編號接續。
        $until = $now - $grace;
        $after = (int) $found[1];
        $afterNo = $found[2] ?? '';
        if ($after < $until - self::LOOKBACK) {
            $after = $until - self::LOOKBACK;
            $afterNo = '';
        }
        if ($limit < 1 || $after > $until || ($after === $until && $afterNo === '')) {
            return 0;
        }

        $rows = $this->store->expiredInfo(
            $method->module(),
            $this->settings->merchantId,
            $after,
            $afterNo,
            $until,
            self::BATCH,
            $barcode
        );
        $handled = 0;
        $stopped = false;

        foreach ($rows as $row) {
            if ($handled >= $limit || microtime(true) >= $deadline) {
                // 其餘的交易留待下一次執行。
                $stopped = true;

                break;
            }

            $kind = $method->infoKind($row['paymentType']);
            $payer = null;
            if ($kind !== null && $kind->hasPaymentInfo()) {
                try {
                    $payer = $this->payer($row, $kind);
                } catch (\Throwable) {
                    // 無法判定時不略過，留待下一次執行。
                    $stopped = true;

                    break;
                }
            }
            $after = $row['expireAt'];
            $afterNo = $row['merchantTradeNo'];

            if ($kind === null || $payer === null || !$this->state->claim(self::STATE_PREFIX . $row['merchantTradeNo'], $now)) {
                continue;
            }
            $handled++;

            try {
                $sent = $this->send($kind, ['amount' => $payer['amount']] + $row, $payer['clientId']);
            } catch (\Throwable) {
                $sent = false;
            }

            $this->log($row, $sent
                ? '取號逾期通知：帳單 #' . $row['invoiceId'] . ' 已寄送通知信'
                : '取號逾期通知：帳單 #' . $row['invoiceId'] . ' 通知信未寄出');

            if (!$sent) {
                $this->alerts?->raise(
                    Alerts::MAIL_FAILED,
                    $row['merchantTradeNo'] . ':expired',
                    '取號逾期通知信未能寄出。',
                    Alerts::tradeFacts($row['invoiceId'], $row['merchantTradeNo'], '', $row['amount']),
                    $now
                );
            }
        }

        if (!$stopped && count($rows) < self::BATCH) {
            $after = $until;
            $afterNo = '';
        }
        $this->state->put($name, $afterNo === '' ? (string) $after : $after . '|' . $afterNo, $now);

        return $handled;
    }

    /**
     * 帳單仍未付款，且這筆交易為該帳單最晚到達通知時間的繳費資訊時，回傳客戶編號與列於信件的金額。
     *
     * 通知時間為繳費期限加上該種類的等待時間。無卡分期的申請不是繳費資訊，不列入比較。
     *
     * @param array{merchantTradeNo: string, invoiceId: int, amount: int, expireAt: int} $row
     *
     * @return array{clientId: int, amount: int}|null amount 為 0 表示帳單的未付金額已與取號時不同，信件不列金額
     */
    private function payer(array $row, PaymentMethod $kind): ?array
    {
        $invoice = $this->store->invoice($row['invoiceId']);
        if ($invoice === null || strtolower($invoice['status']) !== 'unpaid') {
            return null;
        }

        $due = $row['expireAt'] + self::graceOf($kind);
        foreach ($this->store->pendingInfo($row['invoiceId']) as $other) {
            if ($other['merchantTradeNo'] === $row['merchantTradeNo']) {
                continue;
            }

            try {
                $otherKind = PaymentMethod::fromModule($other['gateway'])->infoKind($other['paymentType']);
            } catch (\Throwable) {
                $otherKind = null;
            }
            if ($otherKind === null || !$otherKind->hasPaymentInfo()) {
                continue;
            }

            $otherDue = $other['expireAt'] + self::graceOf($otherKind);
            if ($otherDue > $due || ($otherDue === $due && strcmp($other['merchantTradeNo'], $row['merchantTradeNo']) > 0)) {
                return null;
            }
        }

        $amount = 0;
        if ($invoice['currency'] === 'TWD') {
            $amounts = $this->store->invoiceAmounts($row['invoiceId']);
            $balance = $amounts === null ? null : Checkout::amount($amounts['balance'], $this->settings->decimalMode);
            if ($balance !== null && $balance['amount'] === $row['amount']) {
                $amount = $row['amount'];
            }
        }

        return ['clientId' => $invoice['clientId'], 'amount' => $amount];
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, amount: int, paymentType: string, expireAt: int} $row
     */
    private function send(PaymentMethod $kind, array $row, int $clientId): bool
    {
        $mail = PaymentInfo::expiredMailFor(
            $this->settings,
            $this->store,
            $kind,
            $row['invoiceId'],
            $row['amount'],
            $row['expireAt'],
            $clientId
        );

        return $mail !== null && $this->mailer->sendInvoiceMail($row['invoiceId'], $mail['subject'], $mail['html']);
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int} $row
     */
    private function log(array $row, string $status): void
    {
        try {
            $this->ledger->log(
                ['MerchantTradeNo' => $row['merchantTradeNo'], 'InvoiceID' => (string) $row['invoiceId']],
                $status
            );
        } catch (\Throwable) {
            // 紀錄寫入失敗不影響通知
        }
    }
}
