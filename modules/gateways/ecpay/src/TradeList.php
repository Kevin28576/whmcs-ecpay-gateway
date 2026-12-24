<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 總覽頁的交易紀錄分頁：依狀態、付款方式與期間列出模組的交易紀錄，並可匯出。
 *
 * 列表僅讀取模組的交易紀錄表與 WHMCS 的帳單狀態，不向綠界送出請求。
 * 已取號、尚未逾期且帳單為 Unpaid 的交易，可由管理員重寄繳費資訊。
 */
final class TradeList
{
    public const PARAM = 'trades';
    public const STATUS_PARAM = 'status';
    public const GATEWAY_PARAM = 'gateway';
    public const DAYS_PARAM = 'days';
    public const PAGE_PARAM = 'page';

    private const PERIODS = [7, 30, 90, 365];
    private const DEFAULT_DAYS = 30;
    private const PAGE_SIZE = 50;

    /** 即將到期的標示範圍（秒）。 */
    private const DUE_SOON = 86400;

    public function __construct(private readonly TradeStore $store)
    {
    }

    /**
     * 網址指定的篩選條件。
     *
     * @param array<mixed> $query
     *
     * @return array{status: string, gateway: string, days: int, page: int}
     */
    public static function filter(array $query): array
    {
        $status = $query[self::STATUS_PARAM] ?? null;
        $gateway = $query[self::GATEWAY_PARAM] ?? null;
        $days = $query[self::DAYS_PARAM] ?? null;
        $page = $query[self::PAGE_PARAM] ?? null;

        $known = false;
        if (is_string($gateway) && $gateway !== '') {
            try {
                PaymentMethod::fromModule($gateway);
                $known = true;
            } catch (\Throwable) {
                $known = false;
            }
        }

        $days = is_scalar($days) && ctype_digit((string) $days) ? (int) $days : self::DEFAULT_DAYS;

        return [
            'status' => is_string($status) && in_array($status, TradeStore::LISTS, true) ? $status : TradeStore::LIST_ALL,
            'gateway' => $known ? (string) $gateway : '',
            'days' => in_array($days, self::PERIODS, true) ? $days : self::DEFAULT_DAYS,
            'page' => is_scalar($page) && ctype_digit((string) $page) && strlen((string) $page) <= 4 ? max(1, (int) $page) : 1,
        ];
    }

    /** 分頁的網址。條件為預設值時不帶該參數。 */
    public static function link(string $moduleLink, string $status = TradeStore::LIST_ALL, string $gateway = '', int $days = self::DEFAULT_DAYS): string
    {
        return $moduleLink . '&' . self::PARAM . '=1'
            . ($status === TradeStore::LIST_ALL ? '' : '&' . self::STATUS_PARAM . '=' . $status)
            . ($gateway === '' ? '' : '&' . self::GATEWAY_PARAM . '=' . rawurlencode($gateway))
            . ($days === self::DEFAULT_DAYS ? '' : '&' . self::DAYS_PARAM . '=' . $days);
    }

    /**
     * @param array<mixed>         $query
     * @param OverviewActions|null $actions 頁面上的操作；未提供時不顯示操作按鈕
     * @param InfoResend|null      $resend  繳費資訊的重寄；未提供時不顯示重寄按鈕
     */
    public function html(string $moduleLink, array $query, int $now, ?OverviewActions $actions = null, ?InfoResend $resend = null): string
    {
        $filter = self::filter($query);
        $since = $now - $filter['days'] * 86400;

        $total = $this->store->listingCount($filter['status'], $filter['gateway'], $since, $now);
        $pages = max(1, (int) ceil($total / self::PAGE_SIZE));
        $page = min($filter['page'], $pages);
        $trades = $total === 0
            ? []
            : $this->store->listing($filter['status'], $filter['gateway'], $since, $now, self::PAGE_SIZE, ($page - 1) * self::PAGE_SIZE);

        $html = self::form($moduleLink, $filter);
        if ($trades === []) {
            return $html . '<p>' . AdminText::t('沒有符合條件的交易。') . '</p>' . self::notes();
        }

        $statuses = $this->store->invoiceStatuses(array_map(static fn (array $trade): int => $trade['invoiceId'], $trades));
        $base = self::link($moduleLink, $filter['status'], $filter['gateway'], $filter['days']);

        $forms = [];
        if ($actions !== null && $resend !== null && $moduleLink !== '') {
            $back = $base . ($page > 1 ? '&' . self::PAGE_PARAM . '=' . $page : '');
            foreach ($trades as $trade) {
                // 帳單狀態無法取得時仍提供按鈕，寄送前另行確認帳單為 Unpaid。
                $unpaid = $statuses === null || strtolower($statuses[$trade['invoiceId']] ?? '') === 'unpaid';
                if (!$unpaid || !$resend->available($trade, $now)) {
                    continue;
                }

                $form = $actions->form($back, OverviewActions::RESEND, AdminText::t('重寄繳費資訊'), $now, $trade['merchantTradeNo']);
                if ($form !== '') {
                    $forms[$trade['merchantTradeNo']] = $form;
                }
            }
        }

        $html .= '<p>' . AdminText::t('共 %s 筆。', number_format($total)) . '</p>'
            . self::table($trades, $statuses, $now, true, $forms);

        if ($pages > 1 && $moduleLink !== '') {
            $step = static fn (string $class, bool $usable, int $target, string $text): string => '<li class="' . $class . ($usable ? '' : ' disabled') . '">'
                . ($usable ? '<a href="' . Checkout::e($base . '&' . self::PAGE_PARAM . '=' . $target) . '">' . $text . '</a>' : '<span>' . $text . '</span>')
                . '</li>';
            $html .= '<ul class="pager">'
                . $step('previous', $page > 1, $page - 1, '&laquo; ' . AdminText::t('上一頁'))
                . '<li>' . AdminText::t('第 %1$d / %2$d 頁', $page, $pages) . '</li>'
                . $step('next', $page < $pages, $page + 1, AdminText::t('下一頁') . ' &raquo;')
                . '</ul>';
        }

        if ($moduleLink !== '') {
            $html .= AdminUi::buttons(
                '<a class="btn btn-default" href="' . Checkout::e($base . '&' . Overview::EXPORT_PARAM . '=csv') . '">'
                . AdminText::t('匯出篩選結果（CSV）') . '</a>'
            );
        }

        return $html . self::notes();
    }

    /**
     * 符合篩選條件的交易，供匯出使用。
     *
     * @param array<mixed> $query
     *
     * @return list<array{merchantTradeNo: string, gateway: string, merchantId: string, tradeNo: string, amount: int, paymentType: string, status: string, info: array<string, string>, expireAt: ?int, createdAt: int, updatedAt: int, nextCheckAt: ?int, details: array<string, string>, simulated: bool, paidAt: ?int, refundPending: bool, base: string, invoiceId: int}>
     */
    public function rows(array $query, int $now, int $limit): array
    {
        $filter = self::filter($query);

        return $this->store->listing($filter['status'], $filter['gateway'], $now - $filter['days'] * 86400, $now, $limit);
    }

    /**
     * 交易的表格。
     *
     * @param list<array{merchantTradeNo: string, gateway: string, tradeNo: string, amount: int, paymentType: string, status: string, expireAt: ?int, createdAt: int, simulated: bool, paidAt: ?int, refundPending: bool, base: string, invoiceId: int, ...}> $trades
     * @param array<int, string>|null $statuses 各帳單於 WHMCS 的狀態；無法取得時為 null
     * @param bool                    $due      是否標示即將到期的繳費期限
     * @param array<string, string>   $forms    各交易的操作按鈕（HTML）：特店交易編號 => 表單；空陣列時不顯示操作欄
     */
    public static function table(array $trades, ?array $statuses, int $now, bool $due = false, array $forms = []): string
    {
        $rows = '';
        foreach ($trades as $trade) {
            $invoiceId = $trade['invoiceId'];

            try {
                $method = PaymentMethod::fromModule($trade['gateway']);
            } catch (\Throwable) {
                $method = null;
            }

            $times = [AdminText::t('建立 %s', self::time($trade['createdAt']))];
            $soon = '';
            if ($trade['paidAt'] !== null) {
                $times[] = AdminText::t('付款 %s', self::time($trade['paidAt']));
            } elseif ($trade['expireAt'] !== null) {
                $times[] = AdminText::t('繳費期限 %s', self::time($trade['expireAt']));
                if ($due && $trade['status'] === TradeStore::STATUS_PENDING
                    && $trade['expireAt'] >= $now && $trade['expireAt'] - $now <= self::DUE_SOON
                ) {
                    $soon = '<br>' . AdminUi::label(AdminText::t('24 小時內到期'), AdminUi::PENDING);
                }
            }
            $base = BaseAmount::parse($trade['base']);

            $rows .= '<tr><td' . AdminUi::LEFT . '>' . Checkout::e($trade['merchantTradeNo'])
                . ($trade['tradeNo'] === '' ? '' : '<br><span class="textgrey">' . AdminText::t('綠界 %s', Checkout::e($trade['tradeNo'])) . '</span>')
                . '</td><td>'
                . ($statuses !== null && !isset($statuses[$invoiceId])
                    ? '#' . $invoiceId . '<br><span class="textgrey">' . AdminText::t('帳單已不存在') . '</span>'
                    : '<a href="invoices.php?action=edit&amp;id=' . $invoiceId . '">#' . $invoiceId . '</a>'
                        . ($statuses === null ? '' : '<br><span class="textgrey">' . Checkout::e($statuses[$invoiceId]) . '</span>'))
                . '</td><td>' . Checkout::e($method === null ? $trade['gateway'] : $method->adminLabel())
                . ($trade['paymentType'] === '' ? '' : '<br><span class="textgrey">' . Checkout::e($trade['paymentType']) . '</span>')
                . '</td><td>NT$ ' . number_format($trade['amount'])
                . ($base === null ? '' : '<br><small>' . Checkout::e($base->label()) . '</small>')
                . '</td><td>' . Checkout::e(AdminPanel::status($trade, $method, $now))
                . '</td><td>' . implode('<br>', array_map([Checkout::class, 'e'], $times)) . $soon . '</td>'
                . ($forms === [] ? '' : '<td>' . ($forms[$trade['merchantTradeNo']] ?? '') . '</td>')
                . '</tr>';
        }

        return '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('交易編號') . '</th>'
            . '<th>' . AdminText::t('帳單') . '</th>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th>' . AdminText::t('金額') . '</th>'
            . '<th>' . AdminText::t('狀態') . '</th>'
            . '<th>' . AdminText::t('時間') . '</th>'
            . ($forms === [] ? '' : '<th></th>')
            . '</tr>' . $rows . '</table></div>';
    }

    /**
     * 篩選條件的表單。
     *
     * @param array{status: string, gateway: string, days: int, page: int} $filter
     */
    private static function form(string $moduleLink, array $filter): string
    {
        if ($moduleLink === '') {
            return '';
        }

        [$path, $queryString] = array_pad(explode('?', $moduleLink, 2), 2, '');
        parse_str($queryString, $params);
        unset($params[self::STATUS_PARAM], $params[self::GATEWAY_PARAM], $params[self::DAYS_PARAM], $params[self::PAGE_PARAM]);
        $params[self::PARAM] = '1';
        $hidden = '';
        foreach ($params as $name => $value) {
            if (is_string($value)) {
                $hidden .= '<input type="hidden" name="' . Checkout::e((string) $name) . '" value="' . Checkout::e($value) . '">';
            }
        }

        $select = static function (string $name, array $options, string $chosen): string {
            $html = '';
            foreach ($options as $value => $label) {
                $html .= '<option value="' . Checkout::e((string) $value) . '"' . ((string) $value === $chosen ? ' selected' : '') . '>'
                    . Checkout::e($label) . '</option>';
            }

            return '<select name="' . $name . '" class="form-control select-inline-long">' . $html . '</select>';
        };

        $gateways = ['' => AdminText::t('全部')];
        foreach (PaymentMethod::cases() as $method) {
            $gateways[$method->module()] = $method->adminLabel();
        }
        $periods = [];
        foreach (self::PERIODS as $period) {
            $periods[$period] = AdminText::t('近 %d 天', $period);
        }

        return '<form method="get" action="' . Checkout::e($path) . '">' . $hidden
            . AdminUi::FORM_OPEN
            . AdminUi::row([
                [AdminText::t('狀態'), $select(self::STATUS_PARAM, self::statuses(), $filter['status'])],
                [AdminText::t('付款方式'), $select(self::GATEWAY_PARAM, $gateways, $filter['gateway'])],
            ])
            . AdminUi::row([[AdminText::t('期間'), $select(self::DAYS_PARAM, $periods, (string) $filter['days'])]])
            . AdminUi::FORM_CLOSE
            . AdminUi::buttons('<input type="submit" class="btn btn-default" value="' . Checkout::e(AdminText::t('篩選')) . '">')
            . '</form>';
    }

    /**
     * 狀態的篩選選項。
     *
     * @return array<string, string>
     */
    private static function statuses(): array
    {
        return [
            TradeStore::LIST_ALL => AdminText::t('全部'),
            TradeStore::LIST_OPEN => AdminText::t('待繳費'),
            TradeStore::LIST_EXPIRED => AdminText::t('已逾繳費期限'),
            TradeStore::LIST_PAID => AdminText::t('已入帳'),
            TradeStore::LIST_PROCESSING => AdminText::t('入帳處理中'),
            TradeStore::LIST_REFUND => AdminText::t('退款待確認'),
        ];
    }

    private static function notes(): string
    {
        return '<p>' . AdminText::sentences(
            AdminText::t('「待繳費」為已取號而尚未逾繳費期限的 ATM、超商代碼與超商條碼交易，依繳費期限由近至遠排列；「待繳費」「入帳處理中」與「退款待確認」不受期間限制。'),
            AdminText::t('帳單下方為 WHMCS 的帳單狀態。「重寄繳費資訊」將該筆交易的繳費資訊再寄給帳單的客戶一次，同一筆交易 %d 分鐘內不重複寄送；向綠界查詢與退款於該帳單的頁面操作。', (int) (InfoResend::SECONDS / 60)),
            AdminText::t('已依「交易紀錄保留月數」刪除的紀錄不在範圍內。')
        ) . '</p>';
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
