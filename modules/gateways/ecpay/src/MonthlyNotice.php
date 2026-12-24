<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 每月傳送上個月的月結報表：寄給管理員，並可另傳送至 Webhook。
 *
 * 於每月 1 日至 SEND_DAYS 日（臺灣時間）、指定的時刻之後第一次執行的排程傳送一次。
 * 該期間排程皆未執行時當月不補送；傳送失敗時不重試。
 */
final class MonthlyNotice
{
    public const MAIL_SETTING = 'MonthlyMail';
    public const WEBHOOK_SETTING = 'WebhookMonthly';

    public const STATE_PREFIX = 'monthly:';
    public const KEEP_SECONDS = 100 * 86400;

    /** 每月可傳送的最後一日。 */
    public const SEND_DAYS = 7;

    public function __construct(
        private readonly MonthlyReport $report,
        private readonly StateStore $state,
        private readonly AdminNotifier $notifier,
        private readonly ?Webhook $webhook = null,
    ) {
    }

    /** 由總覽 addon 模組的設定決定是否傳送。 */
    public static function runFromWhmcs(int $now): bool
    {
        $values = Digest::values();
        $mail = self::enabled($values[self::MAIL_SETTING] ?? null);
        $state = StateStore::fromWhmcs();
        $webhook = self::enabled($values[self::WEBHOOK_SETTING] ?? null) ? Webhook::fromValues($values, null, $state) : null;
        if (!$mail && $webhook === null) {
            return false;
        }

        $hour = Digest::hour($values['DigestHour'] ?? null);
        $month = self::due($hour, $now);
        if ($month === null || $state->get(self::STATE_PREFIX . $month) !== null) {
            return false;
        }

        $store = TradeStore::fromWhmcs();
        $active = $store->activeGateways();
        $settings = static function (string $module) use ($active): ?Settings {
            if (!function_exists('getGatewayVariables')) {
                return null;
            }
            if ($active !== null && !in_array($module, $active, true)) {
                return null;
            }
            $params = getGatewayVariables($module);

            return is_array($params) && !empty($params['type'])
                ? Settings::fromParams(PaymentMethod::fromModule($module), $params)
                : null;
        };

        return (new self(
            new MonthlyReport($store, $state, MonthlyReport::keepMonths($settings)),
            $state,
            new WhmcsAdminNotifier(),
            $webhook
        ))->run($mail, $hour, $now);
    }

    /** 設定值是否為已勾選。 */
    public static function enabled(mixed $value): bool
    {
        return is_string($value) && in_array(strtolower(trim($value)), ['on', 'yes', '1', 'true'], true);
    }

    /**
     * 目前可傳送的報表月份（上個月，格式為 YYYYMM）；不在傳送的期間內時為 null。
     */
    public static function due(int $hour, int $now): ?string
    {
        $local = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'));
        if ((int) $local->format('j') > self::SEND_DAYS || (int) $local->format('G') < $hour) {
            return null;
        }

        return $local->modify('first day of last month')->format('Ym');
    }

    /**
     * @param bool $mail 是否寄給管理員；Webhook 於建構時提供即傳送
     *
     * @return bool 是否已寄出或傳送
     */
    public function run(bool $mail, int $hour, int $now): bool
    {
        if (!$mail && $this->webhook === null) {
            return false;
        }

        $month = self::due($hour, $now);
        if ($month === null || !$this->state->claim(self::STATE_PREFIX . $month, $now)) {
            return false;
        }

        // 內容維持繁體中文。
        [$subject, $body] = AdminText::with(AdminText::ZH, fn (): array => $this->content($now));
        $body .= '<p>各月份的明細與匯出請至 WHMCS 後台「Addons → 綠界 ECPay 總覽」的月結報表分頁。';

        $sent = false;
        if ($mail) {
            try {
                $sent = $this->notifier->notify($subject, $body . '此信可於 Addon Modules 的「綠界 ECPay 總覽」設定關閉。</p>');
            } catch (\Throwable) {
                $sent = false;
            }
            if (!$sent && function_exists('logActivity')) {
                logActivity('ECPay 總覽：月結報表未能寄出，本月不再重試');
            }
        }

        $pushed = false;
        if ($this->webhook !== null) {
            $pushed = $this->webhook->deliver($subject, $body . '</p>', Webhook::MONTHLY, $now);
            if (!$pushed && function_exists('logActivity')) {
                logActivity('ECPay 總覽：月結報表未能傳送至 Webhook，本月不再重試');
            }
        }

        return $sent || $pushed;
    }

    /**
     * @return array{0: string, 1: string} 主旨與內容（HTML）
     */
    private function content(int $now): array
    {
        $data = $this->report->previous($now);
        $n = static fn (int $value): string => number_format($value);

        $html = '<p>' . $data['label'] . ' 的綠界月結報表，月份以臺灣時間劃分。</p>';
        if ($data['rows'] === []) {
            $html .= '<p>該月份沒有入帳與退款。</p>';
        } else {
            $line = static function (array $row) use ($n): string {
                $count = 0;
                $amounts = [];
                foreach ($row['refunds'] as $currency => $refund) {
                    $count += $refund['count'];
                    $amounts[] = MonthlyReport::money((string) $currency, $refund['amount']);
                }

                return '已入帳 ' . $n($row['count']) . ' 筆／NT$ ' . $n($row['amount'])
                    . ($count === 0 ? '' : '；退款 ' . $n($count) . ' 筆／' . implode('、', $amounts));
            };

            $html .= '<table cellpadding="4" cellspacing="0" border="0">';
            foreach ($data['rows'] as $row) {
                $html .= '<tr><td>' . Checkout::e(MonthlyReport::gatewayName($row['gateway'])) . '</td><td><strong>'
                    . Checkout::e($line($row)) . '</strong></td></tr>';
            }
            $html .= '<tr><td>合計</td><td><strong>' . Checkout::e($line($data['total'])) . '</strong></td></tr></table>';
        }

        if ($data['funding'] !== []) {
            $several = count($data['funding']) > 1;
            $html .= '<p>信用卡撥款：</p><ul>';
            foreach ($data['funding'] as $row) {
                $html .= '<li>' . Checkout::e(
                    ($several ? '特店 ' . $row['merchantId'] . '：' : '')
                    . '撥款 ' . $n($row['days']) . ' 日、' . $n($row['rows']) . ' 筆，交易金額 NT$ ' . $n($row['gross'])
                    . '，退款 NT$ ' . $n($row['refunded'])
                    . '，手續費 ' . FundingCheck::money($row['fee'])
                    . '，撥款金額 ' . FundingCheck::money($row['payout'])
                ) . '</li>';
            }
            $html .= '</ul>';
        }

        if ($data['refundsUnavailable']) {
            $html .= '<p>無法讀取 WHMCS 的退款交易，退款未列出。</p>';
        }

        $html .= '<p>已入帳依付款時間計，金額為綠界收取的新臺幣金額，不含綠界公開測試特店的交易；'
            . '退款為 WHMCS 的 Transactions 中 Amount Out 大於 0 的交易，金額為帳單的幣別。</p>';

        return ['綠界 ECPay：月結報表（' . $data['label'] . '）', $html];
    }
}
