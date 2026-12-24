<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 需人工處理的事件發生時通知管理員。
 *
 * 同一筆交易的同一事件僅記錄一次；是否寄信依各事件對應的設定，並限制每小時的寄信數量。
 * 管理員於總覽頁標示為已處理的事件不再計入待處理事項，同一事件仍不重複通知。
 * 總覽 addon 模組設定 Webhook 時，另依其設定傳送至 Discord 或 Slack。
 * 僅由通過檢查碼驗證的通知、綠界 API 的回應或模組內部流程觸發。
 */
final class Alerts
{
    /** 綠界已收款，WHMCS 未入帳 */
    public const UNBOOKED = 'unbooked';
    /** 入帳時發生錯誤 */
    public const BOOK_ERROR = 'book_error';
    /** 退款結果不明 */
    public const REFUND_UNKNOWN = 'refund_unknown';
    /** 寄給客戶的信件未寄出 */
    public const MAIL_FAILED = 'mail_failed';
    /** 每日對帳發現差異 */
    public const STATEMENT_DIFF = 'statement_diff';
    /** 每日對帳無法完成 */
    public const STATEMENT_FAILED = 'statement_failed';
    /** 信用卡撥款對帳發現差異 */
    public const FUNDING_DIFF = 'funding_diff';
    /** 信用卡撥款對帳無法完成 */
    public const FUNDING_FAILED = 'funding_failed';

    /** 每小時寄出的通知數量上限。 */
    public const MAX_PER_HOUR = 20;

    /** 通知紀錄的保留時間（秒）。 */
    public const KEEP_SECONDS = 60 * 86400;

    public const STATE_PREFIX = 'alert:';

    /** 已標示為已處理的事件在狀態紀錄表中的名稱前綴。 */
    public const DONE_PREFIX = 'alert-done:';

    /** 事件代號與識別值合計的長度上限，加上任一前綴皆不超過紀錄名稱的長度。 */
    private const RECORD_MAX = 89;

    /** 已寄出通知信的紀錄值。 */
    public const SENT = 'sent';

    /** 未寄信、已傳送至 Webhook 的紀錄值。 */
    public const PUSHED = 'pushed';

    private const STATEMENT_EVENTS = [
        self::STATEMENT_DIFF, self::STATEMENT_FAILED, self::FUNDING_DIFF, self::FUNDING_FAILED,
    ];

    private const TITLES = [
        self::UNBOOKED => '款項未入帳，需人工確認',
        self::BOOK_ERROR => '入帳失敗',
        self::REFUND_UNKNOWN => '退款結果不明',
        self::MAIL_FAILED => '信件未寄出',
        self::STATEMENT_DIFF => '每日對帳發現差異',
        self::STATEMENT_FAILED => '每日對帳未完成',
        self::FUNDING_DIFF => '撥款對帳發現差異',
        self::FUNDING_FAILED => '撥款對帳未完成',
    ];

    private const ADVICE = [
        self::UNBOOKED => '請至綠界廠商管理後台確認此交易的付款狀態，再於 WHMCS 確認帳單並以人工方式入帳或退款。',
        self::BOOK_ERROR => '模組將於綠界重送通知或下次排程查詢時再次入帳。若持續發生，請檢查 WHMCS 的 Activity Log 與資料庫狀態。',
        self::REFUND_UNKNOWN => '請至綠界廠商管理後台確認此交易是否已退款，確認前請勿重複退款。',
        self::MAIL_FAILED => '請確認 WHMCS 的郵件設定，並視需要另行通知客戶。尚未逾期的繳費資訊仍顯示於帳單頁。',
        self::STATEMENT_DIFF => '請至綠界廠商管理後台與 WHMCS 的交易清單逐筆確認。對帳結果僅供查核，模組不會據以入帳或退款。',
        self::STATEMENT_FAILED => '請確認主機可連線至綠界廠商管理後台，且綠界廠商管理後台的「系統介接設定」已加入主機的對外 IP。',
        self::FUNDING_DIFF => '請至綠界廠商管理後台的信用卡撥款明細與 WHMCS 的交易清單逐筆確認。對帳結果僅供查核，模組不會據以入帳或退款。',
        self::FUNDING_FAILED => '請確認主機可連線至綠界，且綠界廠商管理後台的「系統介接設定」已加入主機的對外 IP。',
    ];

    /** 事件的顯示名稱；不是已知事件時回傳事件代號。 */
    public static function title(string $event): string
    {
        return self::TITLES[$event] ?? $event;
    }

    /**
     * @param (\Closure(): ?Webhook)|null $webhook 取得 Webhook 的設定；未設定時回傳 null
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly StateStore $state,
        private readonly AdminNotifier $notifier,
        private readonly ?\Closure $webhook = null,
    ) {
    }

    public static function forSettings(Settings $settings): self
    {
        return new self($settings, StateStore::fromWhmcs(), new WhmcsAdminNotifier(), Webhook::fromWhmcs(...));
    }

    /**
     * @param string                    $key     區分通知對象的識別值，通常為交易編號
     * @param array<string, string|int> $facts   標題 => 內容
     * @param list<string>              $details 逐項列出的補充內容
     *
     * @return bool 是否已寄出通知信
     */
    public function raise(string $event, string $key, string $message, array $facts, int $now, array $details = []): bool
    {
        if (!isset(self::TITLES[$event])) {
            return false;
        }

        try {
            $name = self::STATE_PREFIX . $event . ':' . $key;
            $done = self::DONE_PREFIX . $event . ':' . $key;
            if ($this->state->get($done) !== null) {
                return false;
            }
            if (!$this->state->claim($name, $now)) {
                return false;
            }
            // 登記的同時被標示為已處理者不通知，僅保留已處理的紀錄。
            if ($this->state->get($done) !== null) {
                $this->state->remove($name);

                return false;
            }
        } catch (\Throwable) {
            return false;
        }

        $invoice = isset($facts['帳單']) ? '（帳單 ' . $facts['帳單'] . '）' : '';
        $subject = '綠界 ECPay：' . self::TITLES[$event] . $invoice;
        $body = $this->html($event, $message, $facts, $details);

        $sent = false;
        try {
            if ($this->mails($event)
                && $this->state->countSince(self::STATE_PREFIX, $now - 3600, self::SENT)
                    + $this->state->countSince(self::DONE_PREFIX, $now - 3600, self::SENT) < self::MAX_PER_HOUR
            ) {
                $sent = $this->notifier->notify(
                    $subject,
                    $body . '<p>完整紀錄請見 WHMCS 後台的「Gateway Log」。同一筆交易的同一事件僅通知一次。'
                        . '此類通知信可於 Payment Gateways 的設定個別關閉。</p>'
                );
                if ($sent) {
                    $this->mark($name, $done, self::SENT, $now);
                }
            }
        } catch (\Throwable) {
            $sent = false;
        }

        $pushed = Webhook::push(
            $this->webhook,
            self::category($event),
            $subject,
            $body . '<p>完整紀錄請見 WHMCS 後台的「Gateway Log」。</p>',
            $now
        );
        if ($pushed && !$sent) {
            try {
                $this->mark($name, $done, self::PUSHED, $now);
            } catch (\Throwable) {
                // 紀錄未能更新時不影響其餘流程
            }
        }

        return $sent;
    }

    /**
     * 將事件標示為已處理。
     *
     * @param string $record 事件代號與識別值，即紀錄名稱去除前綴的部分
     *
     * @return bool 查無該事件時回傳 false
     */
    public static function settle(StateStore $state, string $record): bool
    {
        return self::record($record) && $state->move(self::STATE_PREFIX . $record, self::DONE_PREFIX . $record);
    }

    /** 將已處理的事件還原為未處理。查無該事件時回傳 false。 */
    public static function reopen(StateStore $state, string $record): bool
    {
        return self::record($record) && $state->move(self::DONE_PREFIX . $record, self::STATE_PREFIX . $record);
    }

    /** 記錄通知的結果。事件於通知期間被標示為已處理時，記錄於已處理的紀錄。 */
    private function mark(string $name, string $done, string $value, int $now): void
    {
        $this->state->update($name, $value, $now);
        $this->state->update($done, $value, $now);
    }

    private static function record(string $record): bool
    {
        return strlen($record) <= self::RECORD_MAX
            && preg_match('/\A[0-9A-Za-z_]+:[0-9A-Za-z:._\-]*\z/', $record) === 1;
    }

    /** 事件於 Webhook 設定中所屬的類別。 */
    private static function category(string $event): string
    {
        return match (true) {
            $event === self::MAIL_FAILED => Webhook::MAIL,
            in_array($event, self::STATEMENT_EVENTS, true) => Webhook::STATEMENT,
            default => Webhook::PAYMENT,
        };
    }

    /** 事件對應的通知設定是否啟用。 */
    private function mails(string $event): bool
    {
        return match ($event) {
            self::MAIL_FAILED => $this->settings->mailAlert,
            self::STATEMENT_DIFF, self::STATEMENT_FAILED, self::FUNDING_DIFF, self::FUNDING_FAILED => $this->settings->statementAlert,
            default => $this->settings->adminAlert,
        };
    }

    /**
     * 通知內容中與交易相關的欄位。
     *
     * @return array<string, string>
     */
    public static function tradeFacts(int $invoiceId, string $merchantTradeNo, string $tradeNo = '', ?int $amount = null): array
    {
        $facts = [];
        if ($invoiceId > 0) {
            $facts['帳單'] = '#' . $invoiceId;
        }
        if ($merchantTradeNo !== '') {
            $facts['交易編號'] = $merchantTradeNo;
        }
        if ($tradeNo !== '') {
            $facts['綠界交易編號'] = $tradeNo;
        }
        if ($amount !== null) {
            $facts['金額'] = 'NT$ ' . number_format($amount);
        }

        return $facts;
    }

    /**
     * @param array<string, string|int> $facts
     * @param list<string>              $details
     */
    private function html(string $event, string $message, array $facts, array $details): string
    {
        $e = static fn (string $text): string => htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');

        if (!in_array($event, self::STATEMENT_EVENTS, true)) {
            $facts = ['付款方式' => $this->settings->method->label()] + $facts;
        }
        $facts += ['環境' => $this->settings->testMode ? '測試' : '正式'];

        $html = '<p>' . $e($message) . '</p><table cellpadding="4" cellspacing="0" border="0">';
        foreach ($facts as $label => $value) {
            $html .= '<tr><td>' . $e((string) $label) . '</td><td><strong>' . $e((string) $value) . '</strong></td></tr>';
        }
        $html .= '</table>';

        if ($details !== []) {
            $html .= '<ul>';
            foreach ($details as $line) {
                $html .= '<li>' . $e($line) . '</li>';
            }
            $html .= '</ul>';
        }

        return $html . '<p>' . $e(self::ADVICE[$event]) . '</p>';
    }
}
