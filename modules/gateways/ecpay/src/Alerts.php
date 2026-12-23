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

    /** 每小時寄出的通知數量上限。 */
    public const MAX_PER_HOUR = 20;

    /** 通知紀錄的保留時間（秒）。 */
    public const KEEP_SECONDS = 60 * 86400;

    public const STATE_PREFIX = 'alert:';

    /** 已寄出通知信的紀錄值。 */
    public const SENT = 'sent';

    private const TITLES = [
        self::UNBOOKED => '款項未入帳，需人工確認',
        self::BOOK_ERROR => '入帳失敗',
        self::REFUND_UNKNOWN => '退款結果不明',
        self::MAIL_FAILED => '信件未寄出',
        self::STATEMENT_DIFF => '每日對帳發現差異',
        self::STATEMENT_FAILED => '每日對帳未完成',
    ];

    private const ADVICE = [
        self::UNBOOKED => '請至綠界廠商管理後台確認此交易的付款狀態，再於 WHMCS 確認帳單並以人工方式入帳或退款。',
        self::BOOK_ERROR => '模組將於綠界重送通知或下次排程查詢時再次入帳。若持續發生，請檢查 WHMCS 的 Activity Log 與資料庫狀態。',
        self::REFUND_UNKNOWN => '請至綠界廠商管理後台確認此交易是否已退款，確認前請勿重複退款。',
        self::MAIL_FAILED => '請確認 WHMCS 的郵件設定，並視需要另行通知客戶。繳費資訊仍顯示於帳單頁。',
        self::STATEMENT_DIFF => '請至綠界廠商管理後台與 WHMCS 的交易清單逐筆確認。對帳結果僅供查核，模組不會據以入帳或退款。',
        self::STATEMENT_FAILED => '請確認主機可連線至綠界廠商管理後台，且綠界廠商管理後台的「系統介接設定」已加入主機的對外 IP。',
    ];

    /** 事件的顯示名稱；不是已知事件時回傳事件代號。 */
    public static function title(string $event): string
    {
        return self::TITLES[$event] ?? $event;
    }

    public function __construct(
        private readonly Settings $settings,
        private readonly StateStore $state,
        private readonly AdminNotifier $notifier,
    ) {
    }

    public static function forSettings(Settings $settings): self
    {
        return new self($settings, StateStore::fromWhmcs(), new WhmcsAdminNotifier());
    }

    /**
     * @param string                    $key     區分通知對象的識別值，通常為交易編號
     * @param array<string, string|int> $facts   標題 => 內容
     * @param list<string>              $details 逐項列出的補充內容
     *
     * @return bool 是否已寄出
     */
    public function raise(string $event, string $key, string $message, array $facts, int $now, array $details = []): bool
    {
        if (!isset(self::TITLES[$event])) {
            return false;
        }

        try {
            $name = self::STATE_PREFIX . $event . ':' . $key;
            if (!$this->state->claim($name, $now)) {
                return false;
            }
            if (!$this->mails($event)) {
                return false;
            }
            if ($this->state->countSince(self::STATE_PREFIX, $now - 3600, self::SENT) >= self::MAX_PER_HOUR) {
                return false;
            }

            $invoice = isset($facts['帳單']) ? '（帳單 ' . $facts['帳單'] . '）' : '';

            $sent = $this->notifier->notify(
                '綠界 ECPay：' . self::TITLES[$event] . $invoice,
                $this->html($event, $message, $facts, $details)
            );
            if ($sent) {
                $this->state->put($name, self::SENT, $now);
            }

            return $sent;
        } catch (\Throwable) {
            return false;
        }
    }

    /** 事件對應的通知設定是否啟用。 */
    private function mails(string $event): bool
    {
        return match ($event) {
            self::MAIL_FAILED => $this->settings->mailAlert,
            self::STATEMENT_DIFF, self::STATEMENT_FAILED => $this->settings->statementAlert,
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

        if (!in_array($event, [self::STATEMENT_DIFF, self::STATEMENT_FAILED], true)) {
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

        $html .= '<p>' . $e(self::ADVICE[$event]) . '</p>';
        $html .= '<p>完整紀錄請見 WHMCS 後台的「Gateway Log」。同一筆交易的同一事件僅通知一次。'
            . '此類通知信可於 Payment Gateways 的設定個別關閉。</p>';

        return $html;
    }
}
