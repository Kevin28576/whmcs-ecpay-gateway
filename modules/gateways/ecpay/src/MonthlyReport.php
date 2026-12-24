<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 總覽頁的月結報表：各月份、各付款方式的入帳與退款，以及信用卡撥款的累計，並可匯出。
 *
 * 月份以臺灣時間劃分。入帳取自模組的交易紀錄表，不含綠界公開測試特店的交易；
 * 退款取自 WHMCS 的退款交易；信用卡撥款取自信用卡撥款對帳各撥款入帳日的彙總。
 */
final class MonthlyReport
{
    public const PARAM = 'monthly';
    public const MONTHS_PARAM = 'months';

    /** 匯出信用卡撥款累計時 Overview::EXPORT_PARAM 的值。 */
    public const FUNDING_EXPORT = 'funding';

    private const PERIODS = [6, 12, 24];
    private const DEFAULT_MONTHS = 6;

    /**
     * @param int $keepMonths 已啟用付款方式的「交易紀錄保留月數」中最短者；皆為永久保留時為 0
     */
    public function __construct(
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly int $keepMonths = 0,
    ) {
    }

    /**
     * 已啟用付款方式的「交易紀錄保留月數」中最短者；皆為永久保留時為 0。
     *
     * @param \Closure(string): ?Settings $settings 依模組名稱取得設定；未啟用時回傳 null
     */
    public static function keepMonths(\Closure $settings): int
    {
        $keep = 0;
        foreach (PaymentMethod::cases() as $method) {
            try {
                $gateway = $settings($method->module());
            } catch (\Throwable) {
                $gateway = null;
            }

            $months = $gateway === null ? 0 : $gateway->keepMonths;
            if ($months > 0 && ($keep === 0 || $months < $keep)) {
                $keep = $months;
            }
        }

        return $keep;
    }

    /**
     * 上個月的入帳、退款與信用卡撥款，供每月傳送的月結報表使用。
     *
     * @return array{label: string, rows: list<array{gateway: string, count: int, amount: int, refunds: array<string, array{count: int, amount: float}>}>, total: array{gateway: string, count: int, amount: int, refunds: array<string, array{count: int, amount: float}>}, refundsUnavailable: bool, funding: list<array{merchantId: string, month: string, days: int, rows: int, gross: int, refunded: int, fee: int, payout: int}>}
     */
    public function previous(int $now): array
    {
        $report = $this->report(2, $now);
        $month = $report['months'][1];
        $key = str_replace('/', '-', $month['label']);

        return [
            'label' => $month['label'],
            'rows' => $month['rows'],
            'total' => $month['total'],
            'refundsUnavailable' => $report['refundsUnavailable'],
            'funding' => array_values(array_filter(
                FundingCheck::monthly($this->state),
                static fn (array $row): bool => $row['month'] === $key
            )),
        ];
    }

    /**
     * @param array<mixed> $query
     */
    public static function months(array $query): int
    {
        $value = $query[self::MONTHS_PARAM] ?? null;
        $months = is_scalar($value) && ctype_digit((string) $value) ? (int) $value : self::DEFAULT_MONTHS;

        return in_array($months, self::PERIODS, true) ? $months : self::DEFAULT_MONTHS;
    }

    /**
     * @param array<mixed> $query
     */
    public function html(string $moduleLink, array $query, int $now): string
    {
        $count = self::months($query);
        $report = $this->report($count, $now);
        $funding = $this->funding($count, $now);

        $links = [];
        foreach (self::PERIODS as $period) {
            $label = AdminText::t('近 %d 個月', $period);
            $links[] = $period === $count || $moduleLink === ''
                ? ($period === $count ? '<strong>' . $label . '</strong>' : $label)
                : '<a href="' . Checkout::e(self::link($moduleLink, $period)) . '">' . $label . '</a>';
        }

        $html = AdminUi::FORM_OPEN
            . AdminUi::row([[AdminText::t('報表期間'), implode(' | ', $links)]])
            . AdminUi::FORM_CLOSE;

        if ($this->keepMonths > 0 && $this->keepMonths < $count) {
            $html .= AdminUi::box(
                AdminUi::INFO,
                '',
                AdminText::t('「交易紀錄保留月數」為 %d 個月，早於此期間的交易紀錄已刪除，較早月份的入帳筆數與金額不完整。', $this->keepMonths)
            );
        }
        if ($report['refundsUnavailable']) {
            $html .= AdminUi::box(AdminUi::INFO, '', AdminText::t('無法讀取 WHMCS 的退款交易，退款欄位未列出。'));
        }

        $html .= '<h2>' . AdminText::t('入帳與退款') . '</h2>'
            . '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('月份') . '</th>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th>' . AdminText::t('已入帳筆數') . '</th>'
            . '<th>' . AdminText::t('已入帳金額') . '</th>'
            . '<th>' . AdminText::t('退款筆數') . '</th>'
            . '<th>' . AdminText::t('退款金額') . '</th>'
            . '</tr>';
        foreach ($report['months'] as $month) {
            if ($month['rows'] === []) {
                $html .= '<tr><td>' . $month['label'] . '</td><td colspan="5"' . AdminUi::LEFT . '><span class="textgrey">'
                    . AdminText::t('沒有入帳與退款') . '</span></td></tr>';

                continue;
            }

            foreach ($month['rows'] as $row) {
                $html .= self::line($month['label'], self::gatewayName($row['gateway']), $row, false);
            }
            $html .= self::line($month['label'], AdminText::t('小計'), $month['total'], true);
        }
        $html .= '</table></div>';

        if ($funding !== []) {
            $html .= '<h2>' . AdminText::t('信用卡撥款') . '</h2>'
                . '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
                . '<th>' . AdminText::t('月份') . '</th>'
                . '<th>' . AdminText::t('特店編號') . '</th>'
                . '<th>' . AdminText::t('撥款日數') . '</th>'
                . '<th>' . AdminText::t('筆數') . '</th>'
                . '<th>' . AdminText::t('交易金額') . '</th>'
                . '<th>' . AdminText::t('退款金額') . '</th>'
                . '<th>' . AdminText::t('手續費') . '</th>'
                . '<th>' . AdminText::t('撥款金額') . '</th>'
                . '</tr>';
            foreach ($funding as $row) {
                $html .= '<tr><td>' . str_replace('-', '/', $row['month']) . '</td>'
                    . '<td>' . Checkout::e($row['merchantId']) . '</td>'
                    . '<td>' . number_format($row['days']) . '</td>'
                    . '<td>' . number_format($row['rows']) . '</td>'
                    . '<td>NT$ ' . number_format($row['gross']) . '</td>'
                    . '<td>NT$ ' . number_format($row['refunded']) . '</td>'
                    . '<td>' . Checkout::e(FundingCheck::money($row['fee'])) . '</td>'
                    . '<td>' . Checkout::e(FundingCheck::money($row['payout'])) . '</td></tr>';
            }
            $html .= '</table></div>';
        }

        if ($moduleLink !== '') {
            $html .= AdminUi::buttons(
                '<a class="btn btn-default" href="' . Checkout::e(self::link($moduleLink, $count) . '&' . Overview::EXPORT_PARAM . '=csv') . '">'
                . AdminText::t('匯出入帳與退款（CSV）') . '</a>'
                . ($funding === [] ? '' : ' <a class="btn btn-default" href="'
                    . Checkout::e(self::link($moduleLink, $count) . '&' . Overview::EXPORT_PARAM . '=' . self::FUNDING_EXPORT) . '">'
                    . AdminText::t('匯出信用卡撥款（CSV）') . '</a>')
            );
        }

        return $html . '<p>' . AdminText::sentences(
            AdminText::t('月份以臺灣時間劃分，本月為月初至今。「已入帳」依付款時間計，金額為綠界收取的新臺幣金額，不含綠界公開測試特店的交易，已依「交易紀錄保留月數」刪除的紀錄不計入。'),
            AdminText::t('「退款」為 WHMCS 的 Transactions 中 Amount Out 大於 0 的交易，依交易日期計，金額為帳單的幣別。'),
            $funding === [] ? '' : AdminText::t('「信用卡撥款」取自信用卡撥款對帳，依撥款入帳日計，自啟用後開始累計；手續費含交易處理費。')
        ) . '</p>';
    }

    /**
     * 入帳與退款的匯出檔。
     *
     * @param array<mixed> $query
     *
     * @return array{name: string, content: string}
     */
    public function csv(array $query, int $now): array
    {
        $count = self::months($query);
        $rows = [];
        foreach ($this->report($count, $now)['months'] as $month) {
            foreach ($month['rows'] as $row) {
                $refunds = $row['refunds'] === [] ? ['' => ['count' => 0, 'amount' => 0.0]] : $row['refunds'];
                $first = true;
                foreach ($refunds as $currency => $refund) {
                    $rows[] = [
                        $month['label'],
                        self::gatewayName($row['gateway']),
                        $first ? $row['count'] : '',
                        $first ? $row['amount'] : '',
                        $refund['count'],
                        number_format($refund['amount'], 2, '.', ''),
                        (string) $currency,
                    ];
                    $first = false;
                }
            }
        }

        return [
            'name' => 'ecpay-monthly-' . $count . 'm-' . self::stamp($now) . '.csv',
            'content' => Csv::build(
                [
                    AdminText::t('月份'),
                    AdminText::t('付款方式'),
                    AdminText::t('已入帳筆數'),
                    AdminText::t('已入帳金額'),
                    AdminText::t('退款筆數'),
                    AdminText::t('退款金額'),
                    AdminText::t('退款幣別'),
                ],
                $rows
            ),
        ];
    }

    /**
     * 信用卡撥款累計的匯出檔。
     *
     * @param array<mixed> $query
     *
     * @return array{name: string, content: string}
     */
    public function fundingCsv(array $query, int $now): array
    {
        $count = self::months($query);
        $rows = [];
        foreach ($this->funding($count, $now) as $row) {
            $rows[] = [
                str_replace('-', '/', $row['month']),
                $row['merchantId'],
                $row['days'],
                $row['rows'],
                $row['gross'],
                $row['refunded'],
                number_format($row['fee'] / 100, 2, '.', ''),
                number_format($row['payout'] / 100, 2, '.', ''),
            ];
        }

        return [
            'name' => 'ecpay-funding-' . $count . 'm-' . self::stamp($now) . '.csv',
            'content' => Csv::build(
                [
                    AdminText::t('月份'),
                    AdminText::t('特店編號'),
                    AdminText::t('撥款日數'),
                    AdminText::t('筆數'),
                    AdminText::t('交易金額'),
                    AdminText::t('退款金額'),
                    AdminText::t('手續費'),
                    AdminText::t('撥款金額'),
                ],
                $rows
            ),
        ];
    }

    /** 分頁的網址。 */
    public static function link(string $moduleLink, int $months = self::DEFAULT_MONTHS): string
    {
        return $moduleLink . '&' . self::PARAM . '=1' . ($months === self::DEFAULT_MONTHS ? '' : '&' . self::MONTHS_PARAM . '=' . $months);
    }

    /**
     * 各月份的入帳與退款，由新到舊。
     *
     * @return array{months: list<array{label: string, rows: list<array{gateway: string, count: int, amount: int, refunds: array<string, array{count: int, amount: float}>}>, total: array{gateway: string, count: int, amount: int, refunds: array<string, array{count: int, amount: float}>}}>, refundsUnavailable: bool}
     */
    private function report(int $count, int $now): array
    {
        $gateways = array_map(static fn (PaymentMethod $method): string => $method->module(), PaymentMethod::cases());
        $unavailable = false;
        $months = [];

        foreach (self::ranges($count, $now) as $range) {
            $rows = [];
            foreach ($this->store->paidByGateway($range['from'], $range['until'], Settings::publicTestMerchants()) as $paid) {
                $rows[$paid['gateway']] = ['gateway' => $paid['gateway'], 'count' => $paid['count'], 'amount' => $paid['amount'], 'refunds' => []];
            }

            $refunds = $unavailable ? null : $this->store->refundsByGateway(date('Y-m-d H:i:s', $range['from']), date('Y-m-d H:i:s', $range['until']), $gateways);
            if ($refunds === null) {
                $unavailable = true;
            }
            foreach ($refunds ?? [] as $refund) {
                $rows[$refund['gateway']] ??= ['gateway' => $refund['gateway'], 'count' => 0, 'amount' => 0, 'refunds' => []];
                $rows[$refund['gateway']]['refunds'][$refund['currency']] = ['count' => $refund['count'], 'amount' => $refund['amount']];
            }
            ksort($rows, SORT_STRING);

            $total = ['gateway' => '', 'count' => 0, 'amount' => 0, 'refunds' => []];
            foreach ($rows as $row) {
                $total['count'] += $row['count'];
                $total['amount'] += $row['amount'];
                foreach ($row['refunds'] as $currency => $refund) {
                    $total['refunds'][$currency] ??= ['count' => 0, 'amount' => 0.0];
                    $total['refunds'][$currency]['count'] += $refund['count'];
                    $total['refunds'][$currency]['amount'] += $refund['amount'];
                }
            }

            $months[] = ['label' => $range['label'], 'rows' => array_values($rows), 'total' => $total];
        }

        return ['months' => $months, 'refundsUnavailable' => $unavailable];
    }

    /**
     * 報表期間內各特店各月份的撥款累計。
     *
     * @return list<array{merchantId: string, month: string, days: int, rows: int, gross: int, refunded: int, fee: int, payout: int}>
     */
    private function funding(int $count, int $now): array
    {
        $ranges = self::ranges($count, $now);
        $oldest = str_replace('/', '-', $ranges[count($ranges) - 1]['label']);
        $newest = str_replace('/', '-', $ranges[0]['label']);

        return array_values(array_filter(
            FundingCheck::monthly($this->state),
            static fn (array $row): bool => $row['month'] >= $oldest && $row['month'] <= $newest
        ));
    }

    /**
     * 最近數個月份的起訖時間，由新到舊。
     *
     * @return non-empty-list<array{label: string, from: int, until: int}>
     */
    private static function ranges(int $count, int $now): array
    {
        $first = (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->modify('first day of this month')
            ->setTime(0, 0);

        $ranges = [];
        for ($i = 0; $i < max(1, $count); $i++) {
            $start = $first->modify('-' . $i . ' months');
            $ranges[] = [
                'label' => $start->format('Y/m'),
                'from' => $start->getTimestamp(),
                'until' => $start->modify('+1 month')->getTimestamp(),
            ];
        }

        return $ranges;
    }

    /**
     * @param array{count: int, amount: int, refunds: array<string, array{count: int, amount: float}>, ...} $row
     */
    private static function line(string $month, string $name, array $row, bool $strong): string
    {
        $refundCount = 0;
        $amounts = [];
        foreach ($row['refunds'] as $currency => $refund) {
            $refundCount += $refund['count'];
            $amounts[] = self::money((string) $currency, $refund['amount']);
        }

        $cells = [
            number_format($row['count']),
            'NT$ ' . number_format($row['amount']),
            number_format($refundCount),
            $amounts === [] ? '0' : implode(AdminText::t('、'), $amounts),
        ];

        $wrap = static fn (string $value): string => $strong ? '<strong>' . $value . '</strong>' : $value;
        $html = '<tr><td>' . $month . '</td><td' . AdminUi::LEFT . '>' . $wrap(Checkout::e($name)) . '</td>';
        foreach ($cells as $cell) {
            $html .= '<td>' . $wrap(Checkout::e($cell)) . '</td>';
        }

        return $html . '</tr>';
    }

    /** 退款金額的顯示文字。幣別為空字串時不標示幣別。 */
    public static function money(string $currency, float $amount): string
    {
        return match ($currency) {
            'TWD' => 'NT$ ' . number_format($amount, fmod($amount, 1.0) === 0.0 ? 0 : 2),
            '' => number_format($amount, 2),
            default => $currency . ' ' . number_format($amount, 2),
        };
    }

    /** 付款方式於後台的名稱；不是已知的模組時為模組名稱。 */
    public static function gatewayName(string $module): string
    {
        try {
            return PaymentMethod::fromModule($module)->adminLabel();
        } catch (\Throwable) {
            return $module;
        }
    }

    private static function stamp(int $now): string
    {
        return (new \DateTimeImmutable('@' . $now))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Ymd-Hi');
    }
}
