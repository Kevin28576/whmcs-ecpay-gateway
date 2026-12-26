<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 設定精靈：依序列出安裝至上線各步驟的檢查結果。
 *
 * 僅讀取檔案、設定與模組的紀錄，不變更任何設定；金鑰驗證的結果由呼叫端提供。
 * 各項設定仍於 WHMCS 的 Payment Gateways 與 Addon Modules 頁面填寫。
 */
final class SetupGuide
{
    public const PARAM = 'setup';
    public const STEP_PARAM = 'step';

    /** 「綠界通知」步驟的索引（由 0 起算）。 */
    private const NOTIFY_STEP = 3;
    private const FILES_STEP = 0;

    public const OK = 'ok';
    public const TODO = 'todo';
    public const WARN = 'warn';
    public const INFO = 'info';

    /** WHMCS 後台的頁面。 */
    public const GATEWAYS_PAGE = 'configgateways.php';
    public const ADDONS_PAGE = 'configaddonmods.php';

    private const EXTENSIONS = ['curl', 'openssl', 'mbstring', 'json'];

    /** 上線檢查之前的步驟數，即基本設定的範圍。 */
    private const BASIC_STEPS = 5;

    /** 各狀態的標籤種類。 */
    private const KINDS = [self::OK => AdminUi::ACTIVE, self::TODO => AdminUi::CLOSED, self::WARN => AdminUi::PENDING, self::INFO => AdminUi::INACTIVE];

    /** @var array<string, Settings>|null */
    private ?array $active = null;

    /** @var array<string, list<array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}>> 各語言的檢查結果 */
    private array $steps = [];

    /**
     * @param \Closure(string): ?Settings      $settings   依模組名稱取得設定；未啟用時回傳 null
     * @param array<string, string>            $overview   總覽 addon 模組的設定值
     * @param Invoice\Config|null              $invoice    電子發票 addon 模組的設定；未啟用時為 null
     * @param string                           $root       WHMCS 安裝目錄
     * @param string                           $tableState 交易紀錄表的狀態，見 TradeStore::tableState()；無法檢查時為空字串
     * @param (\Closure(Settings): ?string)|null $keyStatus 金鑰驗證的結果，見 KeyCheck；尚無結果時回傳 null
     * @param (\Closure(string): bool)|null    $loaded     PHP 擴充是否已載入，預設為 extension_loaded()
     * @param (\Closure(): ?array{gateway: string, at: int})|null $lastPaid 正式環境最近一筆已入帳的交易，見 TradeStore::latestPaid()；沒有時回傳 null
     */
    public function __construct(
        private readonly \Closure $settings,
        private readonly StateStore $state,
        private readonly array $overview,
        private readonly ?Invoice\Config $invoice,
        private readonly string $root,
        private readonly string $tableState,
        private readonly ?\Closure $keyStatus = null,
        private readonly ?\Closure $loaded = null,
        private readonly ?\Closure $lastPaid = null,
    ) {
    }

    /**
     * 各步驟與其檢查項目。同一個物件於同一種語言僅檢查一次。
     *
     * @return list<array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}>
     */
    public function steps(int $now): array
    {
        $locale = AdminText::current();
        if (isset($this->steps[$locale])) {
            return $this->steps[$locale];
        }

        $steps = [
            $this->files(),
            $this->methods(),
            $this->credentials(),
            $this->notifications(),
            $this->cron($now),
            $this->features(),
        ];
        $steps[] = $this->launch($steps);

        return $this->steps[$locale] = $steps;
    }

    /** 基本設定（上線檢查之前的步驟）尚未完成的必要項目數。 */
    public function pending(int $now): int
    {
        $count = 0;
        foreach (array_slice($this->steps($now), 0, self::BASIC_STEPS) as $step) {
            $count += self::count($step['items'], self::TODO);
        }

        return $count;
    }

    /** 是否已啟用任一綠界付款方式。 */
    public function started(): bool
    {
        return $this->active() !== [];
    }

    /**
     * 精靈的頁面。
     *
     * @param mixed                                                         $step    網址指定的步驟（由 1 起算）；未指定或不在範圍內時為第一個尚未完成的步驟
     * @param OverviewActions|null                                          $actions 頁面上的操作；未提供時不顯示操作按鈕
     * @param array{ok: bool, message: string, lines?: list<string>}|null $notice  操作結果的訊息
     * @param list<string>                                                  $notes   顯示於頁面上方的說明
     */
    public function html(string $moduleLink, mixed $step, int $now, ?OverviewActions $actions = null, ?array $notice = null, array $notes = []): string
    {
        $steps = $this->steps($now);
        $total = count($steps);
        $states = array_map(static fn (array $entry): string => self::stepState($entry['items']), $steps);

        $index = is_scalar($step) && ctype_digit((string) $step) && (int) $step >= 1 && (int) $step <= $total
            ? (int) $step - 1
            : self::firstOpen($states);
        $current = $steps[$index];

        $base = $moduleLink === '' ? '' : $moduleLink . '&' . self::PARAM . '=1';
        $go = static fn (int $number): string => $base . '&' . self::STEP_PARAM . '=' . $number;

        $list = '';
        foreach ($steps as $i => $entry) {
            $title = Checkout::e($entry['title']);
            $list .= '<tr' . ($i === $index ? ' class="rowhighlight"' : '') . '><td>' . ($i + 1) . '</td><td' . AdminUi::LEFT . '>'
                . ($i === $index || $base === '' ? '<strong>' . $title . '</strong>' : '<a href="' . Checkout::e($go($i + 1)) . '">' . $title . '</a>')
                . '</td><td>' . AdminUi::label(self::summary($entry['items'], $states[$i]), self::KINDS[$states[$i]]) . '</td></tr>';
        }

        $rows = '';
        foreach ($current['items'] as $item) {
            $rows .= '<tr><td>' . AdminUi::label($item['tag'], self::KINDS[$item['state']]) . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($item['text']) . '</td>'
                . '<td' . AdminUi::LEFT . '>' . Checkout::e($item['help']) . '</td></tr>';
        }

        $button = static fn (string $href, string $label, string $class = 'btn-default'): string
            => '<a class="btn ' . $class . '" href="' . Checkout::e($href) . '">' . Checkout::e($label) . '</a> ';

        $buttons = $base !== '' && $index > 0 ? $button($go($index), AdminText::t('上一步')) : '';
        foreach ($current['links'] as $link) {
            $buttons .= $button($link['href'], $link['label']);
        }
        if ($index === self::FILES_STEP && $base !== '' && $actions !== null && $actions->canReach() && $this->targets() !== []) {
            $buttons .= $actions->form($go($index + 1), OverviewActions::REACH, AdminText::t('檢查對外連線'), $now, '', 'btn btn-default') . ' ';
        }
        if ($index === self::NOTIFY_STEP && $base !== '' && $actions !== null && $actions->canProbe() && $this->active() !== []) {
            $buttons .= $actions->form($go($index + 1), OverviewActions::PROBE, AdminText::t('測試通知網址'), $now, '', 'btn btn-default') . ' ';
        }
        if ($base !== '') {
            $buttons .= $button($go($index + 1), AdminText::t('重新檢查'))
                . ($index < $total - 1 ? $button($go($index + 2), AdminText::t('下一步'), 'btn-primary') : '');
        }

        return Overview::frame(
            $moduleLink,
            Overview::TAB_WIZARD,
            '<p>' . AdminText::t('本頁僅檢查目前的狀態，不變更任何設定；各項設定於 WHMCS 的 Payment Gateways 與 Addon Modules 頁面填寫，完成後回到本頁重新檢查。') . '</p>'
            . AdminUi::TABLE_OPEN
            . '<tr><th width="40">#</th><th>' . AdminText::t('步驟') . '</th><th width="160">' . AdminText::t('狀態') . '</th></tr>'
            . $list
            . AdminUi::TABLE_CLOSE
            . '<h2>' . AdminText::t('步驟 %1$d：%2$s', $index + 1, Checkout::e($current['title'])) . '</h2>'
            . '<p>' . Checkout::e($current['intro']) . '</p>'
            . AdminUi::TABLE_OPEN
            . '<tr><th width="110">' . AdminText::t('狀態') . '</th><th>' . AdminText::t('項目') . '</th><th width="45%">' . AdminText::t('說明') . '</th></tr>'
            . $rows
            . AdminUi::TABLE_CLOSE
            . AdminUi::buttons($buttons),
            Overview::notice($notice) . Overview::noteBoxes($notes)
        );
    }

    /**
     * 步驟於清單中顯示的狀態。
     *
     * @param list<array{state: string, text: string, help: string, tag: string}> $items
     */
    private static function summary(array $items, string $state): string
    {
        return match ($state) {
            self::TODO => AdminText::t('%d 項待處理', self::count($items, self::TODO)),
            self::WARN => AdminText::t('%d 項待確認', self::count($items, self::WARN)),
            default => self::stateName($state),
        };
    }

    /**
     * @return array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}
     */
    private function files(): array
    {
        $items = [self::item(self::OK, AdminText::t('PHP 版本：%s', PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION))];

        $loaded = $this->loaded ?? static fn (string $name): bool => extension_loaded($name);
        $missing = array_values(array_filter(self::EXTENSIONS, static fn (string $name): bool => !$loaded($name)));
        $items[] = $missing === []
            ? self::item(self::OK, AdminText::t('PHP 擴充：%s 皆已載入', implode(AdminText::t('、'), self::EXTENSIONS)))
            : self::item(
                self::TODO,
                AdminText::t('PHP 擴充：未載入 %s', implode(AdminText::t('、'), $missing)),
                AdminText::t('請於主機啟用後重新檢查。cURL 用於連線至綠界，OpenSSL 用於超商條碼與電子發票，mbstring 用於文字長度的計算。')
            );

        $items[] = is_file($this->root . Environment::HOOK_PATH)
            ? self::item(self::OK, AdminText::t('hook 檔案：已上傳'))
            : self::item(
                self::TODO,
                AdminText::t('hook 檔案：未上傳 %s', ltrim(Environment::HOOK_PATH, '/')),
                AdminText::t('未上傳時，排程查詢、繳費期限提醒、每日對帳、交易紀錄清理與後台帳單頁的交易紀錄不會執行。')
            );

        $absent = [];
        $paths = 0;
        foreach (PaymentMethod::cases() as $method) {
            foreach (Gateway::notifyPaths($method) as $path) {
                $paths++;
                if (!is_file($this->root . $path)) {
                    $absent[] = basename($path);
                }
            }
        }
        $items[] = $absent === []
            ? self::item(self::OK, AdminText::t('通知端點檔案：%d 個皆已上傳', $paths))
            : self::item(
                self::TODO,
                AdminText::t('通知端點檔案：缺少 %1$d 個（%2$s）', count($absent), implode(AdminText::t('、'), array_slice($absent, 0, 4)) . (count($absent) > 4 ? AdminText::t('等') : '')),
                AdminText::t('請將 modules/gateways/callback 目錄完整上傳。缺少檔案的付款方式收不到綠界的通知。')
            );

        $items[] = match ($this->tableState) {
            'current' => self::item(self::OK, AdminText::t('交易紀錄表：已建立')),
            'outdated' => self::item(self::INFO, AdminText::t('交易紀錄表：為較早版本的結構，將於下一筆交易時自動更新')),
            'missing' => self::item(self::INFO, AdminText::t('交易紀錄表：尚未建立，將於第一筆交易時自動建立')),
            default => self::item(self::WARN, AdminText::t('交易紀錄表：無法檢查'), AdminText::t('請確認 WHMCS 的資料庫帳號具有建立資料表的權限。')),
        };

        $targets = $this->targets();
        $reach = $targets === [] ? null : ReachCheck::last($this->state, $targets);
        $purpose = AdminText::t('由主機對模組會連線的綠界主機各送出一個請求，確認 DNS、防火牆與 TLS 憑證驗證皆可通過。請求不含特店編號與金鑰。');
        $items[] = match (true) {
            $targets === [] => self::item(self::INFO, AdminText::t('對外連線檢查：啟用付款方式後可檢查'), $purpose, AdminText::t('未檢查')),
            $reach === null => self::item(self::INFO, AdminText::t('對外連線檢查：尚未執行'), AdminText::t('按「檢查對外連線」執行。') . $purpose, AdminText::t('未檢查')),
            !$reach['current'] => self::item(self::INFO, AdminText::t('對外連線檢查：會連線的主機於上次檢查後已變更'), AdminText::t('請重新檢查。'), AdminText::t('未檢查')),
            $reach['failed'] > 0 => self::item(
                self::WARN,
                AdminText::t('對外連線檢查：%1$d 個綠界主機無法連線（%2$s）', $reach['failed'], self::time($reach['at'])),
                AdminText::t('重新檢查可查看各主機的結果。無法連線時，訂單查詢、退款、對帳或電子發票的請求無法送達綠界。')
            ),
            $reach['checked'] < count($targets) => self::item(self::INFO, AdminText::t('對外連線檢查：上次檢查未完成'), AdminText::t('請重新檢查。'), AdminText::t('未檢查')),
            default => self::item(self::OK, AdminText::t('對外連線檢查：%1$d 個綠界主機皆可連線（%2$s）', $reach['checked'], self::time($reach['at']))),
        };

        return [
            'title' => AdminText::t('檔案與環境'),
            'intro' => AdminText::t('確認模組的檔案已完整上傳，且主機具備所需的 PHP 擴充並可連線至綠界。'),
            'items' => $items,
            'links' => [],
        ];
    }

    /**
     * @return array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}
     */
    private function methods(): array
    {
        $names = array_map(static fn (Settings $settings): string => $settings->method->adminLabel(), array_values($this->active()));

        return [
            'title' => AdminText::t('啟用付款方式'),
            'intro' => AdminText::t('各付款方式為獨立的模組，可分別啟用與設定。於 Payment Gateways 的「All Payment Gateways」啟用名稱以「綠界 ECPay」開頭的項目。'),
            'items' => [$names === []
                ? self::item(self::TODO, AdminText::t('尚未啟用綠界的付款方式。'), AdminText::t('至少啟用一個付款方式後，才能進行後續步驟。'))
                : self::item(self::OK, AdminText::t('已啟用 %1$d 個付款方式：%2$s', count($names), implode(AdminText::t('、'), $names)))],
            'links' => [['href' => self::GATEWAYS_PAGE, 'label' => 'Payment Gateways']],
        ];
    }

    /**
     * @return array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}
     */
    private function credentials(): array
    {
        $groups = [];
        foreach ($this->active() as $settings) {
            $name = $settings->method->adminLabel();
            if ($settings->testMode) {
                $groups['test'][] = $name;
            } elseif (!$settings->isConfigured()) {
                $groups['empty'][] = $name;
            } else {
                $status = $this->keyStatus === null ? null : ($this->keyStatus)($settings);
                $groups[in_array($status, [KeyCheck::VALID, KeyCheck::BAD_KEY, KeyCheck::BAD_MERCHANT], true) ? $status : 'unchecked'][] = $name;
            }
        }

        $list = static fn (string $key): string => implode(AdminText::t('、'), $groups[$key] ?? []);
        $items = [];
        if (isset($groups['empty'])) {
            $items[] = self::item(
                self::TODO,
                AdminText::t('尚未填寫特店編號與金鑰：%s', $list('empty')),
                AdminText::t('請填寫綠界提供的特店編號、HashKey 與 HashIV。填入綠界公開的測試值時視為尚未填寫。')
            );
        }
        if (isset($groups[KeyCheck::BAD_KEY])) {
            $items[] = self::item(self::TODO, AdminText::t('金鑰驗證未通過，HashKey 或 HashIV 與綠界的紀錄不符：%s', $list(KeyCheck::BAD_KEY)));
        }
        if (isset($groups[KeyCheck::BAD_MERCHANT])) {
            $items[] = self::item(self::TODO, AdminText::t('金鑰驗證未通過，綠界查無此特店編號：%s', $list(KeyCheck::BAD_MERCHANT)));
        }
        if (isset($groups['unchecked'])) {
            $items[] = self::item(
                self::WARN,
                AdminText::t('已填寫，尚未取得金鑰驗證的結果：%s', $list('unchecked')),
                AdminText::t('無法連線至綠界，或本次未進行驗證。請確認主機可透過 HTTPS 連線至綠界後重新檢查；無法連線的結果保留 5 分鐘，期間不重新連線。')
            );
        }
        if (isset($groups[KeyCheck::VALID])) {
            $items[] = self::item(self::OK, AdminText::t('金鑰驗證通過：%s', $list(KeyCheck::VALID)));
        }
        if (isset($groups['test'])) {
            $items[] = self::item(
                self::INFO,
                AdminText::t('測試模式：%s', $list('test')),
                AdminText::t('測試模式使用綠界公開的測試特店，不需填寫特店編號與金鑰，交易不會實際收款。'),
                AdminText::t('測試')
            );
        }
        if ($items === []) {
            $items[] = self::item(self::WARN, AdminText::t('尚未啟用付款方式，請先完成步驟 2。'));
        }

        return [
            'title' => AdminText::t('特店編號與金鑰'),
            'intro' => AdminText::t('正式環境須於各付款方式填寫綠界提供的特店編號、HashKey 與 HashIV。金鑰僅於 Payment Gateways 的設定頁填寫，本頁不顯示其內容；開啟本頁時以查詢一筆不存在的訂單向綠界驗證金鑰。'),
            'items' => $items,
            'links' => [['href' => self::GATEWAYS_PAGE, 'label' => 'Payment Gateways']],
        ];
    }

    /**
     * @return array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}
     */
    private function notifications(): array
    {
        $received = [];
        foreach ($this->state->recent(Callback::STATE_PREFIX, 100) as $record) {
            $received[substr($record['name'], strlen(Callback::STATE_PREFIX))] = $record['updatedAt'];
        }

        $address = [];
        $waiting = [];
        $latest = null;
        $arrived = [];
        foreach ($this->active() as $module => $settings) {
            $name = $settings->method->adminLabel();
            $address[self::address($settings->notifyBaseUrl !== '' ? $settings->notifyBaseUrl : $settings->systemUrl, $settings->method)][] = $name;
            if (isset($received[$module])) {
                $arrived[] = $name;
                $latest = max($latest ?? 0, $received[$module]);
            } else {
                $waiting[] = $name;
            }
        }

        $items = [];
        $join = static fn (array $names): string => implode(AdminText::t('、'), $names);
        foreach ($address as $problem => $names) {
            $items[] = match ($problem) {
                '' => self::item(self::OK, AdminText::t('通知網址為網域名稱，使用 80 或 443 連接埠：%s', $join($names))),
                'port' => self::item(self::TODO, AdminText::t('通知網址指定了連接埠：%s', $join($names)), AdminText::t('通知網址不可指定連接埠，綠界的通知僅送往 http 的 80 與 https 的 443。請調整 WHMCS 的 System URL，或於付款方式的「通知網址」另行指定。')),
                'local' => self::item(self::TODO, AdminText::t('通知網址不是可由網際網路連線的位址：%s', $join($names)), AdminText::t('綠界無法連線至本機或內部網路的位址。請於付款方式的「通知網址」填寫可由外部連線的網址。')),
                'format' => self::item(self::TODO, AdminText::t('通知網址不符格式，無法建立訂單：%s', $join($names)), AdminText::t('網址須以小寫的 http:// 或 https:// 開頭，不含帳號、密碼與查詢字串；路徑僅可使用英數字與 . _ ~ / -，連同通知端點的路徑不超過 200 字元。')),
                'ip' => self::item(self::WARN, AdminText::t('通知網址使用 IP 位址：%s', $join($names)), AdminText::t('建議改用網域名稱。HTTPS 的憑證通常不適用於 IP 位址，位址變更時通知也會中斷。')),
                default => self::item(self::WARN, AdminText::t('無法判讀通知網址：%s', $join($names)), AdminText::t('請確認 WHMCS 的 System URL，或付款方式的「通知網址」。')),
            };
        }
        if ($arrived !== [] && $latest !== null) {
            $items[] = self::item(self::OK, AdminText::t('已收到通知：%1$s（最近一次 %2$s）', $join($arrived), self::time($latest)));
        }
        if ($waiting !== []) {
            $items[] = self::item(
                self::WARN,
                AdminText::t('尚未收到通知：%s', $join($waiting)),
                AdminText::t('完成一筆付款或取號後即有紀錄。已有交易而沒有通知時，請確認防火牆、WAF 或 CDN 是否放行綠界的連線，見 README 的「通知網址與防火牆」。')
            );
        }
        $endpoints = $this->endpoints();
        $probe = $endpoints === [] ? null : NotifyProbe::last($this->state, $endpoints);
        if ($endpoints !== []) {
            $items[] = match (true) {
                $probe === null => self::item(self::INFO, AdminText::t('通知網址測試：尚未執行'), AdminText::t('按「測試通知網址」，由主機對各通知端點送出一筆測試請求，確認端點有回應。'), AdminText::t('未測試')),
                !$probe['current'] => self::item(self::INFO, AdminText::t('通知網址測試：通知網址於上次測試後已變更'), AdminText::t('請重新測試。'), AdminText::t('未測試')),
                $probe['failed'] > 0 => self::item(self::WARN, AdminText::t('通知網址測試：%1$d 個端點未正常回應（%2$s）', $probe['failed'], self::time($probe['at'])), AdminText::t('重新測試可查看各端點的結果。由主機連回自身失敗時，不代表綠界無法連線。')),
                $probe['tested'] === 0 => self::item(self::INFO, AdminText::t('通知網址測試：沒有可測試的通知網址'), AdminText::t('測試僅支援 HTTPS 且符合格式的通知網址。'), AdminText::t('未測試')),
                default => self::item(self::OK, AdminText::t('通知網址測試：%1$d 個端點皆正常回應（%2$s）', $probe['tested'], self::time($probe['at'])), AdminText::t('此測試由主機連線至自身，無法驗證僅限制外部來源的防火牆、WAF 或 CDN 規則。')),
            };
        }
        if ($items === []) {
            $items[] = self::item(self::WARN, AdminText::t('尚未啟用付款方式，請先完成步驟 2。'));
        }

        return [
            'title' => AdminText::t('綠界通知'),
            'intro' => AdminText::t('付款與取號的結果由綠界以伺服器對伺服器的通知傳回。主機的防火牆、WAF 或 CDN 須放行綠界對通知網址的連線，否則款項不會自動入帳。'),
            'items' => $items,
            'links' => [],
        ];
    }

    /**
     * @return array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}
     */
    private function cron(int $now): array
    {
        $ran = Heartbeat::lastRun($this->state);
        $items = [match (true) {
            $ran === null => self::item(
                self::TODO,
                AdminText::t('WHMCS 排程：尚無執行紀錄'),
                AdminText::t('請確認主機已設定 WHMCS 的 cron，且已上傳 hook 檔案。紀錄於排程下一次執行後出現。')
            ),
            $now - $ran > Heartbeat::STALE_SECONDS => self::item(
                self::TODO,
                AdminText::t('WHMCS 排程：已超過 %1$d 小時未執行（最後執行 %2$s）', intdiv(Heartbeat::STALE_SECONDS, 3600), self::time($ran)),
                AdminText::t('請確認主機的 cron 設定。')
            ),
            default => self::item(self::OK, AdminText::t('WHMCS 排程：最後執行 %s', self::time($ran))),
        }];

        $url = trim($this->overview[Heartbeat::URL_SETTING] ?? '');
        $beat = Heartbeat::lastBeat($this->state);
        $items[] = match (true) {
            $url === '' => self::item(self::INFO, AdminText::t('排程心跳網址：未設定'), AdminText::t('設定後，排程每次執行完畢連線至該網址，供外部監控服務於排程停擺時告警。'), AdminText::t('選用')),
            !Heartbeat::valid($url) => self::item(self::WARN, AdminText::t('排程心跳網址：格式不符，心跳不會傳送'), AdminText::t('僅接受 https:// 開頭的網域名稱網址。')),
            $beat === null => self::item(self::OK, AdminText::t('排程心跳網址：已設定，尚未傳送')),
            default => self::item(
                $beat['ok'] ? self::OK : self::WARN,
                AdminText::t('排程心跳網址：已設定，最後傳送 %1$s（%2$s）', self::time($beat['at']), $beat['ok'] ? AdminText::t('成功') : AdminText::t('失敗'))
            ),
        };

        return [
            'title' => AdminText::t('排程'),
            'intro' => AdminText::t('排程查詢、繳費期限提醒、每日對帳、每日摘要、電子發票的開立與交易紀錄清理，皆由 WHMCS 的系統排程執行。'),
            'items' => $items,
            'links' => [],
        ];
    }

    /**
     * @return array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}
     */
    private function features(): array
    {
        $active = array_values($this->active());
        $with = static fn (\Closure $test): array => array_map(
            static fn (Settings $settings): string => $settings->method->adminLabel(),
            array_values(array_filter($active, $test))
        );
        $feature = static function (string $title, array $names, string $help): array {
            return $names === []
                ? self::item(self::INFO, AdminText::t('%s：未啟用', $title), $help, AdminText::t('未啟用'))
                : self::item(self::OK, AdminText::t('%1$s：%2$s', $title, implode(AdminText::t('、'), $names)), '', AdminText::t('已啟用'));
        };
        $switch = static fn (string $title, bool $on, string $help): array => $on
            ? self::item(self::OK, AdminText::t('%s：已啟用', $title), '', AdminText::t('已啟用'))
            : self::item(self::INFO, AdminText::t('%s：未啟用', $title), $help, AdminText::t('未啟用'));

        $items = [
            $feature(AdminText::t('漏接通知時向綠界查詢'), $with(static fn (Settings $s): bool => $s->autoQuery), AdminText::t('通知未送達時，由排程向綠界查詢訂單並補入帳。')),
            $feature(AdminText::t('款項異常的管理員通知信'), $with(static fn (Settings $s): bool => $s->adminAlert), AdminText::t('綠界已收款但未入帳、入帳失敗或退款結果不明時寄信通知管理員。')),
            $feature(AdminText::t('每日對帳'), $with(static fn (Settings $s): bool => $s->dailyStatement), AdminText::t('每日下載綠界的對帳媒體檔，與 WHMCS 的入帳紀錄比對。須先於綠界廠商管理後台設定主機的 IP。')),
            $feature(AdminText::t('信用卡撥款對帳'), $with(static fn (Settings $s): bool => $s->fundingStatement), AdminText::t('每日下載信用卡撥款對帳檔，彙總手續費與撥款金額。僅適用於正式環境。')),
            $feature(AdminText::t('繳費期限提醒'), $with(static fn (Settings $s): bool => $s->remindHours > 0), AdminText::t('ATM、超商代碼與超商條碼於繳費期限前寄信提醒客戶。')),
            $feature(AdminText::t('取號逾期通知'), $with(static fn (Settings $s): bool => $s->expiredEmail), AdminText::t('ATM、超商代碼與超商條碼於繳費期限屆滿後仍未繳費時，寄信通知客戶重新取號。')),
        ];

        $rejected = Webhook::rejected($this->overview);
        $hook = Webhook::fromValues($this->overview);
        $wanted = $hook === null ? [] : array_filter(Webhook::CATEGORIES, static fn (string $category): bool => $hook->wants($category));
        $items[] = match (true) {
            $hook === null && $rejected !== [] => self::item(self::WARN, AdminText::t('Webhook 與 Telegram 通知：設定的格式不符，通知不會傳送'), AdminText::t('請至 Addon Modules 的設定修正。')),
            $hook === null => self::item(self::INFO, AdminText::t('Webhook 與 Telegram 通知：未設定'), AdminText::t('各類通知可另傳送至 Discord、Slack、Telegram 或自訂的 Webhook 網址。'), AdminText::t('未啟用')),
            $rejected !== [] => self::item(self::WARN, AdminText::t('Webhook 與 Telegram 通知：部分設定的格式不符'), AdminText::t('格式不符的對象不會收到通知。請至 Addon Modules 的設定修正。')),
            $wanted === [] => self::item(self::WARN, AdminText::t('Webhook 與 Telegram 通知：已設定對象，尚未勾選通知類別'), AdminText::t('未勾選任何類別時不會傳送通知。請至 Addon Modules 的設定勾選。')),
            default => self::item(self::OK, AdminText::t('Webhook 與 Telegram 通知：已設定'), AdminText::t('可於總覽頁按「傳送測試訊息」確認送達。'), AdminText::t('已啟用')),
        };
        if ($hook !== null) {
            $items[] = $switch(AdminText::t('入帳通知（Webhook）'), MonthlyNotice::enabled($this->overview[PaidNotice::SETTING] ?? null), AdminText::t('款項入帳後，將帳單編號、付款方式與金額傳送至 Webhook。'));
        }
        $items[] = $switch(AdminText::t('每日摘要信'), Digest::mode($this->overview['Digest'] ?? null) !== Digest::OFF, AdminText::t('每日寄送入帳筆數、待處理事項與異常事件的摘要。'));
        $items[] = $switch(AdminText::t('月結報表信'), MonthlyNotice::enabled($this->overview[MonthlyNotice::MAIL_SETTING] ?? null), AdminText::t('每月寄送上個月各付款方式的入帳與退款，以及信用卡撥款的累計。'));
        $items[] = $switch(AdminText::t('新版本提醒'), UpdateCheck::enabled($this->overview[UpdateCheck::SETTING] ?? null), AdminText::t('每日向 GitHub 查詢一次最新發布版本。'));

        $items[] = match (true) {
            $this->invoice === null => self::item(self::INFO, AdminText::t('電子發票：未啟用 addon 模組'), AdminText::t('啟用「綠界 ECPay 電子發票」addon 模組後，可於帳單入帳時開立 B2C 電子發票。'), AdminText::t('未啟用')),
            !$this->invoice->isConfigured() => self::item(self::WARN, AdminText::t('電子發票：已啟用，尚未填寫特店編號與金鑰'), AdminText::t('電子發票的特店編號與金鑰和金流的不同，於 Addon Modules 的設定填寫。')),
            $this->invoice->testMode => self::item(self::OK, AdminText::t('電子發票：已啟用（測試模式）'), '', AdminText::t('已啟用')),
            default => self::item(self::OK, AdminText::t('電子發票：已啟用'), '', AdminText::t('已啟用')),
        };

        $channels = $with(static fn (Settings $s): bool => $s->adminAlert) !== [] || ($hook !== null && $hook->wants(Webhook::PAYMENT));
        if ($active !== [] && !$channels) {
            $items[] = self::item(
                self::INFO,
                AdminText::t('目前沒有啟用任何款項異常的通知管道'),
                AdminText::t('異常事件仍會記錄並顯示於總覽頁與後台首頁的摘要，但不會主動通知。建議至少啟用款項異常的通知信，或 Webhook、Telegram 的「款項異常」類別其中一項。'),
                AdminText::t('建議')
            );
        }

        return [
            'title' => AdminText::t('選用功能'),
            'intro' => AdminText::t('下列功能皆為選用，預設關閉。付款方式的功能於 Payment Gateways 設定，其餘於 Addon Modules 設定；各功能的說明見 README。'),
            'items' => $items,
            'links' => [
                ['href' => self::GATEWAYS_PAGE, 'label' => 'Payment Gateways'],
                ['href' => self::ADDONS_PAGE, 'label' => 'Addon Modules'],
            ],
        ];
    }

    /**
     * 上線檢查：彙整前面各步驟尚未完成的項目，並檢查是否仍為測試模式。
     *
     * @param list<array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}> $steps
     *
     * @return array{title: string, intro: string, items: list<array{state: string, text: string, help: string, tag: string}>, links: list<array{href: string, label: string}>}
     */
    private function launch(array $steps): array
    {
        $items = [];
        foreach (array_slice($steps, 0, self::BASIC_STEPS) as $i => $step) {
            $todo = self::count($step['items'], self::TODO);
            $warn = self::count($step['items'], self::WARN);
            if ($todo > 0) {
                $items[] = self::item(self::TODO, AdminText::t('步驟 %1$d「%2$s」有 %3$d 項尚未完成', $i + 1, $step['title'], $todo));
            } elseif ($warn > 0) {
                $items[] = self::item(self::WARN, AdminText::t('步驟 %1$d「%2$s」有 %3$d 項待確認', $i + 1, $step['title'], $warn));
            }
        }
        if ($items === []) {
            $items[] = self::item(self::OK, AdminText::t('步驟 1 至 %d 皆已完成', self::BASIC_STEPS));
        }

        $testing = [];
        foreach ($this->active() as $settings) {
            if ($settings->testMode) {
                $testing[] = $settings->method->adminLabel();
            }
        }
        if ($this->active() !== []) {
            $items[] = $testing === []
                ? self::item(self::OK, AdminText::t('所有付款方式皆為正式環境'))
                : self::item(
                    self::TODO,
                    AdminText::t('仍為測試模式：%s', implode(AdminText::t('、'), $testing)),
                    AdminText::t('測試模式的交易送往綠界的測試環境，不會實際收款。上線前於各付款方式的設定取消「測試模式」，並填寫正式的特店編號與金鑰。')
                );
        }

        if ($this->invoice !== null && $this->invoice->isConfigured()) {
            $items[] = $this->invoice->testMode
                ? self::item(self::TODO, AdminText::t('電子發票仍為測試模式'), AdminText::t('測試模式開立的發票不具效力。上線前於 Addon Modules 的設定取消「測試模式」，並填寫正式的發票金鑰。'))
                : self::item(self::OK, AdminText::t('電子發票為正式環境'));
        }

        $paid = $this->lastPaid();
        $items[] = $paid === null
            ? self::item(
                self::INFO,
                AdminText::t('上線後請以小額實際付款一筆，確認通知送達、帳單自動轉為 Paid。'),
                AdminText::t('另可於總覽頁的「設定清單」與測試站的設定比對。'),
                AdminText::t('建議')
            )
            : self::item(
                self::OK,
                AdminText::t('正式環境已有實際付款入帳'),
                AdminText::t('最近一次入帳：%1$s（%2$s）。另可於總覽頁的「設定清單」與測試站的設定比對。', self::time($paid['at']), $paid['label'])
            );

        return [
            'title' => AdminText::t('上線檢查'),
            'intro' => AdminText::t('切換至正式環境前的確認事項。標示為待處理的項目全部完成後，即可對外收款。'),
            'items' => $items,
            'links' => [
                ['href' => self::GATEWAYS_PAGE, 'label' => 'Payment Gateways'],
                ['href' => self::ADDONS_PAGE, 'label' => 'Addon Modules'],
            ],
        ];
    }

    /**
     * 正式環境最近一筆已入帳的交易；沒有或無法讀取時回傳 null。
     *
     * @return array{at: int, label: string}|null
     */
    private function lastPaid(): ?array
    {
        try {
            $paid = $this->lastPaid === null ? null : ($this->lastPaid)();
        } catch (\Throwable) {
            $paid = null;
        }
        if ($paid === null || $paid['at'] < 1) {
            return null;
        }

        try {
            $label = PaymentMethod::fromModule($paid['gateway'])->adminLabel();
        } catch (\Throwable) {
            $label = $paid['gateway'];
        }

        return ['at' => $paid['at'], 'label' => $label];
    }

    /**
     * 目前的設定會連線的綠界主機。
     *
     * @return list<array{purpose: string, url: string}>
     */
    public function targets(): array
    {
        return ReachCheck::targets(array_values($this->active()), $this->invoice);
    }

    /**
     * 已啟用的付款方式的通知端點。
     *
     * @return list<array{label: string, info: bool, url: ?string}>
     */
    public function endpoints(): array
    {
        return NotifyProbe::endpoints(array_values($this->active()));
    }

    /**
     * @return array<string, Settings> 已啟用的付款方式，以模組名稱為鍵
     */
    private function active(): array
    {
        if ($this->active !== null) {
            return $this->active;
        }

        $this->active = [];
        foreach (PaymentMethod::cases() as $method) {
            try {
                $settings = ($this->settings)($method->module());
            } catch (\Throwable) {
                $settings = null;
            }
            if ($settings instanceof Settings) {
                $this->active[$method->module()] = $settings;
            }
        }

        return $this->active;
    }

    /**
     * 通知網址是否可由綠界連線。格式的判定與建立訂單時相同，僅檢查網址本身，不實際連線。
     *
     * @return string 空字串為符合；port 為指定了連接埠；local 為本機或內部位址；ip 為其他 IP 位址；
     *                format 為建立訂單時不接受的格式；unknown 為無法判讀
     */
    private static function address(string $url, PaymentMethod $method): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        $host = is_array($parts) && is_string($parts['host'] ?? null) ? rtrim(strtolower(trim($parts['host'], '[]')), '.') : '';
        if ($host === '' || !in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)) {
            return 'unknown';
        }
        if (isset($parts['port'])) {
            return 'port';
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false ? 'local' : 'ip';
        }
        if (preg_match('/\A(?:[0-9.]+|0x[0-9a-f.x]*)\z/', $host) === 1) {
            return 'local';
        }
        if ($host === 'localhost' || !str_contains($host, '.') || preg_match('/\.(?:localhost|local|localdomain|test|invalid|internal|lan|home\.arpa)\z/', $host) === 1) {
            return 'local';
        }

        foreach (Gateway::notifyPaths($method) as $path) {
            if (Checkout::notifyUrl($url, $path) === null) {
                return 'format';
            }
        }

        return '';
    }

    /**
     * @return array{state: string, text: string, help: string, tag: string}
     */
    private static function item(string $state, string $text, string $help = '', ?string $tag = null): array
    {
        return ['state' => $state, 'text' => $text, 'help' => $help, 'tag' => $tag ?? self::stateName($state)];
    }

    private static function stateName(string $state): string
    {
        return match ($state) {
            self::OK => AdminText::t('完成'),
            self::TODO => AdminText::t('待處理'),
            self::WARN => AdminText::t('待確認'),
            default => AdminText::t('說明'),
        };
    }

    /**
     * @param list<array{state: string, text: string, help: string, tag: string}> $items
     */
    private static function count(array $items, string $state): int
    {
        return count(array_filter($items, static fn (array $item): bool => $item['state'] === $state));
    }

    /**
     * 步驟的狀態：有待處理的項目時為待處理，其次為待確認；僅有說明時為說明。
     *
     * @param list<array{state: string, text: string, help: string, tag: string}> $items
     */
    private static function stepState(array $items): string
    {
        foreach ([self::TODO, self::WARN, self::OK] as $state) {
            if (self::count($items, $state) > 0) {
                return $state;
            }
        }

        return self::INFO;
    }

    /**
     * 第一個有待處理項目的步驟，其次為第一個有待確認項目的步驟；皆無時為最後一步。
     *
     * @param list<string> $states
     */
    private static function firstOpen(array $states): int
    {
        foreach ([self::TODO, self::WARN] as $wanted) {
            $index = array_search($wanted, $states, true);
            if (is_int($index)) {
                return $index;
            }
        }

        return count($states) - 1;
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
