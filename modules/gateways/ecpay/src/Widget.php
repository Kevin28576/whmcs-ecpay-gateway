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

        $rows = [
            [AdminText::t('今日已入帳'), AdminText::t('%1$s 筆／NT$ %2$s', self::count($data, 'paidCount'), self::count($data, 'paidAmount')), false],
            [AdminText::t('已取號未繳'), AdminText::t('%1$s 筆／NT$ %2$s', self::count($data, 'openCount'), self::count($data, 'openAmount')), false],
            [AdminText::t('退款待確認'), AdminText::t('%s 筆', self::count($data, 'refundCount')), self::int($data, 'refundCount') > 0],
            [AdminText::t('最後收到通知'), self::int($data, 'notifiedAt') > 0 ? self::time(self::int($data, 'notifiedAt')) : AdminText::t('尚未收到'), false],
            [
                AdminText::t('排程最後執行'),
                self::int($data, 'cronAt') > 0 ? self::time(self::int($data, 'cronAt')) : AdminText::t('尚無紀錄'),
                self::int($data, 'cronAt') > 0 && self::int($data, 'at') - self::int($data, 'cronAt') > Heartbeat::STALE_SECONDS,
            ],
            [AdminText::t('近 24 小時的異常事件'), AdminText::t('%s 則', self::count($data, 'alerts')), self::int($data, 'alerts') > 0],
            [AdminText::t('近 24 小時的對帳差異'), AdminText::t('%s 筆', self::count($data, 'differences')), self::int($data, 'differences') > 0],
        ];

        $invoice = $data['invoice'] ?? null;
        if (is_array($invoice)) {
            $link = 'addonmodules.php?module=' . Invoice\Config::MODULE . '&amp;filter=';
            $cell = static fn (string $key, string $filter): string => self::int($invoice, $key) > 0
                ? '<a href="' . $link . $filter . '">' . self::count($invoice, $key) . '</a>'
                : '0';

            $rows[] = [
                AdminText::t('今日開立的發票') . (($invoice['testMode'] ?? false) === true ? AdminText::t('（測試模式）') : ''),
                AdminText::t('%s 張', self::count($invoice, 'issued')),
                false,
            ];
            $rows[] = [
                AdminText::t('發票待開立／開立失敗／待處理'),
                implode(AdminText::t('／'), [$cell('queued', Invoice\Store::QUEUED), $cell('failed', Invoice\Store::FAILED), $cell('attention', Invoice\Store::ATTENTION)]),
                self::int($invoice, 'failed') > 0 || self::int($invoice, 'attention') > 0,
            ];
        }

        $html = '<div class="widget-content-padded"><table class="table table-condensed" style="margin-bottom:8px"><tbody>';
        foreach ($rows as [$label, $value, $warn]) {
            $html .= '<tr><td>' . Checkout::e($label) . '</td><td style="text-align:right"' . ($warn ? ' class="text-danger"' : '') . '>'
                . $value . '</td></tr>';
        }

        return $html . '</tbody></table>'
            . '<a class="btn btn-default btn-sm" href="' . self::OVERVIEW_LINK . '">' . AdminText::t('開啟總覽') . '</a>'
            . ' <span class="text-muted small">' . AdminText::t('時間為臺灣時間，%s 更新。', self::time(self::int($data, 'at'))) . '</span></div>';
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
