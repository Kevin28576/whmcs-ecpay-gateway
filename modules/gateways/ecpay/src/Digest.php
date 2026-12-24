<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 寄給管理員的每日摘要：近 24 小時的入帳、異常事件、對帳差異與電子發票的待辦筆數。
 *
 * 每日於指定的時刻（臺灣時間）之後寄送一封，並可另傳送至 Webhook；寄送失敗時當日不再重試。
 */
final class Digest
{
    public const MODULE = 'ecpay_overview';

    public const OFF = '';
    public const DAILY = 'daily';
    public const ATTENTION = 'attention';

    /** 設定頁的選項，依序對應 OFF、DAILY、ATTENTION。 */
    public const OPTIONS = '不寄送,每日寄送,僅於有待處理事項時寄送';

    public const DEFAULT_HOUR = 8;

    public const STATE_PREFIX = 'digest:';

    private const PERIOD = 86400;
    private const MAX_LISTED = 10;

    public function __construct(
        private readonly Widget $summary,
        private readonly StateStore $state,
        private readonly AdminNotifier $notifier,
        private readonly ?Webhook $webhook = null,
    ) {
    }

    /**
     * 總覽 addon 模組儲存的設定值。模組未啟用時為空陣列。
     *
     * @return array<string, string>
     */
    public static function values(): array
    {
        $rows = \WHMCS\Database\Capsule::connection()->getPdo()->prepare(
            'SELECT setting, value FROM tbladdonmodules WHERE module = ?'
        );
        $rows->execute([self::MODULE]);

        $values = [];
        foreach ($rows->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $values[(string) $row['setting']] = (string) $row['value'];
        }

        return $values;
    }

    /** 由 addon 模組的設定決定是否寄送。 */
    public static function runFromWhmcs(int $now): bool
    {
        $values = self::values();

        $mode = self::mode($values['Digest'] ?? null);
        $webhookMode = self::mode($values['WebhookDigest'] ?? null);
        $state = StateStore::fromWhmcs();
        $webhook = $webhookMode === self::OFF ? null : Webhook::fromValues($values, null, $state);
        if ($mode === self::OFF && $webhook === null) {
            return false;
        }

        return (new self(Widget::fromWhmcs(), $state, new WhmcsAdminNotifier(), $webhook))
            ->run($mode, self::hour($values['DigestHour'] ?? null), $now, $webhookMode);
    }

    /** 設定值對應的寄送方式。設定值可為任一後台語言的選項文字。 */
    public static function mode(mixed $option): string
    {
        return match (AdminText::optionIndex(self::OPTIONS, $option)) {
            1 => self::DAILY,
            2 => self::ATTENTION,
            default => self::OFF,
        };
    }

    /** 寄送的時刻（0 至 23）；未填寫或格式不符時為預設值。 */
    public static function hour(mixed $value): int
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/\A(?:[0-9]|1[0-9]|2[0-3])\z/', $value) === 1 ? (int) $value : self::DEFAULT_HOUR;
    }

    /**
     * @param string $mode        通知信的寄送方式
     * @param string $webhookMode Webhook 的傳送方式；未設定 Webhook 時不傳送
     *
     * @return bool 是否已寄出或傳送
     */
    public function run(string $mode, int $hour, int $now, string $webhookMode = self::OFF): bool
    {
        $modes = [self::DAILY, self::ATTENTION];
        $mail = in_array($mode, $modes, true);
        $push = $this->webhook !== null && in_array($webhookMode, $modes, true);
        if (!$mail && !$push) {
            return false;
        }

        $local = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'));
        if ((int) $local->format('G') < $hour) {
            return false;
        }
        if (!$this->state->claim(self::STATE_PREFIX . $local->format('Ymd'), $now)) {
            return false;
        }
        $this->state->prune(self::STATE_PREFIX, $now - 7 * self::PERIOD);

        $since = $now - self::PERIOD;
        $data = $this->summary->data($now, $since);
        $events = $this->recent(Alerts::STATE_PREFIX, $since);
        $differences = $this->recent(StatementCheck::STATE_PREFIX, $since);

        $attention = self::needsAttention($data);
        $mail = $mail && ($mode === self::DAILY || $attention);
        $push = $push && ($webhookMode === self::DAILY || $attention);
        if (!$mail && !$push) {
            return false;
        }

        $subject = '綠界 ECPay：每日摘要（' . $local->format('Y/m/d') . '）' . ($attention ? '，有待處理事項' : '');
        $body = self::html($data, $events, $differences, $local->format('Y/m/d H:i'))
            . '<p>詳細內容請至 WHMCS 後台「Addons → 綠界 ECPay 總覽」查看。';

        $sent = false;
        if ($mail) {
            try {
                $sent = $this->notifier->notify($subject, $body . '此信可於 Addon Modules 的「綠界 ECPay 總覽」設定關閉。</p>');
            } catch (\Throwable $e) {
                $sent = false;
            }
            if (!$sent && function_exists('logActivity')) {
                logActivity('ECPay 總覽：每日摘要未能寄出，今日不再重試');
            }
        }

        $pushed = false;
        if ($push && $this->webhook !== null) {
            $pushed = $this->webhook->deliver($subject, $body . '</p>', Webhook::DIGEST, $now);
            if (!$pushed && function_exists('logActivity')) {
                logActivity('ECPay 總覽：每日摘要未能傳送至 Webhook，今日不再重試');
            }
        }

        return $sent || $pushed;
    }

    /**
     * 是否有需人工處理的項目：退款待確認、異常事件、對帳差異、發票開立失敗或待處理。
     *
     * @param array<string, mixed> $data Widget::data() 的回傳值
     */
    public static function needsAttention(array $data): bool
    {
        $invoice = is_array($data['invoice'] ?? null) ? $data['invoice'] : [];

        return ($data['refundCount'] ?? 0) > 0
            || ($data['alerts'] ?? 0) > 0
            || ($data['differences'] ?? 0) > 0
            || ($invoice['failed'] ?? 0) > 0
            || ($invoice['attention'] ?? 0) > 0;
    }

    /**
     * @return list<array{name: string, value: string, updatedAt: int}>
     */
    private function recent(string $prefix, int $since): array
    {
        $records = [];
        foreach ($this->state->recent($prefix, 200) as $record) {
            if ($record['updatedAt'] >= $since) {
                $records[] = ['name' => substr($record['name'], strlen($prefix))] + $record;
            }
        }

        return $records;
    }

    /**
     * @param array<string, mixed>                                         $data
     * @param list<array{name: string, value: string, updatedAt: int}>     $events
     * @param list<array{name: string, value: string, updatedAt: int}>     $differences
     */
    private static function html(array $data, array $events, array $differences, string $at): string
    {
        $n = static fn (mixed $value): string => number_format(is_int($value) ? $value : 0);

        $rows = [
            '已入帳' => $n($data['paidCount'] ?? 0) . ' 筆／NT$ ' . $n($data['paidAmount'] ?? 0),
            '已取號未繳（目前）' => $n($data['openCount'] ?? 0) . ' 筆／NT$ ' . $n($data['openAmount'] ?? 0),
            '退款待確認（目前）' => $n($data['refundCount'] ?? 0) . ' 筆',
            '最後收到通知' => ($data['notifiedAt'] ?? 0) > 0 ? self::time((int) $data['notifiedAt']) : '尚未收到',
            '異常事件' => $n(count($events)) . ' 則',
            '對帳差異' => $n(count($differences)) . ' 筆',
        ];

        $invoice = $data['invoice'] ?? null;
        if (is_array($invoice)) {
            $rows['開立的發票' . (($invoice['testMode'] ?? false) === true ? '（測試模式）' : '')] = $n($invoice['issued'] ?? 0) . ' 張';
            $rows['發票待開立／開立失敗／待處理（目前）'] = $n($invoice['queued'] ?? 0) . '／' . $n($invoice['failed'] ?? 0)
                . '／' . $n($invoice['attention'] ?? 0);
        }

        $html = '<p>近 24 小時的綠界交易摘要，截至 ' . $at . '（臺灣時間）。</p>'
            . '<table cellpadding="4" cellspacing="0" border="0">';
        foreach ($rows as $label => $value) {
            $html .= '<tr><td>' . Checkout::e($label) . '</td><td><strong>' . Checkout::e($value) . '</strong></td></tr>';
        }
        $html .= '</table>';

        $html .= self::listing('異常事件', $events, static function (array $record): string {
            [$event, $key] = array_pad(explode(':', $record['name'], 2), 2, '');

            return Alerts::title($event) . '：' . $key
                . (in_array($record['value'], [Alerts::SENT, Alerts::PUSHED], true) ? '（已另行通知）' : '');
        });
        $html .= self::listing('對帳差異', $differences, static function (array $record): string {
            [$kind, $key] = array_pad(explode(':', $record['name'], 2), 2, '');

            return Overview::differenceTitle($kind) . '：' . $key;
        });

        return $html;
    }

    /**
     * @param list<array{name: string, value: string, updatedAt: int}>                    $records
     * @param \Closure(array{name: string, value: string, updatedAt: int}): string        $describe
     */
    private static function listing(string $title, array $records, \Closure $describe): string
    {
        if ($records === []) {
            return '';
        }

        $html = '<p>' . Checkout::e($title) . '：</p><ul>';
        foreach (array_slice($records, 0, self::MAX_LISTED) as $record) {
            $html .= '<li>' . self::time($record['updatedAt']) . ' ' . Checkout::e($describe($record)) . '</li>';
        }
        if (count($records) > self::MAX_LISTED) {
            $html .= '<li>其餘 ' . (count($records) - self::MAX_LISTED) . ' 筆未列出</li>';
        }

        return $html . '</ul>';
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
