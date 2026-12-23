<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminNotifier;
use WhmcsEcpay\AdminText;
use WhmcsEcpay\Checkout;
use WhmcsEcpay\Webhook;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 帳單退款後，依尚未折讓的退款金額作廢發票或開立折讓。
 *
 * 僅處理有退款交易的帳單。同一個退款金額僅處理一次；
 * 請求確定未送達綠界時，於排程下次執行時再試。
 *
 * @see https://developers.ecpay.com.tw/7906/
 * @see https://developers.ecpay.com.tw/7901/
 * @see https://developers.ecpay.com.tw/15391/
 */
final class RefundHandler
{
    public const REASON = '帳單退款';

    /** 作廢期限：開立當期的次期第 12 日為止。 */
    private const VOID_DEADLINE_DAY = 13;

    public function __construct(
        private readonly Store $store,
        private readonly WhmcsData $data,
        private readonly Issuer $issuer,
        private readonly Followup $followup,
        private readonly Config $config,
        private readonly ?AdminNotifier $notifier = null,
        private readonly ?\Closure $webhook = null,
    ) {
    }

    /**
     * @return int 已處理的筆數
     */
    public function run(int $now, int $limit): int
    {
        if ($this->config->refundAction === '' || !$this->config->isConfigured()) {
            return 0;
        }

        $handled = 0;
        foreach ($this->store->refundCandidates($this->config->merchantId, $limit) as $record) {
            try {
                $handled += $this->handle($record, $now) ? 1 : 0;
            } catch (\Throwable $e) {
                self::log('帳單 #' . $record['invoiceId'] . ' 的退款處理發生錯誤（' . get_class($e) . '）');
            }
        }

        return $handled;
    }

    /**
     * 發票是否仍在可作廢的期限內。
     *
     * 發票每兩個月為一期；次期第 13 日起不可作廢前一期的發票。
     *
     * @param string $invoiceDate 發票開立時間（臺灣時間，Y-m-d H:i:s）
     */
    public static function voidable(string $invoiceDate, int $now): bool
    {
        if (preg_match('/\A([0-9]{4})-([0-9]{2})-[0-9]{2}/', $invoiceDate, $match) !== 1) {
            return false;
        }

        $year = (int) $match[1];
        $next = intdiv((int) $match[2] - 1, 2) * 2 + 3;
        if ($next > 12) {
            $next = 1;
            $year++;
        }

        $deadline = new \DateTimeImmutable(
            sprintf('%04d-%02d-%02d 00:00:00', $year, $next, self::VOID_DEADLINE_DAY),
            new \DateTimeZone('Asia/Taipei')
        );

        return $now < $deadline->getTimestamp();
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return bool 是否已處理完畢（成功或不再重試）
     */
    private function handle(array $record, int $now): bool
    {
        $refunded = Store::refundedTwd($record, $this->data->refunded([$record['invoiceId']])[$record['invoiceId']] ?? 0.0);
        $covered = $this->store->allowanceTotal($record['id']);
        $pending = min($refunded, $record['amount']) - $covered;
        if ($pending < 1) {
            $this->store->markRefundChecked($record['id'], $refunded, '', $now);

            return true;
        }

        $full = $covered === 0 && $refunded >= $record['amount'];
        $refusal = '';

        if ($this->config->refundAction === Config::REFUND_VOID && $full && self::voidable($record['invoiceDate'], $now)) {
            $result = $this->issuer->void($record['id'], self::REASON, $now);
            if ($result['ok']) {
                $this->store->markRefundChecked($record['id'], $refunded, '', $now);
                self::log('帳單 #' . $record['invoiceId'] . ' 已退款，發票 ' . $record['invoiceNo'] . ' 已自動作廢');

                return true;
            }
            if ($result['retry'] ?? false) {
                return false;
            }
            if ($result['unknown'] ?? false) {
                return $this->giveUp($record, $refunded, $result['message'], $now);
            }

            // 綠界不受理作廢時改為折讓。
            $refusal = AdminText::zh('作廢未成功（%s）。', (string) preg_replace('/。\z/u', '', $result['message']));
        }

        $done = 0;
        foreach ($this->parts($record, $pending) as $part => $amount) {
            if (is_string($amount)) {
                return $this->giveUp($record, $refunded, $refusal . $amount, $now);
            }

            $result = $this->config->refundOnline
                ? $this->followup->onlineAllowance($record['id'], $amount, self::REASON, '', $now, (string) $part)
                : $this->issuer->allowance($record['id'], $amount, self::REASON, '', $now, (string) $part);

            if (!$result['ok']) {
                // 已有一部分折讓成立時不再重試，由管理員確認其餘金額。
                if (($result['retry'] ?? false) && $done === 0) {
                    return false;
                }

                return $this->giveUp($record, $refunded, $refusal . $result['message'], $now);
            }
            $done += $amount;
        }

        $this->store->markRefundChecked(
            $record['id'],
            $refunded,
            $refusal . ($this->config->refundOnline
                ? AdminText::zh('已依退款金額送出線上折讓 NT$ %s。', number_format($done))
                : AdminText::zh('已依退款金額開立折讓 NT$ %s。', number_format($done))),
            $now
        );
        self::log('帳單 #' . $record['invoiceId'] . ' 已退款，發票 ' . $record['invoiceNo'] . ' 已自動折讓 NT$ ' . $done);

        return true;
    }

    /**
     * 各課稅別應折讓的金額。
     *
     * 混合稅率的發票僅於退款金額等於全部可折讓餘額時，依各課稅別的餘額折讓；
     * 部分退款無法判定課稅別。
     *
     * @param array<string, mixed> $record
     *
     * @return array<string, int|string> 以課稅別為鍵；無法判定時值為原因
     */
    private function parts(array $record, int $pending): array
    {
        if (!Draft::isMixed($record['taxType'])) {
            return ['' => $pending];
        }

        $refusal = AdminText::zh('混合稅率發票的部分退款無法判定折讓的課稅別，請手動開立折讓。');
        if ($record['taxType'] === Draft::MIXED_UNKNOWN) {
            return ['' => $refusal];
        }

        $parts = [];
        foreach ([Config::TAX_TAXABLE, $record['taxType'][1]] as $part) {
            $scope = $this->issuer->allowanceScope($record, $part);
            if (is_string($scope)) {
                return ['' => $scope];
            }
            if ($scope['remaining'] > 0) {
                $parts[$part] = $scope['remaining'];
            }
        }

        return array_sum($parts) === $pending ? $parts : ['' => $refusal];
    }

    /**
     * @param array<string, mixed> $record
     */
    private function giveUp(array $record, int $refunded, string $reason, int $now): bool
    {
        $this->store->markRefundChecked($record['id'], $refunded, AdminText::zh('退款後自動處理未完成：%s', $reason), $now);
        self::log('帳單 #' . $record['invoiceId'] . ' 已退款，發票 ' . $record['invoiceNo'] . ' 未能自動處理：' . $reason);

        $subject = '綠界電子發票：退款後未能自動處理（帳單 #' . $record['invoiceId'] . '）';
        $html = '<p>帳單 #' . $record['invoiceId'] . ' 已退款，發票 ' . Checkout::e($record['invoiceNo']) . ' 未能自動作廢或折讓。</p>'
            . '<p>原因：' . Checkout::e($reason) . '</p>'
            . '<p>請至 WHMCS 後台「Addons → 綠界 ECPay 電子發票」的「待處理」確認。</p>';

        if ($this->config->notifyRefund && $this->notifier !== null) {
            try {
                $this->notifier->notify($subject, $html);
            } catch (\Throwable $e) {
                self::log('退款處理的通知未能寄出（' . get_class($e) . '）');
            }
        }
        Webhook::push($this->webhook, Webhook::INVOICE, $subject, $html, $now);

        return true;
    }

    private static function log(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('ECPay 電子發票：' . $message);
        }
    }
}
