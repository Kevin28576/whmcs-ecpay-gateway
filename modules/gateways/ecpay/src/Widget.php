<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台首頁的摘要：當日入帳、未繳與待確認的交易、最後收到通知的時間，以及電子發票的待辦筆數。
 *
 * @see https://developers.whmcs.com/addon-modules/admin-dashboard-widgets/
 */
final class Widget
{
    private const OVERVIEW_LINK = 'addonmodules.php?module=ecpay_overview';
    private const PAID_COLOR = '#5cb85c';
    private const OPEN_COLOR = '#f0ad4e';
    private const WARN_COLOR = '#d9534f';
    private const IDLE_COLOR = '#aaa';
    private const RULE_COLOR = '#ddd';

    /**
     * @param (\Closure(int): ?array{stats: array{queued: int, failed: int, issued: int, issuedAmount: int, void: int, attention: int}, tracks: ?string, testMode: bool})|null $invoices
     *        依統計起點取得電子發票的統計；未設定電子發票模組時回傳 null
     */
    public function __construct(
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly ?\Closure $invoices = null,
    ) {
    }

    public static function fromWhmcs(): self
    {
        return new self(TradeStore::fromWhmcs(), StateStore::fromWhmcs(), Overview::invoiceSummary(...));
    }

    /**
     * 摘要的資料。內容僅含純量與陣列，可由 WHMCS 快取。
     *
     * @param int|null $since 入帳與發票開立的統計起點；未指定時為臺灣時間當日零時
     *
     * @return array<string, mixed>
     */
    public function data(int $now, ?int $since = null): array
    {
        $since ??= (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->setTime(0, 0)
            ->getTimestamp();

        $total = ['paidCount' => 0, 'paidAmount' => 0, 'openCount' => 0, 'openAmount' => 0, 'refundCount' => 0];
        $rows = $this->store->summary($since, $now);
        foreach ($rows ?? [] as $row) {
            foreach ($total as $key => $value) {
                $total[$key] = $value + $row[$key];
            }
        }

        $notified = $this->state->recent(Callback::STATE_PREFIX, 1);
        $summary = $this->invoices === null ? null : ($this->invoices)($since);

        return $total + [
            'ready' => $rows !== null,
            'notifiedAt' => $notified === [] ? 0 : $notified[0]['updatedAt'],
            'cronAt' => Heartbeat::lastRun($this->state) ?? 0,
            'alerts' => $this->state->countSince(Alerts::STATE_PREFIX, $now - 86400),
            'differences' => $this->state->countSince(StatementCheck::STATE_PREFIX, $now - 86400),
            'invoice' => $summary === null ? null : [
                'issued' => $summary['stats']['issued'],
                'queued' => $summary['stats']['queued'],
                'failed' => $summary['stats']['failed'],
                'attention' => $summary['stats']['attention'],
                'testMode' => $summary['testMode'],
            ],
            'at' => $now,
        ];
    }

    /**
     * @param array<mixed> $data data() 的回傳值
     */
    public static function html(array $data): string
    {
        return AdminText::with(AdminText::forAddon(Digest::MODULE), static fn (): string => self::summary($data));
    }

    /** 無法讀取資料時的內容。 */
    public static function unavailable(): string
    {
        return '<div class="widget-content-padded">' . AdminText::with(
            AdminText::forAddon(Digest::MODULE),
            static fn (): string => AdminText::t('無法讀取資料，請查看 WHMCS 的 Activity Log。')
        ) . '</div>';
    }

    /**
     * @param array<mixed> $data
     */
    private static function summary(array $data): string
    {
        if (($data['ready'] ?? false) !== true && !is_array($data['invoice'] ?? null)) {
            return '<div class="widget-content-padded">' . AdminText::t('尚無交易紀錄。') . '</div>';
        }

        $html = '<div class="widget-content-padded"><div style="display:flex;flex-wrap:wrap;gap:6px 12px">'
            . self::figure('paid', self::PAID_COLOR, AdminText::t('今日已入帳'), self::count($data, 'paidAmount'), self::count($data, 'paidCount'))
            . self::figure('open', self::OPEN_COLOR, AdminText::t('已取號未繳'), self::count($data, 'openAmount'), self::count($data, 'openCount'))
            . '</div><div style="display:flex;gap:10px;margin-top:14px;text-align:center">'
            . self::tile('refunds', self::count($data, 'refundCount'), AdminText::t('退款待確認'), self::int($data, 'refundCount'), true)
            . self::tile('alerts', self::count($data, 'alerts'), AdminText::t('異常事件'), self::int($data, 'alerts'), true, AdminText::t('近 24 小時的異常事件'))
            . self::tile('differences', self::count($data, 'differences'), AdminText::t('對帳差異'), self::int($data, 'differences'), true, AdminText::t('近 24 小時的對帳差異'))
            . '</div>';

        $invoice = $data['invoice'] ?? null;
        if (is_array($invoice)) {
            $link = 'addonmodules.php?module=' . Invoice\Config::MODULE . '&amp;filter=';
            $cell = static fn (string $key, string $filter): string => self::int($invoice, $key) > 0
                ? '<a href="' . $link . $filter . '" style="color:inherit">' . self::count($invoice, $key) . '</a>'
                : '0';

            $html .= '<div class="small text-muted" style="margin-top:14px">' . Checkout::e(AdminText::t('電子發票')
                . (($invoice['testMode'] ?? false) === true ? AdminText::t('（測試模式）') : '')) . '</div>'
                . '<div style="display:flex;gap:10px;margin-top:6px;text-align:center">'
                . self::tile('issued', self::count($invoice, 'issued'), AdminText::t('今日開立'), self::int($invoice, 'issued'), false)
                . self::tile('queued', $cell('queued', Invoice\Store::QUEUED), AdminText::t('待開立'), self::int($invoice, 'queued'), false)
                . self::tile('failed', $cell('failed', Invoice\Store::FAILED), AdminText::t('開立失敗'), self::int($invoice, 'failed'), true)
                . self::tile('attention', $cell('attention', Invoice\Store::ATTENTION), AdminText::t('待處理'), self::int($invoice, 'attention'), true)
                . '</div>';
        }

        $stale = self::int($data, 'cronAt') > 0 && self::int($data, 'at') - self::int($data, 'cronAt') > Heartbeat::STALE_SECONDS;

        return $html . '<div class="small" style="display:flex;gap:12px;margin-top:14px;padding-top:10px;border-top:1px solid #eee">'
            . self::moment('notified', AdminText::t('最後收到通知'), self::int($data, 'notifiedAt') > 0 ? self::time(self::int($data, 'notifiedAt')) : AdminText::t('尚未收到'), false)
            . self::moment('cron', AdminText::t('排程最後執行'), self::int($data, 'cronAt') > 0 ? self::time(self::int($data, 'cronAt')) : AdminText::t('尚無紀錄'), $stale)
            . '</div><div style="margin-top:10px">'
            . '<a class="btn btn-default btn-sm" href="' . self::OVERVIEW_LINK . '">' . AdminText::t('開啟總覽') . '</a>'
            . ' <span class="text-muted small">' . AdminText::t('時間為臺灣時間，%s 更新。', self::time(self::int($data, 'at'))) . '</span></div></div>';
    }

    /** 金額與筆數。兩欄無法並排時改為上下排列。 */
    private static function figure(string $key, string $color, string $label, string $amount, string $count): string
    {
        return '<div data-key="' . $key . '" style="flex:1 1 40%">'
            . '<div style="font-size:2em;line-height:1.2;white-space:nowrap;color:' . $color . '">NT$' . $amount . '</div>'
            . '<div class="small text-muted">' . Checkout::e($label . ' · ' . AdminText::t('%s 筆', $count)) . '</div></div>';
    }

    /**
     * 單一計數。
     *
     * @param string $value  已跳脫的內容
     * @param bool   $alarm  數量大於 0 時是否以警示樣式顯示
     * @param string $title  滑鼠停留時顯示的說明
     */
    private static function tile(string $key, string $value, string $label, int $number, bool $alarm, string $title = ''): string
    {
        $warn = $alarm && $number > 0;
        $style = 'font-size:1.6em;line-height:1.2;' . ($warn ? 'font-weight:bold' : ($number > 0 ? '' : 'color:' . self::IDLE_COLOR));

        return '<div data-key="' . $key . '"' . ($title === '' ? '' : ' title="' . Checkout::e($title) . '"')
            . ' style="flex:1;min-width:0;padding-top:6px;border-top:2px solid ' . ($warn ? self::WARN_COLOR : self::RULE_COLOR) . '">'
            . '<div' . ($warn ? ' class="text-danger"' : '') . ' style="' . $style . '">' . $value . '</div>'
            . '<div class="small text-muted">' . Checkout::e($label) . '</div></div>';
    }

    /** 時間。 */
    private static function moment(string $key, string $label, string $value, bool $warn): string
    {
        return '<div data-key="' . $key . '" style="flex:1;min-width:0"><div class="text-muted">' . Checkout::e($label) . '</div>'
            . '<div' . ($warn ? ' class="text-danger"' : '') . '>' . Checkout::e($value) . '</div></div>';
    }

    /**
     * @param array<mixed> $data
     */
    private static function int(array $data, string $key): int
    {
        return is_int($data[$key] ?? null) ? $data[$key] : 0;
    }

    /**
     * @param array<mixed> $data
     */
    private static function count(array $data, string $key): string
    {
        return number_format(self::int($data, $key));
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
