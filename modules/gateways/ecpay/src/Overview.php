<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台總覽頁：各付款方式的交易統計、設定狀態、最後收到通知的時間、電子發票統計、
 * 每日對帳進度與近期的通知紀錄，並可匯出交易紀錄。
 *
 * 僅讀取模組的資料表與設定，不向綠界送出請求。
 *
 * @see https://developers.whmcs.com/addon-modules/admin-area-output/
 */
final class Overview
{
    public const DAYS_PARAM = 'days';
    public const EXPORT_PARAM = 'export';

    /** 匯出的筆數上限。 */
    private const EXPORT_LIMIT = 10000;

    private const PERIODS = [7, 30, 90];
    private const DEFAULT_DAYS = 30;
    private const MAX_LISTED = 20;

    /**
     * @param \Closure(string): ?Settings $settings 依模組名稱取得設定；未啟用時回傳 null
     * @param (\Closure(int): ?array{stats: array{queued: int, failed: int, issued: int, issuedAmount: int, void: int, attention: int}, tracks: ?string, testMode: bool})|null $invoices
     *        依統計起點取得電子發票的統計；未設定電子發票模組時回傳 null
     */
    public function __construct(
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly \Closure $settings,
        private readonly ?\Closure $invoices = null,
    ) {
    }

    /**
     * addon 模組的設定。文字依模組設定的後台語言產生。
     *
     * @return array<string, mixed>
     *
     * @see https://developers.whmcs.com/addon-modules/configuration/
     */
    public static function config(): array
    {
        return AdminText::with(AdminText::forAddon(Digest::MODULE), static function (): array {
            AdminText::alignOptions(Digest::MODULE, ['Digest' => Digest::OPTIONS]);

            // 依序對應 Digest::OPTIONS 的各個選項。
            $digest = [
                AdminText::t('不寄送'),
                AdminText::t('每日寄送'),
                AdminText::t('僅於有待處理事項時寄送'),
            ];

            return [
                'name' => AdminText::t('綠界 ECPay 總覽'),
                'description' => AdminText::t('顯示綠界金流模組的交易統計、設定狀態、電子發票統計、每日對帳進度與近期的異常事件，並可匯出交易紀錄；另於後台首頁加入摘要 widget，並可寄送每日摘要。'),
                'version' => '1.0',
                'author' => 'Kevin28576',
                'language' => 'chinese',
                'fields' => [
                    AdminText::SETTING => [
                        'FriendlyName' => AdminText::t('後台語言'),
                        'Type' => 'dropdown',
                        'Options' => AdminText::OPTIONS,
                        'Default' => '繁體中文',
                        'Description' => AdminText::t('總覽頁、後台首頁 widget 與此設定頁的顯示語言，儲存後套用。每日摘要信維持繁體中文。'),
                    ],
                    'Digest' => [
                        'FriendlyName' => AdminText::t('每日摘要信'),
                        'Type' => 'dropdown',
                        'Options' => implode(',', $digest),
                        'Default' => $digest[0],
                        'Description' => AdminText::t('每日寄送一封摘要給接收系統通知的管理員：近 24 小時的入帳、異常事件、對帳差異與電子發票的待辦筆數。待處理事項為退款待確認、異常事件、對帳差異，以及開立失敗或待處理的發票。寄送失敗時當日不重試。'),
                    ],
                    'DigestHour' => [
                        'FriendlyName' => AdminText::t('摘要的寄送時刻'),
                        'Type' => 'text',
                        'Size' => '3',
                        'Default' => (string) Digest::DEFAULT_HOUR,
                        'Description' => AdminText::t('0～23，臺灣時間。於此時刻之後第一次執行的 WHMCS 排程寄送；未填寫或格式不符時為 8。'),
                    ],
                ],
            ];
        });
    }

    /**
     * 停用時的訊息。
     *
     * @return array{status: string, description: string}
     */
    public static function deactivate(): array
    {
        return AdminText::with(AdminText::forAddon(Digest::MODULE), static fn (): array => [
            'status' => 'success',
            'description' => AdminText::t('已停用。金流模組的資料表不受影響。'),
        ]);
    }

    /**
     * 將已儲存的 dropdown 設定值改寫為目前後台語言的選項文字。
     */
    public static function alignOptions(): void
    {
        AdminText::with(AdminText::forAddon(Digest::MODULE), static function (): void {
            AdminText::alignOptions(Digest::MODULE, ['Digest' => Digest::OPTIONS]);
        });
    }

    /**
     * addon 模組輸出函式的進入點。
     *
     * @param array<string, mixed> $vars
     * @param array<mixed>         $query
     */
    public static function render(array $vars, array $query, int $now): string
    {
        return AdminText::with(
            self::language($vars[AdminText::SETTING] ?? null),
            static fn (): string => self::page($vars, $query, $now)
        );
    }

    /**
     * 匯出統計期間內的交易紀錄。網址未要求匯出時回傳 null。
     *
     * @param array<mixed> $query
     *
     * @return array{name: string, content: string}|null
     */
    public static function export(array $query, int $now): ?array
    {
        if (($query[self::EXPORT_PARAM] ?? null) !== 'csv') {
            return null;
        }

        return AdminText::with(self::language(null), static fn (): array => self::csv($query, $now));
    }

    /**
     * 電子發票的統計。未設定電子發票模組或資料表不存在時回傳 null。
     *
     * @return array{stats: array{queued: int, failed: int, issued: int, issuedAmount: int, void: int, attention: int}, tracks: ?string, testMode: bool}|null
     */
    public static function invoiceSummary(int $since): ?array
    {
        try {
            $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
            $config = Invoice\Config::fromWhmcs($pdo);
            $stats = $config->isConfigured() ? (new Invoice\Store($pdo))->stats($since) : null;
            if ($stats === null) {
                return null;
            }

            $tracks = Invoice\Tracks::stored(new StateStore($pdo), $config->merchantId);

            return [
                'stats' => $stats,
                'tracks' => $tracks === null
                    ? null
                    : AdminText::t('%1$s（%2$s 查詢）', Invoice\Tracks::describe($tracks), self::time($tracks['checkedAt'])),
                'testMode' => $config->testMode,
            ];
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<mixed> $query
     */
    public function html(string $moduleLink, array $query, int $now): string
    {
        $days = self::days($query[self::DAYS_PARAM] ?? null);
        $since = $now - $days * 86400;

        return '<div class="ecpay-overview">'
            . $this->periods($moduleLink, $days)
            . $this->trades($days, $since, $now)
            . $this->gateways()
            . $this->invoices($days, $since)
            . $this->statements()
            . $this->records(AdminText::t('近期的異常事件'), Alerts::STATE_PREFIX, AdminText::t('尚無異常事件。'), true)
            . $this->records(AdminText::t('近期的對帳差異'), StatementCheck::STATE_PREFIX, AdminText::t('尚無對帳差異。'), false)
            . '<p class="text-muted small">'
            . AdminText::t('時間為臺灣時間。統計來自模組的交易紀錄表，已依「交易紀錄保留月數」刪除的紀錄不計入。通知與對帳差異保留 60 天。')
            . '</p>'
            . '</div>';
    }

    /** 對帳差異種類的顯示名稱；不是已知種類時回傳種類代號。 */
    public static function differenceTitle(string $kind): string
    {
        return match ($kind) {
            'unbooked' => AdminText::t('綠界已付款、WHMCS 未入帳'),
            'unknown' => AdminText::t('綠界已付款、模組沒有紀錄'),
            'absent' => AdminText::t('WHMCS 已入帳、綠界對帳檔沒有'),
            'amount' => AdminText::t('金額不符'),
            default => $kind,
        };
    }

    /** 總覽頁的語言。未取得設定值時讀取 addon 模組的設定。 */
    private static function language(mixed $setting): string
    {
        return is_string($setting) ? AdminText::locale($setting) : AdminText::forAddon(Digest::MODULE);
    }

    /**
     * @param array<string, mixed> $vars
     * @param array<mixed>         $query
     */
    private static function page(array $vars, array $query, int $now): string
    {
        try {
            $store = TradeStore::fromWhmcs();
            $active = $store->activeGateways();

            if (!function_exists('getGatewayVariables')) {
                $file = (defined('ROOTDIR') ? ROOTDIR : dirname(__DIR__, 4)) . '/includes/gatewayfunctions.php';
                if (is_file($file)) {
                    require_once $file;
                }
            }

            $settings = static function (string $module) use ($active): ?Settings {
                if (!function_exists('getGatewayVariables')) {
                    return null;
                }
                if ($active !== null && !in_array($module, $active, true)) {
                    return null;
                }

                $params = getGatewayVariables($module);
                if (!is_array($params) || empty($params['type'])) {
                    return null;
                }

                return Settings::fromParams(PaymentMethod::fromModule($module), $params);
            };

            $link = is_string($vars['modulelink'] ?? null) ? $vars['modulelink'] : '';

            return (new self($store, StateStore::fromWhmcs(), $settings, self::invoiceSummary(...)))->html($link, $query, $now);
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity('ECPay overview: ' . get_class($e));
            }

            return '<div class="alert alert-danger">' . AdminText::t('無法讀取資料，請查看 WHMCS 的 Activity Log。') . '</div>';
        }
    }

    /**
     * @param array<mixed> $query
     *
     * @return array{name: string, content: string}
     */
    private static function csv(array $query, int $now): array
    {
        $days = self::days($query[self::DAYS_PARAM] ?? null);
        $rows = [];
        foreach (TradeStore::fromWhmcs()->exportRows($now - $days * 86400, self::EXPORT_LIMIT) as $trade) {
            $rows[] = [
                $trade['merchantTradeNo'],
                $trade['tradeNo'],
                $trade['invoiceId'],
                self::gatewayName($trade['gateway']),
                $trade['merchantId'],
                $trade['amount'],
                BaseAmount::parse($trade['base'] ?? '')?->label() ?? '',
                $trade['paymentType'],
                self::status($trade['status']),
                self::time($trade['createdAt']),
                $trade['paidAt'] === null ? '' : self::time($trade['paidAt']),
                $trade['expireAt'] === null ? '' : self::time($trade['expireAt']),
            ];
        }

        return [
            'name' => 'ecpay-trades-' . $days . 'd-' . str_replace(['/', ' ', ':'], ['', '-', ''], self::time($now)) . '.csv',
            'content' => Csv::build(
                [
                    AdminText::t('特店交易編號'),
                    AdminText::t('綠界交易編號'),
                    AdminText::t('帳單編號'),
                    AdminText::t('付款方式'),
                    AdminText::t('特店編號'),
                    AdminText::t('金額'),
                    AdminText::t('帳單幣別金額'),
                    AdminText::t('綠界付款類型'),
                    AdminText::t('狀態'),
                    AdminText::t('建立時間'),
                    AdminText::t('付款時間'),
                    AdminText::t('繳費期限'),
                ],
                $rows
            ),
        ];
    }

    /** 交易狀態的顯示名稱；不是已知狀態時回傳狀態代號。 */
    private static function status(string $status): string
    {
        return match ($status) {
            TradeStore::STATUS_CREATED => AdminText::t('已建立'),
            TradeStore::STATUS_PENDING => AdminText::t('已取號未繳'),
            TradeStore::STATUS_PROCESSING => AdminText::t('入帳處理中'),
            TradeStore::STATUS_PAID => AdminText::t('已入帳'),
            default => $status,
        };
    }

    private static function days(mixed $value): int
    {
        $days = is_scalar($value) && ctype_digit((string) $value) ? (int) $value : self::DEFAULT_DAYS;

        return in_array($days, self::PERIODS, true) ? $days : self::DEFAULT_DAYS;
    }

    private function periods(string $moduleLink, int $days): string
    {
        $links = [];
        foreach (self::PERIODS as $period) {
            $label = AdminText::t('近 %d 天', $period);
            $links[] = $period === $days || $moduleLink === ''
                ? ($period === $days ? '<strong>' . $label . '</strong>' : $label)
                : '<a href="' . Checkout::e($moduleLink . '&' . self::DAYS_PARAM . '=' . $period) . '">' . $label . '</a>';
        }

        $export = $moduleLink === ''
            ? ''
            : ' <a class="btn btn-default btn-xs" style="margin-left:12px" href="'
                . Checkout::e($moduleLink . '&' . self::DAYS_PARAM . '=' . $days . '&' . self::EXPORT_PARAM . '=csv')
                . '">' . AdminText::t('匯出交易紀錄（CSV）') . '</a>';

        return '<p>' . AdminText::t('統計期間：') . implode(AdminText::t('｜'), $links) . $export . '</p>';
    }

    private function invoices(int $days, int $since): string
    {
        $summary = $this->invoices === null ? null : ($this->invoices)($since);
        if ($summary === null) {
            return '';
        }

        $stats = $summary['stats'];
        $link = 'addonmodules.php?module=' . Invoice\Config::MODULE;
        $cell = static fn (int $count, string $filter): string => $count > 0
            ? '<a href="' . $link . '&amp;filter=' . $filter . '">' . number_format($count) . '</a>'
            : '0';

        return '<h3 style="font-size:15px">' . AdminText::t('電子發票') . ($summary['testMode'] ? AdminText::t('（測試模式）') : '') . '</h3>'
            . '<table class="table table-condensed table-striped" style="width:100%"><thead><tr>'
            . '<th style="text-align:right">' . AdminText::t('已開立筆數') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('已開立金額') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('已作廢') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('待開立') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('開立失敗') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('待處理') . '</th>'
            . '</tr></thead><tbody><tr>'
            . '<td style="text-align:right">' . number_format($stats['issued']) . '</td>'
            . '<td style="text-align:right">NT$ ' . number_format($stats['issuedAmount']) . '</td>'
            . '<td style="text-align:right">' . number_format($stats['void']) . '</td>'
            . '<td style="text-align:right">' . $cell($stats['queued'], Invoice\Store::QUEUED) . '</td>'
            . '<td style="text-align:right">' . $cell($stats['failed'], Invoice\Store::FAILED) . '</td>'
            . '<td style="text-align:right">' . $cell($stats['attention'], Invoice\Store::ATTENTION) . '</td>'
            . '</tr></tbody></table>'
            . '<p class="text-muted small">'
            . AdminText::t('「已開立」與「已作廢」為近 %d 天建立的紀錄；其餘為目前的筆數。「待處理」為已開立，但帳單已退款且尚未折讓，或帳單已不是 Paid 狀態的發票。', $days)
            . ($summary['tracks'] === null ? '' : AdminText::t('%s。', Checkout::e($summary['tracks'])))
            . '</p>';
    }

    private function trades(int $days, int $since, int $now): string
    {
        $rows = $this->store->summary($since, $now);

        $html = '<h3 style="font-size:15px">' . AdminText::t('交易統計') . '</h3>';
        if ($rows === null || $rows === []) {
            return $html . '<p>' . AdminText::t('尚無交易紀錄。') . '</p>';
        }

        $html .= '<table class="table table-condensed table-striped" style="width:100%"><thead><tr>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('已入帳筆數') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('已入帳金額') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('已取號未繳筆數') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('已取號未繳金額') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('逾期未繳筆數') . '</th>'
            . '<th style="text-align:right">' . AdminText::t('退款待確認') . '</th>'
            . '</tr></thead><tbody>';

        $total = ['paidCount' => 0, 'paidAmount' => 0, 'openCount' => 0, 'openAmount' => 0, 'expiredCount' => 0, 'refundCount' => 0];
        foreach ($rows as $row) {
            foreach ($total as $key => $value) {
                $total[$key] = $value + $row[$key];
            }
            $html .= self::tradeRow(self::gatewayName($row['gateway']), $row);
        }
        $html .= self::tradeRow(AdminText::t('合計'), $total, true);
        $html .= '</tbody></table>';
        $html .= '<p class="text-muted small">'
            . AdminText::t('「已入帳」與「逾期未繳」為近 %d 天；「已取號未繳」為目前尚未逾期的 ATM、超商代碼與超商條碼；「退款待確認」為退款結果尚未確認的交易，請至綠界廠商管理後台確認。', $days)
            . '</p>';

        return $html;
    }

    /**
     * @param array{paidCount: int, paidAmount: int, openCount: int, openAmount: int, expiredCount: int, refundCount: int} $row
     */
    private static function tradeRow(string $name, array $row, bool $strong = false): string
    {
        $cells = [
            number_format($row['paidCount']),
            'NT$ ' . number_format($row['paidAmount']),
            number_format($row['openCount']),
            'NT$ ' . number_format($row['openAmount']),
            number_format($row['expiredCount']),
            number_format($row['refundCount']),
        ];

        $tag = $strong ? 'th' : 'td';
        $html = '<tr><' . $tag . '>' . Checkout::e($name) . '</' . $tag . '>';
        foreach ($cells as $cell) {
            $html .= '<' . $tag . ' style="text-align:right">' . $cell . '</' . $tag . '>';
        }

        return $html . '</tr>';
    }

    private function gateways(): string
    {
        $html = '<h3 style="font-size:15px">' . AdminText::t('已啟用的付款方式') . '</h3>';

        $notified = [];
        foreach ($this->state->recent(Callback::STATE_PREFIX, 100) as $record) {
            $notified[substr($record['name'], strlen(Callback::STATE_PREFIX))] = $record['updatedAt'];
        }

        $rows = '';
        foreach (PaymentMethod::cases() as $method) {
            $settings = ($this->settings)($method->module());
            if (!$settings instanceof Settings) {
                continue;
            }

            $environment = match (true) {
                $settings->testMode && $settings->testFullFlow => AdminText::t('測試（允許入帳）'),
                $settings->testMode => AdminText::t('測試'),
                $settings->isConfigured() => AdminText::t('正式'),
                default => AdminText::t('正式（尚未填寫金鑰）'),
            };

            $rows .= '<tr><td>' . Checkout::e($method->adminLabel()) . '</td>'
                . '<td>' . Checkout::e($environment) . '</td>'
                . '<td>' . (isset($notified[$method->module()]) ? self::time($notified[$method->module()]) : AdminText::t('尚未收到')) . '</td>'
                . '<td>' . self::flag($settings->autoQuery) . '</td>'
                . '<td>' . self::mails($settings) . '</td>'
                . '<td>' . self::flag($settings->dailyStatement) . '</td>'
                . '<td>' . ($settings->remindHours > 0 ? AdminText::t('到期前 %d 小時', $settings->remindHours) : AdminText::t('關閉')) . '</td>'
                . '<td>' . ($settings->keepMonths > 0 ? AdminText::t('%d 個月', $settings->keepMonths) : AdminText::t('永久保留')) . '</td></tr>';
        }
        if ($rows === '') {
            return $html . '<p>' . AdminText::t('尚未啟用綠界的付款方式。') . '</p>';
        }

        return $html . '<table class="table table-condensed table-striped" style="width:100%"><thead><tr>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th>' . AdminText::t('環境') . '</th>'
            . '<th>' . AdminText::t('最後收到通知') . '</th>'
            . '<th>' . AdminText::t('漏接通知時向綠界查詢') . '</th>'
            . '<th>' . AdminText::t('管理員通知信') . '</th>'
            . '<th>' . AdminText::t('每日對帳') . '</th>'
            . '<th>' . AdminText::t('繳費期限提醒') . '</th>'
            . '<th>' . AdminText::t('交易紀錄保留') . '</th>'
            . '</tr></thead><tbody>' . $rows . '</tbody></table>'
            . '<p class="text-muted small">'
            . AdminText::t('「最後收到通知」為最近一次通過檢查碼驗證並完成處理的綠界通知。有交易卻長時間沒有通知時，請確認防火牆或 WAF 是否放行綠界的通知。')
            . '</p>';
    }

    /** 已啟用的管理員通知信種類。 */
    private static function mails(Settings $settings): string
    {
        $enabled = array_keys(array_filter([
            AdminText::t('異常') => $settings->adminAlert,
            AdminText::t('信件未寄出') => $settings->mailAlert,
            AdminText::t('對帳結果') => $settings->statementAlert,
        ]));

        return $enabled === [] ? AdminText::t('關閉') : implode(AdminText::t('、'), $enabled);
    }

    private static function flag(bool $on): string
    {
        return $on ? AdminText::t('開啟') : AdminText::t('關閉');
    }

    private function statements(): string
    {
        $html = '<h3 style="font-size:15px">' . AdminText::t('每日對帳') . '</h3>';

        $runs = [];
        foreach ($this->state->recent('statement:', self::MAX_LISTED) as $record) {
            $saved = json_decode($record['value'], true);
            if (!is_array($saved) || !is_string($saved['day'] ?? null)) {
                continue;
            }

            $tries = is_int($saved['tries'] ?? null) ? $saved['tries'] : 0;
            $runs[] = '<tr><td>' . Checkout::e($saved['day']) . '</td>'
                . '<td>' . (($saved['done'] ?? false) === true ? AdminText::t('已完成') : AdminText::t('未完成（已嘗試 %d 次）', $tries)) . '</td>'
                . '<td>' . self::time($record['updatedAt']) . '</td></tr>';
        }
        if ($runs === []) {
            return $html . '<p>' . AdminText::t('尚無對帳紀錄。啟用「每日對帳」後，由 WHMCS 排程於臺灣時間每日凌晨執行。') . '</p>';
        }

        return $html . '<table class="table table-condensed table-striped" style="width:100%"><thead><tr>'
            . '<th>' . AdminText::t('最近一次執行日期') . '</th>'
            . '<th>' . AdminText::t('結果') . '</th>'
            . '<th>' . AdminText::t('更新時間') . '</th>'
            . '</tr></thead><tbody>' . implode('', $runs) . '</tbody></table>'
            . '<p class="text-muted small">' . AdminText::t('每個特店編號一列。對帳內容與差異另記於 WHMCS 的「Gateway Log」。') . '</p>';
    }

    private function records(string $title, string $prefix, string $empty, bool $named): string
    {
        $html = '<h3 style="font-size:15px">' . Checkout::e($title) . '</h3>';

        $records = $this->state->recent($prefix, self::MAX_LISTED);
        if ($records === []) {
            return $html . '<p>' . Checkout::e($empty) . '</p>';
        }

        $html .= '<table class="table table-condensed table-striped" style="width:100%"><thead><tr>'
            . '<th>' . AdminText::t('時間') . '</th>'
            . '<th>' . AdminText::t('項目') . '</th>'
            . '<th>' . AdminText::t('對象') . '</th>'
            . ($named ? '<th>' . AdminText::t('通知信') . '</th>' : '') . '</tr></thead><tbody>';
        foreach ($records as $record) {
            $rest = substr($record['name'], strlen($prefix));
            if ($named) {
                [$event, $key] = array_pad(explode(':', $rest, 2), 2, '');
                $item = self::eventTitle($event);
            } else {
                [$kind, $key] = array_pad(explode(':', $rest, 2), 2, '');
                $item = self::differenceTitle($kind);
            }

            $html .= '<tr><td>' . self::time($record['updatedAt']) . '</td>'
                . '<td>' . Checkout::e($item) . '</td>'
                . '<td>' . Checkout::e($key) . '</td>'
                . ($named ? '<td>' . ($record['value'] === Alerts::SENT ? AdminText::t('已寄出') : AdminText::t('未寄出')) . '</td>' : '') . '</tr>';
        }

        return $html . '</tbody></table>';
    }

    /** 異常事件於目前語言的顯示名稱；不是已知事件時回傳事件代號。 */
    private static function eventTitle(string $event): string
    {
        $title = Alerts::title($event);

        return match ($title) {
            '款項未入帳，需人工確認' => AdminText::t('款項未入帳，需人工確認'),
            '入帳失敗' => AdminText::t('入帳失敗'),
            '退款結果不明' => AdminText::t('退款結果不明'),
            '信件未寄出' => AdminText::t('信件未寄出'),
            '每日對帳發現差異' => AdminText::t('每日對帳發現差異'),
            '每日對帳未完成' => AdminText::t('每日對帳未完成'),
            default => $title,
        };
    }

    private static function gatewayName(string $module): string
    {
        try {
            return PaymentMethod::fromModule($module)->adminLabel();
        } catch (\Throwable) {
            return $module;
        }
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
