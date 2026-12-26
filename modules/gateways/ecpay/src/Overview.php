<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台總覽頁：各付款方式的交易統計、設定狀態、最後收到通知的時間、電子發票統計、
 * 每日對帳進度與近期的通知紀錄，另有交易紀錄、月結報表、設定精靈、設定清單與診斷報告的分頁。
 *
 * 除設定精靈的金鑰驗證外，不向綠界送出請求。除標示異常事件與對帳差異、傳送測試訊息、
 * 暫存金鑰驗證的結果外，僅讀取模組的資料表與設定。
 *
 * @see https://developers.whmcs.com/addon-modules/admin-area-output/
 */
final class Overview
{
    public const DAYS_PARAM = 'days';
    public const EXPORT_PARAM = 'export';
    public const REPORT_PARAM = 'report';
    public const SETTINGS_PARAM = 'settings';

    /** 設定清單頁的比對操作與貼入清單的欄位名稱。 */
    public const COMPARE = 'compare';
    public const LIST_FIELD = 'ecpay_list';

    /** 交易搜尋的網址參數與列出的筆數上限。 */
    public const SEARCH_PARAM = 'trade';

    /** 分頁的網址參數與各分頁的代號。 */
    public const TAB_PARAM = 'tab';
    public const TAB_SUMMARY = 'summary';
    public const TAB_GATEWAYS = 'gateways';
    public const TAB_STATEMENTS = 'statements';
    public const TAB_ALERTS = 'alerts';
    public const TAB_TRADES = 'trades';
    public const TAB_MONTHLY = 'monthly';
    public const TAB_WIZARD = 'wizard';
    public const TAB_SETTINGS = 'settings';
    public const TAB_REPORT = 'report';
    private const SEARCH_LIMIT = 20;

    /** 開啟設定精靈時，尚無結果而向綠界驗證金鑰的次數上限。 */
    private const KEY_CHECKS = 3;

    /** 設定精靈驗證金鑰時的連線與回應逾時（秒）。 */
    private const KEY_CONNECT_TIMEOUT = 3;
    private const KEY_TIMEOUT = 5;

    /** 設定清單頁的請求內容長度上限：清單經 URL 編碼後的長度。 */
    private const LIST_BODY_BYTES = 262144;

    /** 匯出的筆數上限。 */
    private const EXPORT_LIMIT = 10000;

    /** dropdown 設定與其選項，供後台語言切換時對齊已儲存的值。 */
    private const DROPDOWNS = ['Digest' => Digest::OPTIONS, 'WebhookDigest' => Digest::OPTIONS];

    private const PERIODS = [7, 30, 90];
    private const DEFAULT_DAYS = 30;
    private const MAX_LISTED = 20;

    /**
     * @param \Closure(string): ?Settings $settings 依模組名稱取得設定；未啟用時回傳 null
     * @param (\Closure(int): ?array{stats: array{queued: int, failed: int, issued: int, issuedAmount: int, void: int, attention: int}, tracks: ?string, testMode: bool})|null $invoices
     *        依統計起點取得電子發票的統計；未設定電子發票模組時回傳 null
     * @param list<string>         $rejected 已填寫但不符格式的通知設定名稱
     * @param OverviewActions|null $actions  頁面上的操作；未提供時不顯示操作按鈕
     * @param SetupGuide|null      $guide    設定精靈；未提供時不顯示基本設定的提示
     * @param list<string>         $notes    顯示於頁面上方的說明（純文字）
     */
    public function __construct(
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly \Closure $settings,
        private readonly ?\Closure $invoices = null,
        private readonly ?string $newVersion = null,
        private readonly array $rejected = [],
        private readonly ?OverviewActions $actions = null,
        private readonly ?SetupGuide $guide = null,
        private readonly array $notes = [],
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
            AdminText::alignOptions(Digest::MODULE, self::DROPDOWNS);

            return [
                'name' => AdminText::t('綠界 ECPay 總覽'),
                'description' => AdminText::t('顯示綠界金流模組的交易統計、設定狀態、電子發票統計、每日對帳進度與近期的異常事件，並可匯出交易紀錄；另於後台首頁加入摘要 widget，並可寄送每日摘要。'),
                'version' => '1.0',
                'author' => 'Kevin28576',
                'language' => 'chinese',
                'fields' => self::fields(),
            ];
        });
    }

    /**
     * 設定欄位，文字為目前的後台語言。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields(): array
    {
        // 依序對應 Digest::OPTIONS 的各個選項。
        $digest = [
            AdminText::t('不寄送'),
            AdminText::t('每日寄送'),
            AdminText::t('僅於有待處理事項時寄送'),
        ];

        return [
            AdminText::SETTING => [
                'FriendlyName' => AdminText::t('後台語言'),
                'Type' => 'dropdown',
                'Options' => AdminText::OPTIONS,
                'Default' => '繁體中文',
                'Description' => AdminText::t('總覽頁、後台首頁 widget 與此設定頁的顯示語言，儲存後套用。每日摘要信與月結報表信維持繁體中文。'),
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
            MonthlyNotice::MAIL_SETTING => [
                'FriendlyName' => AdminText::t('月結報表信'),
                'Type' => 'yesno',
                'Description' => AdminText::t('每月寄送一封上個月的月結報表給接收系統通知的管理員：各付款方式的入帳與退款，以及信用卡撥款的累計。於每月 1 日至 %d 日之間、「摘要的寄送時刻」之後第一次執行的 WHMCS 排程寄送；該期間排程皆未執行時當月不補寄，寄送失敗時不重試。未勾選時不寄送。', MonthlyNotice::SEND_DAYS),
            ],
            Webhook::URL_SETTING => [
                'FriendlyName' => AdminText::t('Webhook 網址'),
                'Type' => 'password',
                'Size' => '60',
                'Description' => AdminText::t('選填。Discord 或 Slack 的 Incoming Webhook 網址，僅接受 discord.com 與 hooks.slack.com 的 HTTPS 網址。填寫後，下列已勾選的項目另傳送至該頻道，不經由 WHMCS 的郵件設定。網址內含權杖，請勿公開。'),
            ],
            Webhook::TOKEN_SETTING => [
                'FriendlyName' => 'Telegram Bot Token',
                'Type' => 'password',
                'Size' => '60',
                'Description' => AdminText::t('選填。由 @BotFather 取得的 Bot Token。與「Telegram Chat ID」皆填寫後，下列「Webhook：」的各個項目另傳送至該聊天，可與「Webhook 網址」同時使用。Token 請勿公開。'),
            ],
            Webhook::CHAT_SETTING => [
                'FriendlyName' => 'Telegram Chat ID',
                'Type' => 'text',
                'Size' => '30',
                'Description' => AdminText::t('接收通知的聊天、群組或頻道的 Chat ID（數字，群組與頻道為負數），或以 @ 開頭的公開頻道名稱。Bot 須已加入該群組或頻道。'),
            ],
            Webhook::CUSTOM_URL_SETTING => [
                'FriendlyName' => AdminText::t('自訂 Webhook 網址'),
                'Type' => 'password',
                'Size' => '60',
                'Description' => AdminText::t('選填。HTTPS 的網域名稱網址，使用預設連接埠。填寫後，下列「Webhook：」的各個項目另以 JSON 格式 POST 至該網址，可與其他對象同時使用。內容含 source、id、category、subject、text、timestamp、occurred 與 attempt 欄位。'),
            ],
            Webhook::CUSTOM_SECRET_SETTING => [
                'FriendlyName' => AdminText::t('自訂 Webhook 簽章金鑰'),
                'Type' => 'password',
                'Size' => '60',
                'Description' => AdminText::t('選填，16 至 128 個英數字或符號。填寫後，請求附上 X-Ecpay-Signature 標頭，內容為 sha256= 加上以此金鑰對請求內容計算的 HMAC-SHA256（十六進位）。接收端應驗證簽章，並拒絕 timestamp 過舊的請求。'),
            ],
            Webhook::RETRY_SETTING => [
                'FriendlyName' => AdminText::t('自訂 Webhook：失敗時重送'),
                'Type' => 'yesno',
                'Description' => AdminText::t('自訂 Webhook 未回覆 2xx 時，由之後的 WHMCS 排程重送，至多 5 次，與前一次傳送的間隔至少為 5 分鐘、30 分鐘、2 小時、6 小時與 24 小時。重送的請求 id 與 occurred 不變，attempt 遞增；同一則通知可能送達多次，接收端應以 id 排除重複。待重送的通知內容暫存於模組的狀態紀錄表，測試訊息不重送。未勾選時不重送。'),
            ],
            Webhook::PAYMENT => [
                'FriendlyName' => AdminText::t('Webhook：款項異常'),
                'Type' => 'yesno',
                'Description' => AdminText::t('綠界已收款但未入帳、入帳失敗、退款結果不明時傳送。與各付款方式的「異常時通知管理員」互不影響。'),
            ],
            Webhook::MAIL => [
                'FriendlyName' => AdminText::t('Webhook：信件未寄出'),
                'Type' => 'yesno',
                'Description' => AdminText::t('寄給客戶的繳費資訊、繳費期限提醒或取號逾期通知未能寄出時傳送。'),
            ],
            Webhook::STATEMENT => [
                'FriendlyName' => AdminText::t('Webhook：對帳結果'),
                'Type' => 'yesno',
                'Description' => AdminText::t('每日對帳或信用卡撥款對帳發現差異、無法完成時傳送。'),
            ],
            Webhook::INVOICE => [
                'FriendlyName' => AdminText::t('Webhook：電子發票'),
                'Type' => 'yesno',
                'Description' => AdminText::t('發票開立失敗、退款後未能自動處理、字軌存量低於門檻時傳送。與電子發票模組的通知信設定互不影響。'),
            ],
            PaidNotice::SETTING => [
                'FriendlyName' => AdminText::t('Webhook：入帳通知'),
                'Type' => 'yesno',
                'Description' => AdminText::t(
                    '款項入帳後，將帳單編號、付款方式與金額傳送至 Webhook，不含客戶資料。由 WHMCS 排程傳送，每次最多 %d 則，不計入事件通知的每小時上限。啟用之前入帳的交易不傳送。未勾選時不傳送。',
                    PaidNotice::MAX_PER_RUN
                ),
            ],
            PaidNotice::MIN_SETTING => [
                'FriendlyName' => AdminText::t('入帳通知的金額門檻'),
                'Type' => 'text',
                'Size' => '10',
                'Default' => '',
                'Description' => AdminText::t('選填。僅傳送金額達此數值（新臺幣）的入帳通知；未填寫或格式不符時全部傳送。'),
            ],
            'WebhookDigest' => [
                'FriendlyName' => AdminText::t('Webhook：每日摘要'),
                'Type' => 'dropdown',
                'Options' => implode(',', $digest),
                'Default' => $digest[0],
                'Description' => AdminText::t('將每日摘要傳送至 Webhook，時刻同「摘要的寄送時刻」。與「每日摘要信」互不影響。事件通知每小時上限 %d 則，每日摘要不計入。', Webhook::MAX_PER_HOUR),
            ],
            MonthlyNotice::WEBHOOK_SETTING => [
                'FriendlyName' => AdminText::t('Webhook：月結報表'),
                'Type' => 'yesno',
                'Description' => AdminText::t('將每月的月結報表傳送至 Webhook，傳送的時間同「月結報表信」。與「月結報表信」互不影響，不計入事件通知的每小時上限。未勾選時不傳送。'),
            ],
            Heartbeat::URL_SETTING => [
                'FriendlyName' => AdminText::t('排程心跳網址'),
                'Type' => 'password',
                'Size' => '60',
                'Description' => AdminText::t('選填。WHMCS 排程每次執行完畢後以 GET 連線至此網址一次（間隔至少 4 分鐘），供外部監控服務於排程停擺時告警。僅接受 HTTPS 的網域名稱網址，請求不含任何資料。未填寫時不連線。'),
            ],
            UpdateCheck::SETTING => [
                'FriendlyName' => AdminText::t('新版本提醒'),
                'Type' => 'yesno',
                'Description' => AdminText::t('每日向 GitHub 查詢一次本模組的最新發布版本，有新版本時顯示於總覽頁。請求不含站台、特店或交易資料。未勾選時不連線。'),
            ],
            Operators::SETTING => Operators::field(AdminText::t('總覽頁的操作（標示異常事件與對帳差異、傳送測試訊息、測試通知網址、檢查對外連線、於交易紀錄分頁重寄繳費資訊），以及後台帳單頁交易紀錄的向綠界查詢與重寄繳費資訊')),
        ];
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
            AdminText::alignOptions(Digest::MODULE, self::DROPDOWNS);
        });
    }

    /**
     * addon 模組輸出函式的進入點。
     *
     * @param array<string, mixed> $vars
     * @param array<mixed>         $query
     * @param array<mixed>         $post
     * @param string               $raw   原始的請求內容
     */
    public static function render(array $vars, array $query, int $now, array $post = [], string $raw = ''): string
    {
        return AdminText::with(
            self::language($vars[AdminText::SETTING] ?? null),
            static fn (): string => self::page($vars, $query, $now, self::posted($query, $post, $raw))
        );
    }

    /**
     * 表單送出的欄位。設定清單頁的欄位含整份清單，長度上限另計。
     *
     * @param array<mixed> $query
     * @param array<mixed> $post
     *
     * @return array<string, string>
     */
    private static function posted(array $query, array $post, string $raw): array
    {
        if (($query[self::SETTINGS_PARAM] ?? null) === '1') {
            $fields = FormBody::parse($raw, self::LIST_BODY_BYTES, self::LIST_BODY_BYTES);
            if ($fields !== null) {
                return $fields;
            }
        }

        return Invoice\Module::posted($post, $raw);
    }

    /**
     * 匯出交易紀錄或月結報表。網址未要求匯出時回傳 null。
     *
     * @param array<mixed> $query
     *
     * @return array{name: string, content: string}|null
     */
    public static function export(array $query, int $now): ?array
    {
        $kind = $query[self::EXPORT_PARAM] ?? null;
        $monthly = ($query[MonthlyReport::PARAM] ?? null) === '1';
        if ($kind !== 'csv' && !($monthly && $kind === MonthlyReport::FUNDING_EXPORT)) {
            return null;
        }

        return AdminText::with(self::language(null), static function () use ($query, $now, $monthly, $kind): array {
            if (!$monthly) {
                return self::csv($query, $now);
            }

            $report = new MonthlyReport(TradeStore::fromWhmcs(), StateStore::fromWhmcs());

            return $kind === 'csv' ? $report->csv($query, $now) : $report->fundingCsv($query, $now);
        });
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
     * @param array<mixed> $post  表單送出的欄位
     */
    public function html(string $moduleLink, array $query, int $now, array $post = []): string
    {
        $days = self::days($query[self::DAYS_PARAM] ?? null);
        $since = $now - $days * 86400;
        $notice = $this->actions?->handle($post, $now);
        $tab = self::tab($query[self::TAB_PARAM] ?? null);
        $action = self::actionLink($moduleLink, $days);
        $back = static fn (string $id): string => $action === '' ? '' : $action . '&' . self::TAB_PARAM . '=' . $id;

        return '<div class="ecpay-overview">'
            . self::notice($notice)
            . $this->notes()
            . self::tabs($moduleLink, $tab, true)
            . AdminUi::panes([
                self::TAB_SUMMARY => $this->update()
                    . $this->rejected()
                    . $this->setup($moduleLink, $now)
                    . $this->summary($moduleLink, $days, $now)
                    . $this->search($moduleLink, $days, $query, $now)
                    . $this->trades($moduleLink, $days, $since, $now)
                    . $this->tools($moduleLink, $days, $now)
                    . $this->invoices($days, $since),
                self::TAB_GATEWAYS => $this->gateways(),
                self::TAB_STATEMENTS => $this->statements() . $this->funding() . $this->differences($back(self::TAB_STATEMENTS), $now),
                self::TAB_ALERTS => $this->alerts($back(self::TAB_ALERTS), $now),
            ], $tab)
            . '<p>'
            . AdminText::t('時間為臺灣時間。統計來自模組的交易紀錄表，已依「交易紀錄保留月數」刪除的紀錄不計入。異常事件與對帳差異保留 60 天。')
            . ($this->actions === null ? '' : AdminText::t('標示為已處理的異常事件與對帳差異不再計入後台首頁摘要與每日摘要的待處理事項，同一事件或差異不重複通知。'))
            . '</p>'
            . '</div>';
    }

    /**
     * 操作結果的訊息。
     *
     * @param array{ok: bool, message: string, lines?: list<string>}|null $notice
     */
    public static function notice(?array $notice): string
    {
        if ($notice === null) {
            return '';
        }

        $lines = '';
        foreach ($notice['lines'] ?? [] as $line) {
            $lines .= '<li>' . Checkout::e($line) . '</li>';
        }

        return AdminUi::box(
            $notice['ok'] ? AdminUi::SUCCESS : AdminUi::ERROR,
            '',
            Checkout::e($notice['message']) . ($lines === '' ? '' : '<ul style="margin:6px 0 0">' . $lines . '</ul>')
        );
    }

    /**
     * 分頁列。總覽頁的四個分頁於同一頁切換，其餘為連結。
     *
     * @param bool $inPage 是否為總覽頁；否則四個分頁亦為連結
     */
    public static function tabs(string $moduleLink, string $active, bool $inPage): string
    {
        if ($moduleLink === '' && !$inPage) {
            return '';
        }

        $tabs = [];
        $titles = [
            self::TAB_SUMMARY => AdminText::t('總覽'),
            self::TAB_GATEWAYS => AdminText::t('付款方式'),
            self::TAB_STATEMENTS => AdminText::t('對帳'),
            self::TAB_ALERTS => AdminText::t('異常事件'),
        ];
        foreach ($titles as $id => $title) {
            $tabs[] = $inPage
                ? ['id' => $id, 'title' => $title]
                : ['id' => $id, 'title' => $title, 'href' => $moduleLink . ($id === self::TAB_SUMMARY ? '' : '&' . self::TAB_PARAM . '=' . $id)];
        }
        if ($moduleLink !== '') {
            $tabs[] = ['id' => self::TAB_TRADES, 'title' => AdminText::t('交易紀錄'), 'href' => TradeList::link($moduleLink)];
            $tabs[] = ['id' => self::TAB_MONTHLY, 'title' => AdminText::t('月結報表'), 'href' => MonthlyReport::link($moduleLink)];
            $tabs[] = ['id' => self::TAB_WIZARD, 'title' => AdminText::t('設定精靈'), 'href' => $moduleLink . '&' . SetupGuide::PARAM . '=1'];
            $tabs[] = ['id' => self::TAB_SETTINGS, 'title' => AdminText::t('設定清單'), 'href' => $moduleLink . '&' . self::SETTINGS_PARAM . '=1'];
            $tabs[] = ['id' => self::TAB_REPORT, 'title' => AdminText::t('診斷報告'), 'href' => $moduleLink . '&' . self::REPORT_PARAM . '=1'];
        }

        return AdminUi::tabs($tabs, $active);
    }

    /**
     * 交易紀錄、月結報表、設定精靈、設定清單與診斷報告的頁面外框：分頁列與單一分頁的內容。
     *
     * @param string $body  分頁的內容（HTML）
     * @param string $above 顯示於分頁列上方的訊息（HTML）
     */
    public static function frame(string $moduleLink, string $active, string $body, string $above = ''): string
    {
        return '<div class="ecpay-overview">' . $above . self::tabs($moduleLink, $active, false) . AdminUi::pane($body) . '</div>';
    }

    /** 網址指定的分頁；未指定或不是總覽頁的分頁時為「總覽」。 */
    private static function tab(mixed $value): string
    {
        return in_array($value, [self::TAB_GATEWAYS, self::TAB_STATEMENTS, self::TAB_ALERTS], true) ? $value : self::TAB_SUMMARY;
    }

    /** 對帳差異種類的顯示名稱；不是已知種類時回傳種類代號。 */
    public static function differenceTitle(string $kind): string
    {
        return match ($kind) {
            'unbooked' => AdminText::t('綠界已付款、WHMCS 未入帳'),
            'unknown' => AdminText::t('綠界已付款、模組沒有紀錄'),
            'absent' => AdminText::t('WHMCS 已入帳、綠界對帳檔沒有'),
            'amount' => AdminText::t('金額不符'),
            'fund-amount' => AdminText::t('撥款檔的交易金額不符'),
            'fund-unbooked' => AdminText::t('綠界已撥款、WHMCS 未入帳'),
            'fund-refund' => AdminText::t('綠界有退款、WHMCS 沒有退款交易'),
            default => $kind,
        };
    }

    /** 總覽頁的語言。未取得設定值時讀取 addon 模組的設定。 */
    private static function language(mixed $setting): string
    {
        return is_string($setting) ? AdminText::locale($setting) : AdminText::forAddon(Digest::MODULE);
    }

    /**
     * @param array<string, mixed>  $vars
     * @param array<mixed>          $query
     * @param array<string, string> $post
     */
    private static function page(array $vars, array $query, int $now, array $post): string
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

            $params = static function (string $module) use ($active): ?array {
                if (!function_exists('getGatewayVariables')) {
                    return null;
                }
                if ($active !== null && !in_array($module, $active, true)) {
                    return null;
                }

                $params = getGatewayVariables($module);

                return is_array($params) && !empty($params['type']) ? $params : null;
            };
            $settings = static function (string $module) use ($params): ?Settings {
                $values = $params($module);

                return $values === null ? null : Settings::fromParams(PaymentMethod::fromModule($module), $values);
            };

            $link = is_string($vars['modulelink'] ?? null) ? $vars['modulelink'] : '';

            $state = StateStore::fromWhmcs();
            $newVersion = UpdateCheck::enabled($vars[UpdateCheck::SETTING] ?? null)
                ? (new UpdateCheck($state, new CurlHttpClient()))->newer()
                : null;

            $values = Digest::values();
            $root = rtrim(defined('ROOTDIR') ? (string) constant('ROOTDIR') : dirname(__DIR__, 4), '/\\');
            if (($query[self::REPORT_PARAM] ?? null) === '1') {
                $pdo = \WHMCS\Database\Capsule::connection()->getPdo();

                return self::report((new Diagnostics($pdo, $state, $settings, $values, $root))->report($now), $link);
            }

            if (($query[MonthlyReport::PARAM] ?? null) === '1') {
                return self::frame(
                    $link,
                    self::TAB_MONTHLY,
                    (new MonthlyReport($store, $state, MonthlyReport::keepMonths($settings)))->html($link, $query, $now)
                );
            }

            $operators = Operators::fromWhmcs($values[Operators::SETTING] ?? '');
            $permitted = $operators->allowed();
            $notes = array_values(array_filter([$operators->warning(), $permitted ? '' : Operators::denied()]));
            $sessionId = (string) session_id();
            $adminId = is_scalar($_SESSION['adminid'] ?? null) ? (string) $_SESSION['adminid'] : '';
            $sessionKey = $sessionId === '' || $adminId === '' ? '' : $sessionId . '|' . $adminId;
            $whmcsToken = function_exists('generate_token') ? generate_token('plain') : '';
            $whmcsToken = is_string($whmcsToken) ? $whmcsToken : '';

            if (($query[TradeList::PARAM] ?? null) === '1') {
                $resend = new InfoResend(
                    $store,
                    static function (string $module) use ($params): ?array {
                        $gateway = $params($module);

                        return $gateway === null ? null : [
                            'settings' => Settings::fromParams(PaymentMethod::fromModule($module), $gateway),
                            'ledger' => new WhmcsLedger($module, (string) ($gateway['name'] ?? $module)),
                        ];
                    },
                    new WhmcsMailer(),
                    $state
                );
                $actions = new OverviewActions($state, $sessionKey, $whmcsToken, null, null, null, $permitted, $resend);
                $notice = $actions->handle($post, $now);

                return self::frame(
                    $link,
                    self::TAB_TRADES,
                    (new TradeList($store))->html($link, $query, $now, $actions, $resend),
                    self::notice($notice) . self::noteBoxes($notes)
                );
            }

            $wizard = ($query[SetupGuide::PARAM] ?? null) === '1';
            $guide = self::guide($store, $state, $settings, $values, $root, $now, $wizard);
            $actions = new OverviewActions(
                $state,
                $sessionKey,
                $whmcsToken,
                static fn (): ?Webhook => Webhook::fromValues($values),
                static fn (): array => $guide->endpoints(),
                new NotifyProbe(new CurlHttpClient(NotifyProbe::CONNECT_TIMEOUT, NotifyProbe::TIMEOUT)),
                $permitted,
                null,
                static fn (): array => $guide->targets(),
                new ReachCheck()
            );

            if ($wizard) {
                $notice = $actions->handle($post, $now);

                return $guide->html($link, $query[SetupGuide::STEP_PARAM] ?? null, $now, $actions, $notice, $notes);
            }

            $rejected = Webhook::rejected($values);
            $heartbeat = trim($values[Heartbeat::URL_SETTING] ?? '');
            if ($heartbeat !== '' && !Heartbeat::valid($heartbeat)) {
                $rejected[] = Heartbeat::URL_SETTING;
            }

            if (($query[self::SETTINGS_PARAM] ?? null) === '1') {
                $invoice = Invoice\Config::values(\WHMCS\Database\Capsule::connection()->getPdo());

                return self::settingsPage(self::settingsList($params, $values, $invoice), $actions, $link, $post, $now);
            }

            return (new self($store, $state, $settings, self::invoiceSummary(...), $newVersion, $rejected, $actions, $guide, $notes))
                ->html($link, $query, $now, $post);
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity('ECPay overview: ' . get_class($e));
            }

            return AdminUi::box(AdminUi::ERROR, '', AdminText::t('無法讀取資料，請查看 WHMCS 的 Activity Log。'));
        }
    }

    /**
     * 設定精靈。
     *
     * @param \Closure(string): ?Settings $settings 依模組名稱取得設定；未啟用時回傳 null
     * @param array<string, string>      $values   總覽 addon 模組的設定值
     * @param bool                       $verify   尚無金鑰驗證的結果時是否向綠界驗證
     */
    private static function guide(
        TradeStore $store,
        StateStore $state,
        \Closure $settings,
        array $values,
        string $root,
        int $now,
        bool $verify
    ): SetupGuide {
        try {
            $table = $store->tableState();
        } catch (\Throwable) {
            $table = '';
        }

        try {
            $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
            $invoice = Invoice\Config::values($pdo) === [] ? null : Invoice\Config::fromWhmcs($pdo);
        } catch (\Throwable) {
            $invoice = null;
        }

        $keys = (new KeyCheck($state, new EcpayApi(new CurlHttpClient(self::KEY_CONNECT_TIMEOUT, self::KEY_TIMEOUT))))
            ->limited($now, $verify && function_exists('curl_init') ? self::KEY_CHECKS : 0);

        $paid = static fn (): ?array => $store->latestPaid(Settings::publicTestMerchants());

        return new SetupGuide($settings, $state, $values, $invoice, $root, $table, $keys, null, $paid);
    }

    /**
     * @param array<mixed> $query
     *
     * @return array{name: string, content: string}
     */
    private static function csv(array $query, int $now): array
    {
        $store = TradeStore::fromWhmcs();
        $listed = ($query[TradeList::PARAM] ?? null) === '1';
        $filter = TradeList::filter($query);
        $days = $listed ? $filter['days'] : self::days($query[self::DAYS_PARAM] ?? null);
        $trades = $listed
            ? (new TradeList($store))->rows($query, $now, self::EXPORT_LIMIT)
            : $store->exportRows($now - $days * 86400, self::EXPORT_LIMIT);

        $rows = [];
        foreach ($trades as $trade) {
            $rows[] = [
                $trade['merchantTradeNo'],
                $trade['tradeNo'],
                $trade['invoiceId'],
                self::gatewayName($trade['gateway']),
                $trade['merchantId'],
                $trade['amount'],
                BaseAmount::parse($trade['base'])?->label() ?? '',
                $trade['paymentType'],
                self::status($trade['status']),
                self::time($trade['createdAt']),
                $trade['paidAt'] === null ? '' : self::time($trade['paidAt']),
                $trade['expireAt'] === null ? '' : self::time($trade['expireAt']),
            ];
        }

        return [
            'name' => 'ecpay-trades-' . ($listed && $filter['status'] !== TradeStore::LIST_ALL ? $filter['status'] . '-' : '')
                . $days . 'd-' . str_replace(['/', ' ', ':'], ['', '-', ''], self::time($now)) . '.csv',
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

    /** 頁面上方的說明。 */
    private function notes(): string
    {
        return self::noteBoxes($this->notes);
    }

    /**
     * 顯示於頁面上方的說明。
     *
     * @param list<string> $notes
     */
    public static function noteBoxes(array $notes): string
    {
        $html = '';
        foreach ($notes as $note) {
            $html .= AdminUi::box(AdminUi::INFO, '', Checkout::e($note));
        }

        return $html;
    }

    /** 已知有較新的版本時顯示提示。 */
    private function update(): string
    {
        if ($this->newVersion === null) {
            return '';
        }

        return AdminUi::box(
            AdminUi::INFO,
            '',
            AdminText::t('本模組已發布新版本 %1$s，目前安裝的版本為 %2$s。', $this->newVersion, UpdateCheck::VERSION)
            . ' <a href="' . Checkout::e(UpdateCheck::releaseUrl($this->newVersion)) . '" target="_blank" rel="noopener noreferrer">'
            . AdminText::t('查看發布內容') . '</a>'
        );
    }

    /** 已填寫的通知設定不符格式時顯示提示。 */
    private function rejected(): string
    {
        $html = '';
        foreach ($this->rejected as $setting) {
            $message = match ($setting) {
                Webhook::URL_SETTING => AdminText::t('「Webhook 網址」不是 Discord 或 Slack 的 Incoming Webhook 網址，通知不會傳送。請至 Addon Modules 的設定修正。'),
                Webhook::CUSTOM_URL_SETTING => AdminText::t('「自訂 Webhook 網址」不是 HTTPS 的網域名稱網址，或「自訂 Webhook 簽章金鑰」不符格式，通知不會傳送至該網址。請至 Addon Modules 的設定修正。'),
                Webhook::TOKEN_SETTING => AdminText::t('「Telegram Bot Token」或「Telegram Chat ID」未填寫或格式不符，通知不會傳送至 Telegram。請至 Addon Modules 的設定修正。'),
                Heartbeat::URL_SETTING => AdminText::t('「排程心跳網址」不是 HTTPS 的網域名稱網址，心跳不會傳送。請至 Addon Modules 的設定修正。'),
                default => '',
            };
            if ($message !== '') {
                $html .= AdminUi::box(AdminUi::INFO, '', $message);
            }
        }

        return $html;
    }

    /** 基本設定尚未完成時，提示開啟設定精靈。 */
    private function setup(string $moduleLink, int $now): string
    {
        if ($this->guide === null || $moduleLink === '') {
            return '';
        }

        try {
            $pending = $this->guide->pending($now);
            $started = $this->guide->started();
        } catch (\Throwable) {
            return '';
        }
        if ($pending === 0) {
            return '';
        }

        return AdminUi::box(
            AdminUi::INFO,
            $started ? AdminText::t('基本設定尚有 %d 項未完成', $pending) : AdminText::t('尚未完成初次設定'),
            ($started ? '' : AdminText::t('設定精靈依序列出安裝至上線的各個步驟。') . ' ')
            . '<a href="' . Checkout::e($moduleLink . '&' . SetupGuide::PARAM . '=1') . '">' . AdminText::t('開啟設定精靈') . '</a>'
        );
    }

    /**
     * 交易搜尋的表單與結果。
     *
     * @param array<mixed> $query
     */
    private function search(string $moduleLink, int $days, array $query, int $now): string
    {
        if ($moduleLink === '') {
            return '';
        }

        $raw = $query[self::SEARCH_PARAM] ?? null;
        $given = '';
        $blank = false;
        if (is_string($raw) && strlen($raw) <= 64) {
            $given = trim($raw);
            $blank = $given === '';
        }
        $term = ltrim($given, '#');

        [$path, $queryString] = array_pad(explode('?', $moduleLink, 2), 2, '');
        parse_str($queryString, $params);
        unset($params[self::SEARCH_PARAM], $params[self::DAYS_PARAM]);
        if ($days !== self::DEFAULT_DAYS) {
            $params[self::DAYS_PARAM] = (string) $days;
        }
        $hidden = '';
        foreach ($params as $name => $value) {
            if (is_string($value)) {
                $hidden .= '<input type="hidden" name="' . Checkout::e((string) $name) . '" value="' . Checkout::e($value) . '">';
            }
        }

        $html = '<form method="get" action="' . Checkout::e($path) . '">' . $hidden
            . AdminUi::FORM_OPEN
            . AdminUi::row([[
                AdminText::t('交易搜尋'),
                '<input type="text" id="ecpay-search" name="' . self::SEARCH_PARAM . '" value="' . Checkout::e($given) . '" maxlength="64"'
                . ' class="form-control input-300 input-inline" placeholder="'
                . Checkout::e(AdminText::t('特店交易編號、綠界交易編號或帳單編號')) . '">'
                . ' <input type="submit" class="btn btn-default" value="' . Checkout::e(AdminText::t('搜尋')) . '">',
            ]])
            . AdminUi::FORM_CLOSE
            . '</form>';

        if ($raw === null || $blank) {
            return $html;
        }
        if (preg_match('/\A[0-9A-Za-z]{1,' . TradeStore::SEARCH_MAX . '}\z/', $term) !== 1) {
            return $html . AdminUi::box(
                AdminUi::INFO,
                '',
                AdminText::t('請輸入完整的特店交易編號、綠界交易編號或帳單編號（英數字，至多 %d 碼）。', TradeStore::SEARCH_MAX)
            );
        }

        $trades = $this->store->search($term, self::SEARCH_LIMIT + 1);
        $html .= '<h2>' . AdminText::t('搜尋結果：%s', Checkout::e($term)) . '</h2>';
        if ($trades === []) {
            return $html . '<p>' . AdminText::t('找不到符合的交易。') . '</p><p>'
                . AdminText::t('搜尋範圍為模組的交易紀錄表，編號須完整相符；已依「交易紀錄保留月數」刪除的紀錄不在範圍內。') . '</p>';
        }

        $more = count($trades) > self::SEARCH_LIMIT;
        $trades = array_slice($trades, 0, self::SEARCH_LIMIT);
        $statuses = $this->store->invoiceStatuses(array_map(static fn (array $trade): int => $trade['invoiceId'], $trades));

        return $html . TradeList::table($trades, $statuses, $now)
            . '<p>'
            . ($more ? AdminText::t('符合的交易超過 %1$d 筆，僅列出最近建立的 %1$d 筆。', self::SEARCH_LIMIT) : '')
            . AdminText::t('帳單下方為 WHMCS 的帳單狀態。向綠界查詢、重寄繳費資訊與退款於該帳單的頁面操作。')
            . '</p>';
    }

    /** 排程最後執行的時間、心跳的結果與統計期間；排程久未執行時另顯示提示。 */
    private function summary(string $moduleLink, int $days, int $now): string
    {
        $ran = Heartbeat::lastRun($this->state);
        $beat = Heartbeat::lastBeat($this->state);

        $warning = $ran !== null && $now - $ran > Heartbeat::STALE_SECONDS
            ? AdminUi::box(
                AdminUi::ERROR,
                AdminText::t('WHMCS 排程已超過 %d 小時未執行', intdiv(Heartbeat::STALE_SECONDS, 3600)),
                AdminText::t('排程恢復前，排程查詢、繳費期限提醒、每日對帳與各項通知不會執行，請確認主機的 cron 設定。')
            )
            : '';

        $status = [[AdminText::t('WHMCS 排程最後執行'), $ran === null ? AdminText::t('尚無紀錄') : self::time($ran)]];
        $queued = Webhook::pending($this->state);
        if ($queued['count'] > 0 && $queued['oldest'] !== null) {
            $status[] = [
                AdminText::t('自訂 Webhook 待重送'),
                AdminText::t('%1$d 則（最早一則 %2$s）', $queued['count'], self::time($queued['oldest'])),
            ];
        }
        if ($beat !== null) {
            $status[] = [
                AdminText::t('心跳最後傳送'),
                AdminText::t('%1$s（%2$s）', self::time($beat['at']), $beat['ok'] ? AdminText::t('成功') : AdminText::t('失敗')),
            ];
        }

        $links = [];
        foreach (self::PERIODS as $period) {
            $label = AdminText::t('近 %d 天', $period);
            $links[] = $period === $days || $moduleLink === ''
                ? ($period === $days ? '<strong>' . $label . '</strong>' : $label)
                : '<a href="' . Checkout::e($moduleLink . '&' . self::DAYS_PARAM . '=' . $period) . '">' . $label . '</a>';
        }

        $rows = '';
        foreach (array_chunk($status, 2) as $pair) {
            $rows .= AdminUi::row($pair);
        }

        return $warning
            . AdminUi::FORM_OPEN
            . $rows
            . AdminUi::row([[AdminText::t('統計期間'), implode(' | ', $links)]])
            . AdminUi::FORM_CLOSE;
    }

    /** 診斷報告的頁面。 */
    private static function report(string $text, string $moduleLink): string
    {
        return self::frame(
            $moduleLink,
            self::TAB_REPORT,
            '<p>' . AdminText::t('回報問題時請附上以下內容。報告不含特店編號、金鑰、網址與客戶資料。') . '</p>'
            . '<textarea class="form-control" rows="28" readonly onclick="this.select()" style="font-family:monospace;font-size:12px">'
            . Checkout::e($text) . '</textarea>'
        );
    }

    /**
     * 各模組的設定清單。
     *
     * @param \Closure(string): ?array<mixed> $params   依模組名稱取得付款方式的設定值；未啟用時回傳 null
     * @param array<string, string>           $overview 總覽 addon 模組的設定值
     * @param array<string, string>           $invoice  電子發票 addon 模組的設定值；未啟用時為空陣列
     */
    private static function settingsList(\Closure $params, array $overview, array $invoice): SettingsList
    {
        $titles = [
            Digest::MODULE => AdminText::t('綠界 ECPay 總覽'),
            Invoice\Config::MODULE => AdminText::t('綠界 ECPay 電子發票'),
        ];

        $sections = [];
        foreach (PaymentMethod::cases() as $method) {
            $titles[$method->module()] = $method->adminLabel();
            $values = $params($method->module());
            if ($values === null) {
                continue;
            }

            $sections[] = [
                'name' => $method->module(),
                'title' => $method->adminLabel(),
                'fields' => [
                    SettingsList::VISIBLE => ['FriendlyName' => 'Show on Order Form', 'Type' => 'yesno'],
                    SettingsList::CONVERT => ['FriendlyName' => 'Convert To For Processing', 'Type' => 'text'],
                ] + Gateway::fields($method),
                'values' => [
                    SettingsList::VISIBLE => $values['visible'] ?? '',
                    SettingsList::CONVERT => $values['convertto'] ?? '',
                ] + $values,
            ];
        }

        $sections[] = [
            'name' => Digest::MODULE,
            'title' => $titles[Digest::MODULE],
            'fields' => self::fields(),
            'values' => $overview,
            'options' => self::DROPDOWNS,
        ];
        if ($invoice !== []) {
            // 零稅率原因以設定值開頭的代碼為準。
            $invoice['ZeroTaxReason'] = Invoice\Config::zeroTaxOption($invoice['ZeroTaxReason'] ?? null);
            $sections[] = [
                'name' => Invoice\Config::MODULE,
                'title' => $titles[Invoice\Config::MODULE],
                'fields' => Invoice\Module::fields(),
                'values' => $invoice,
                'options' => Invoice\Module::dropdowns(),
            ];
        }

        return new SettingsList($sections, $titles);
    }

    /**
     * 設定清單的頁面：本站的清單，以及與另一站清單的比對。
     *
     * @param array<string, string> $post
     */
    private static function settingsPage(SettingsList $list, OverviewActions $actions, string $moduleLink, array $post, int $now): string
    {
        $pasted = $post[self::LIST_FIELD] ?? '';
        if (strlen($pasted) > SettingsList::MAX_BYTES) {
            $pasted = '';
        }

        $result = ($post[OverviewActions::ACTION] ?? null) === self::COMPARE
            ? self::comparison($list, $actions, $post, $now)
            : '';

        $fields = $actions->fields($now);
        $style = 'font-family:monospace;font-size:12px';
        $form = $moduleLink === '' || $fields === ''
            ? ''
            : '<h2>' . AdminText::t('與另一站的清單比對') . '</h2>'
                . '<p>' . AdminText::t('將另一站的設定清單貼入後比對。比對僅列出差異，不變更任何設定，貼入的內容不儲存。「測試模式」等兩站原本即不同的設定亦會列出。') . '</p>'
                . '<form method="post" action="' . Checkout::e($moduleLink . '&' . self::SETTINGS_PARAM . '=1') . '">'
                . '<input type="hidden" name="' . OverviewActions::ACTION . '" value="' . self::COMPARE . '">' . $fields
                . '<textarea class="form-control" name="' . self::LIST_FIELD . '" rows="10" style="' . $style . '">'
                . Checkout::e($pasted) . '</textarea>'
                . AdminUi::buttons('<input type="submit" class="btn btn-primary" value="' . AdminText::t('比對') . '">')
                . '</form>';

        return self::frame(
            $moduleLink,
            self::TAB_SETTINGS,
            '<p>' . AdminText::t('列出各付款方式、總覽與電子發票模組的設定，供兩個站台之間比對，例如測試站與正式站。清單不含特店編號、金鑰與商家檢查碼；密碼欄位、網址、IP 與通知對象僅列出是否已填寫。') . '</p>'
            . '<textarea class="form-control" rows="16" readonly onclick="this.select()" style="' . $style . '">'
            . Checkout::e($list->export($now)) . '</textarea>'
            . $form
            . $result
        );
    }

    /**
     * 比對的結果。
     *
     * @param array<string, string> $post
     */
    private static function comparison(SettingsList $list, OverviewActions $actions, array $post, int $now): string
    {
        $alert = static fn (string $class, string $message): string
            => AdminUi::box($class, '', Checkout::e($message));

        if (!$actions->verified($post, $now)) {
            return $alert(AdminUi::ERROR, AdminText::t('頁面已逾時，請重新整理後再試。'));
        }

        $parsed = SettingsList::parse($post[self::LIST_FIELD] ?? '');
        if ($parsed === null) {
            return $alert(AdminUi::ERROR, AdminText::t('貼入的內容不是設定清單，或超過長度上限。'));
        }

        $note = $parsed['version'] === '' || $parsed['version'] === UpdateCheck::VERSION
            ? ''
            : $alert(AdminUi::INFO, AdminText::t('貼入的清單來自模組版本 %1$s，本站為 %2$s，設定項目可能不同。', $parsed['version'], UpdateCheck::VERSION));

        $rows = $list->compare($parsed['sections']);
        if ($rows === []) {
            return $note . $alert(AdminUi::SUCCESS, AdminText::t('兩份清單的設定相同。'));
        }

        $html = $note . $alert(AdminUi::INFO, AdminText::t('共 %d 項不同。', count($rows)))
            . '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('模組') . '</th>'
            . '<th>' . AdminText::t('設定') . '</th>'
            . '<th>' . AdminText::t('本站') . '</th>'
            . '<th>' . AdminText::t('貼入的清單') . '</th>'
            . '</tr>';
        foreach ($rows as $row) {
            $html .= '<tr><td' . AdminUi::LEFT . '>' . Checkout::e($row['module']) . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($row['setting']) . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($row['here']) . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($row['there']) . '</td></tr>';
        }

        return $html . '</table></div>';
    }

    /** 匯出交易紀錄與傳送測試訊息的按鈕。 */
    private function tools(string $moduleLink, int $days, int $now): string
    {
        $buttons = $moduleLink === ''
            ? ''
            : '<a class="btn btn-default" href="'
                . Checkout::e($moduleLink . '&' . self::DAYS_PARAM . '=' . $days . '&' . self::EXPORT_PARAM . '=csv')
                . '">' . AdminText::t('匯出交易紀錄（CSV）') . '</a>';

        if ($this->actions !== null && $this->actions->canTest()) {
            $buttons .= ' ' . $this->actions->form(self::actionLink($moduleLink, $days), OverviewActions::TEST, AdminText::t('傳送測試訊息'), $now, '', 'btn btn-default');
        }

        return AdminUi::buttons($buttons);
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

        return '<h2>' . AdminText::t('電子發票') . ($summary['testMode'] ? AdminText::t('（測試模式）') : '') . '</h2>'
            . '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('已開立筆數') . '</th>'
            . '<th>' . AdminText::t('已開立金額') . '</th>'
            . '<th>' . AdminText::t('已作廢') . '</th>'
            . '<th>' . AdminText::t('待開立') . '</th>'
            . '<th>' . AdminText::t('開立失敗') . '</th>'
            . '<th>' . AdminText::t('待處理') . '</th>'
            . '</tr><tr>'
            . '<td>' . number_format($stats['issued']) . '</td>'
            . '<td>NT$ ' . number_format($stats['issuedAmount']) . '</td>'
            . '<td>' . number_format($stats['void']) . '</td>'
            . '<td>' . $cell($stats['queued'], Invoice\Store::QUEUED) . '</td>'
            . '<td>' . $cell($stats['failed'], Invoice\Store::FAILED) . '</td>'
            . '<td>' . $cell($stats['attention'], Invoice\Store::ATTENTION) . '</td>'
            . '</tr></table></div>'
            . '<p>'
            . AdminText::t('「已開立」與「已作廢」為近 %d 天建立的紀錄；其餘為目前的筆數。「待處理」為已開立，但帳單已退款且尚未折讓，或帳單已不是 Paid 狀態的發票。', $days)
            . ($summary['tracks'] === null ? '' : AdminText::t('%s。', Checkout::e($summary['tracks'])))
            . '</p>';
    }

    private function trades(string $moduleLink, int $days, int $since, int $now): string
    {
        $rows = $this->store->summary($since, $now);

        $html = '<h2>' . AdminText::t('交易統計') . '</h2>';
        if ($rows === null || $rows === []) {
            return $html . '<p>' . AdminText::t('尚無交易紀錄。') . '</p>';
        }

        $html .= '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th>' . AdminText::t('已入帳筆數') . '</th>'
            . '<th>' . AdminText::t('已入帳金額') . '</th>'
            . '<th>' . AdminText::t('已取號未繳筆數') . '</th>'
            . '<th>' . AdminText::t('已取號未繳金額') . '</th>'
            . '<th>' . AdminText::t('逾期未繳筆數') . '</th>'
            . '<th>' . AdminText::t('退款待確認') . '</th>'
            . '</tr>';

        $total = ['paidCount' => 0, 'paidAmount' => 0, 'openCount' => 0, 'openAmount' => 0, 'expiredCount' => 0, 'refundCount' => 0];
        foreach ($rows as $row) {
            foreach ($total as $key => $value) {
                $total[$key] = $value + $row[$key];
            }
            $html .= self::tradeRow(self::gatewayName($row['gateway']), $row, $moduleLink, $row['gateway'], $days);
        }
        $html .= self::tradeRow(AdminText::t('合計'), $total, $moduleLink, '', $days, true);
        $html .= '</table></div>';
        $html .= '<p>'
            . AdminText::t('「已入帳」與「逾期未繳」為近 %d 天；「已取號未繳」為目前尚未逾期的 ATM、超商代碼與超商條碼；「退款待確認」為退款結果尚未確認的交易，請至綠界廠商管理後台確認。', $days)
            . '</p>';

        return $html;
    }

    /**
     * @param array{paidCount: int, paidAmount: int, openCount: int, openAmount: int, expiredCount: int, refundCount: int} $row
     */
    private static function tradeRow(string $name, array $row, string $moduleLink, string $gateway, int $days, bool $strong = false): string
    {
        // 筆數大於 0 時連至交易紀錄分頁的對應篩選。
        $count = static fn (int $value, string $list): string => $value > 0 && $moduleLink !== ''
            ? '<a href="' . Checkout::e(TradeList::link($moduleLink, $list, $gateway, $days)) . '">' . number_format($value) . '</a>'
            : number_format($value);

        $cells = [
            $count($row['paidCount'], TradeStore::LIST_PAID),
            'NT$ ' . number_format($row['paidAmount']),
            $count($row['openCount'], TradeStore::LIST_OPEN),
            'NT$ ' . number_format($row['openAmount']),
            $count($row['expiredCount'], TradeStore::LIST_EXPIRED),
            $count($row['refundCount'], TradeStore::LIST_REFUND),
        ];

        $wrap = static fn (string $value): string => $strong ? '<strong>' . $value . '</strong>' : $value;
        $html = '<tr><td' . AdminUi::LEFT . '>' . $wrap(Checkout::e($name)) . '</td>';
        foreach ($cells as $cell) {
            $html .= '<td>' . $wrap($cell) . '</td>';
        }

        return $html . '</tr>';
    }

    private function gateways(): string
    {
        $html = '<h2>' . AdminText::t('已啟用的付款方式') . '</h2>';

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

            $rows .= '<tr><td' . AdminUi::LEFT . '>' . Checkout::e($method->adminLabel()) . '</td>'
                . '<td>' . Checkout::e($environment) . '</td>'
                . '<td>' . (isset($notified[$method->module()]) ? self::time($notified[$method->module()]) : AdminText::t('尚未收到')) . '</td>'
                . '<td>' . self::flag($settings->autoQuery) . '</td>'
                . '<td>' . self::mails($settings) . '</td>'
                . '<td>' . self::flag($settings->dailyStatement) . '</td>'
                . '<td>' . self::reminders($settings) . '</td>'
                . '<td>' . ($settings->keepMonths > 0 ? AdminText::t('%d 個月', $settings->keepMonths) : AdminText::t('永久保留')) . '</td></tr>';
        }
        if ($rows === '') {
            return $html . '<p>' . AdminText::t('尚未啟用綠界的付款方式。') . '</p>';
        }

        return $html . '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th>' . AdminText::t('環境') . '</th>'
            . '<th>' . AdminText::t('最後收到通知') . '</th>'
            . '<th>' . AdminText::t('漏接通知時向綠界查詢') . '</th>'
            . '<th>' . AdminText::t('管理員通知信') . '</th>'
            . '<th>' . AdminText::t('每日對帳') . '</th>'
            . '<th>' . AdminText::t('繳費期限通知') . '</th>'
            . '<th>' . AdminText::t('交易紀錄保留') . '</th>'
            . '</tr>' . $rows . '</table></div>'
            . '<p>'
            . AdminText::t('「最後收到通知」為最近一次通過檢查碼驗證並完成處理的綠界通知。有交易卻長時間沒有通知時，請確認防火牆或 WAF 是否放行綠界的通知。')
            . '</p>';
    }

    /** 寄給客戶的繳費期限提醒與取號逾期通知的設定。 */
    private static function reminders(Settings $settings): string
    {
        $enabled = [];
        if ($settings->remindHours > 0) {
            $enabled[] = AdminText::t('到期前 %d 小時', $settings->remindHours);
        }
        if ($settings->expiredEmail) {
            $enabled[] = AdminText::t('逾期後');
        }

        return $enabled === [] ? AdminText::t('關閉') : implode(AdminText::t('、'), $enabled);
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
        $html = '<h2>' . AdminText::t('每日對帳') . '</h2>';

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

        return $html . '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('最近一次執行日期') . '</th>'
            . '<th>' . AdminText::t('結果') . '</th>'
            . '<th>' . AdminText::t('更新時間') . '</th>'
            . '</tr>' . implode('', $runs) . '</table></div>'
            . '<p>' . AdminText::t('每個特店編號一列。對帳內容與差異另記於 WHMCS 的「Gateway Log」。') . '</p>';
    }

    /** 信用卡撥款對帳最近一次完成的彙總；尚無紀錄時不顯示。 */
    private function funding(): string
    {
        $runs = [];
        foreach ($this->state->recent(FundingCheck::RUN_STATE, self::MAX_LISTED) as $record) {
            $saved = json_decode($record['value'], true);
            $result = is_array($saved) ? ($saved['result'] ?? null) : null;
            if (!is_array($result) || !is_string($result['date'] ?? null)) {
                continue;
            }

            $number = static fn (string $key): int => is_int($result[$key] ?? null) ? $result[$key] : 0;
            $runs[] = '<tr><td>' . Checkout::e(substr($record['name'], strlen(FundingCheck::RUN_STATE))) . '</td>'
                . '<td>' . Checkout::e($result['date']) . '</td>'
                . '<td>' . number_format($number('rows')) . '</td>'
                . '<td>NT$ ' . number_format($number('gross')) . '</td>'
                . '<td>NT$ ' . number_format($number('refunded')) . '</td>'
                . '<td>' . Checkout::e(FundingCheck::money($number('fee'))) . '</td>'
                . '<td>' . Checkout::e(FundingCheck::money($number('payout'))) . '</td>'
                . '<td>' . self::time($record['updatedAt']) . '</td></tr>';
        }
        if ($runs === []) {
            return '';
        }

        return '<h2>' . AdminText::t('信用卡撥款對帳') . '</h2>'
            . '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('特店編號') . '</th>'
            . '<th>' . AdminText::t('撥款入帳日') . '</th>'
            . '<th>' . AdminText::t('筆數') . '</th>'
            . '<th>' . AdminText::t('交易金額') . '</th>'
            . '<th>' . AdminText::t('退款金額') . '</th>'
            . '<th>' . AdminText::t('手續費') . '</th>'
            . '<th>' . AdminText::t('撥款金額') . '</th>'
            . '<th>' . AdminText::t('更新時間') . '</th>'
            . '</tr>' . implode('', $runs) . '</table></div>'
            . '<p>' . AdminText::t('每個特店編號一列，為最近一個有撥款資料的撥款入帳日。金額取自綠界的信用卡撥款對帳檔，手續費含交易處理費。') . '</p>';
    }

    /** 操作表單的送出網址，保留目前的統計期間。 */
    private static function actionLink(string $moduleLink, int $days): string
    {
        return $moduleLink === '' || $days === self::DEFAULT_DAYS
            ? $moduleLink
            : $moduleLink . '&' . self::DAYS_PARAM . '=' . $days;
    }

    /** 尚未處理與已標示為已處理的異常事件。 */
    private function alerts(string $moduleLink, int $now): string
    {
        return $this->records(
            AdminText::t('近期的異常事件'),
            Alerts::STATE_PREFIX,
            AdminText::t('尚無異常事件。'),
            true,
            $this->button($moduleLink, OverviewActions::SETTLE, AdminText::t('標示為已處理'), $now)
        ) . ($this->state->recent(Alerts::DONE_PREFIX, 1) === [] ? '' : $this->records(
            AdminText::t('已處理的異常事件'),
            Alerts::DONE_PREFIX,
            '',
            true,
            $this->button($moduleLink, OverviewActions::REOPEN, AdminText::t('還原為未處理'), $now)
        ));
    }

    /** 尚未處理與已標示為已處理的對帳差異。 */
    private function differences(string $moduleLink, int $now): string
    {
        return $this->records(
            AdminText::t('近期的對帳差異'),
            StatementCheck::STATE_PREFIX,
            AdminText::t('尚無對帳差異。'),
            false,
            $this->button($moduleLink, OverviewActions::SETTLE_DIFF, AdminText::t('標示為已處理'), $now)
        ) . ($this->state->recent(StatementCheck::DONE_PREFIX, 1) === [] ? '' : $this->records(
            AdminText::t('已處理的對帳差異'),
            StatementCheck::DONE_PREFIX,
            '',
            false,
            $this->button($moduleLink, OverviewActions::REOPEN_DIFF, AdminText::t('還原為未處理'), $now)
        ));
    }

    /**
     * 各列的操作按鈕。未提供操作時回傳 null。
     *
     * @return (\Closure(string): string)|null
     */
    private function button(string $moduleLink, string $action, string $label, int $now): ?\Closure
    {
        $actions = $this->actions;

        return $actions === null
            ? null
            : static fn (string $record): string => $actions->form($moduleLink, $action, $label, $now, $record);
    }

    /**
     * @param bool                            $events 是否為異常事件的清單；否則為對帳差異的清單
     * @param (\Closure(string): string)|null $action 各列的操作按鈕
     */
    private function records(string $title, string $prefix, string $empty, bool $events, ?\Closure $action): string
    {
        $html = '<h2>' . Checkout::e($title) . '</h2>';

        $records = $this->state->recent($prefix, self::MAX_LISTED);
        if ($records === []) {
            return $html . '<p>' . Checkout::e($empty) . '</p>';
        }

        $named = $events;
        $operable = $action !== null;

        $html .= '<div class="tablebg"><table class="datatable" width="100%" border="0" cellspacing="1" cellpadding="3"><tr>'
            . '<th>' . AdminText::t('時間') . '</th>'
            . '<th>' . AdminText::t('項目') . '</th>'
            . '<th>' . AdminText::t('對象') . '</th>'
            . ($named ? '<th>' . AdminText::t('通知') . '</th>' : '')
            . ($operable ? '<th>' . AdminText::t('操作') . '</th>' : '') . '</tr>';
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
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($item) . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($key) . '</td>'
                . ($named ? '<td>' . match ($record['value']) {
                    Alerts::SENT => AdminText::t('已寄出'),
                    Alerts::PUSHED => AdminText::t('已傳送至 Webhook'),
                    default => AdminText::t('未寄出'),
                } . '</td>' : '')
                . ($action !== null ? '<td>' . $action($rest) . '</td>' : '') . '</tr>';
        }

        return $html . '</table></div>';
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
            '撥款對帳發現差異' => AdminText::t('撥款對帳發現差異'),
            '撥款對帳未完成' => AdminText::t('撥款對帳未完成'),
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
