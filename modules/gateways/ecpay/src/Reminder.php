<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 繳費期限提醒：已取號、尚未繳費的帳單，於期限前寄送一封提醒信。由 WHMCS 排程執行。
 *
 * 僅提醒帳單頁目前顯示的那一筆繳費資訊；帳單已付款、金額已變動或已重新取號的交易不提醒。
 */
final class Reminder
{
    /** 每次排程寄出的提醒數量上限。 */
    public const MAX_PER_RUN = 20;

    /** 每次排程的執行時間上限（秒）。 */
    private const TIME_BUDGET = 15;

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly Ledger $ledger,
        private readonly Mailer $mailer,
        private readonly ?Alerts $alerts = null,
    ) {
    }

    /**
     * 排程進入點：逐一處理已啟用且設定提醒時數的付款方式。
     */
    public static function runAll(int $now): void
    {
        $store = TradeStore::fromWhmcs();
        $active = $store->activeGateways();
        $deadline = microtime(true) + self::TIME_BUDGET;
        $budget = self::MAX_PER_RUN;

        foreach (PaymentMethod::cases() as $method) {
            if ($budget < 1 || microtime(true) >= $deadline) {
                break;
            }
            if (!$method->hasPaymentInfo() && $method !== PaymentMethod::All) {
                continue;
            }

            $module = $method->module();
            if ($active !== null && !in_array($module, $active, true)) {
                continue;
            }

            try {
                $params = getGatewayVariables($module);
                if (!is_array($params) || empty($params['type'])) {
                    continue;
                }

                $settings = Settings::fromParams($method, $params);
                if ($settings->remindHours < 1) {
                    continue;
                }

                $budget -= (new self(
                    $settings,
                    $store,
                    new WhmcsLedger($module, (string) ($params['name'] ?? $module)),
                    new WhmcsMailer(),
                    Alerts::forSettings($settings)
                ))->run($now, $budget, $deadline);
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay reminder (' . $module . '): ' . get_class($e));
                }
            }
        }
    }

    /**
     * @return int 這次處理了幾筆交易
     */
    public function run(int $now, int $limit, float $deadline = INF): int
    {
        if ($limit < 1
            || $this->settings->remindHours < 1
            || !$this->settings->isConfigured()
            || !$this->settings->canRecord()
        ) {
            return 0;
        }

        $method = $this->settings->method;
        $window = $this->settings->remindHours * 3600;
        $handled = 0;

        $due = $this->store->dueReminders(
            $method->module(),
            $this->settings->merchantId,
            $now,
            $now + $window,
            2 * $window,
            $limit
        );

        foreach ($due as $row) {
            if (microtime(true) >= $deadline) {
                break;
            }
            if (!$this->store->claimReminder($row['merchantTradeNo'], $now)) {
                continue;
            }
            $handled++;

            $kind = $method->infoKind($row['paymentType']);
            if ($kind === null || !$kind->hasPaymentInfo()) {
                continue;
            }

            try {
                $clientId = self::payer($this->settings, $this->store, $row, $now);
                if ($clientId === null) {
                    continue;
                }
                $sent = $this->send($kind, $row, $clientId);
            } catch (\Throwable) {
                $sent = false;
            }

            $this->log($row, $sent
                ? '繳費提醒：帳單 #' . $row['invoiceId'] . ' 已寄送提醒信'
                : '繳費提醒：帳單 #' . $row['invoiceId'] . ' 提醒信未寄出');

            if (!$sent) {
                $this->alerts?->raise(
                    Alerts::MAIL_FAILED,
                    $row['merchantTradeNo'] . ':remind',
                    '繳費期限提醒信未能寄出。',
                    Alerts::tradeFacts($row['invoiceId'], $row['merchantTradeNo'], '', $row['amount']),
                    $now
                );
            }
        }

        return $handled;
    }

    /**
     * 帳單仍未付款，且這筆交易為帳單頁目前顯示的繳費資訊時，回傳客戶編號。
     *
     * @param array{merchantTradeNo: string, invoiceId: int} $row
     */
    public static function payer(Settings $settings, TradeStore $store, array $row, int $now): ?int
    {
        $invoice = $store->invoice($row['invoiceId']);
        if ($invoice === null || strtolower($invoice['status']) !== 'unpaid') {
            return null;
        }

        $amounts = $store->invoiceAmounts($row['invoiceId']);
        if ($amounts === null) {
            return null;
        }

        if ($invoice['currency'] === 'TWD') {
            $amount = Checkout::amount($amounts['balance'], $settings->decimalMode);
            $twd = $amount === null ? null : $amount['amount'];
            $base = '';
        } else {
            // 外幣帳單：以帳單幣別的餘額比對換算收款的交易。
            $converted = BaseAmount::of($invoice['currency'], $amounts['balance']);
            $twd = null;
            $base = $converted === null ? '' : $converted->field();
        }
        if ($twd === null && $base === '') {
            return null;
        }

        $active = $store->findActiveInfo(
            $row['invoiceId'],
            $settings->method->module(),
            $settings->merchantId,
            $twd,
            $now,
            $base
        );

        return $active !== null && $active['merchantTradeNo'] === $row['merchantTradeNo']
            ? $invoice['clientId']
            : null;
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, amount: int, paymentType: string, info: array<string, string>, expireAt: int} $row
     */
    private function send(PaymentMethod $kind, array $row, int $clientId): bool
    {
        $mail = PaymentInfo::mailFor(
            $this->settings,
            $this->store,
            $kind,
            $row['info'],
            $row['invoiceId'],
            $row['amount'],
            $row['expireAt'],
            $clientId,
            true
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
            // 紀錄寫入失敗不影響提醒
        }
    }
}
