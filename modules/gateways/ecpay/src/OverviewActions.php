<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 總覽頁的操作：傳送通知的測試訊息、測試通知網址、檢查對外連線、將異常事件或對帳差異標示為已處理或還原、重寄繳費資訊。
 *
 * 一律以 POST 送出，並帶有綁定管理員登入階段的驗證碼；驗證不符時不執行。
 * 目前的管理員不在可執行操作的 Administrator Role 之內時，不顯示操作按鈕，送出的操作亦不執行。
 * 測試訊息的內容固定，傳送至總覽 addon 模組已設定的各個對象，不受各類通知的開關與每小時上限影響。
 */
final class OverviewActions
{
    public const ACTION = 'ecpay_action';
    public const TOKEN = 'ecpay_token';
    public const RECORD = 'record';

    public const TEST = 'test';
    public const PROBE = 'probe';
    public const SETTLE = 'settle';
    public const REOPEN = 'reopen';
    public const SETTLE_DIFF = 'settle_diff';
    public const REOPEN_DIFF = 'reopen_diff';
    public const RESEND = 'resend';
    public const REACH = 'reach';

    private const ACTIONS = [self::TEST, self::PROBE, self::REACH, self::SETTLE, self::REOPEN, self::SETTLE_DIFF, self::REOPEN_DIFF, self::RESEND];

    /** 驗證碼的金鑰在狀態紀錄表中的名稱。 */
    private const KEY_STATE = 'overview-key';

    /** 最近一次測試傳送的時間在狀態紀錄表中的名稱，以及兩次測試的最短間隔（秒）。 */
    private const TEST_STATE = 'webhook-test';
    private const TEST_INTERVAL = 30;

    /** 最近一次測試通知網址的時間在狀態紀錄表中的名稱，以及兩次測試的最短間隔（秒）。 */
    private const PROBE_STATE = 'probe-at';
    private const PROBE_INTERVAL = 30;

    /** 最近一次檢查對外連線的時間在狀態紀錄表中的名稱，以及兩次檢查的最短間隔（秒）。 */
    private const REACH_STATE = 'reach-at';
    private const REACH_INTERVAL = 30;

    private const LABELS = [
        Webhook::DISCORD => 'Discord',
        Webhook::SLACK => 'Slack',
        Webhook::TELEGRAM => 'Telegram',
    ];

    private ?string $token = null;

    private ?Webhook $resolved = null;
    private bool $resolvedReady = false;

    /**
     * @param string                    $sessionKey 管理員登入階段的識別值；取不到時為空字串，不提供任何操作
     * @param string                    $whmcsToken WHMCS 的表單驗證碼，隨表單一併送出
     * @param (\Closure(): ?Webhook)|null $webhook   取得通知的傳送設定；沒有可用的對象時回傳 null
     * @param (\Closure(): list<array{label: string, info: bool, url: ?string}>)|null $endpoints 取得已啟用付款方式的通知端點
     * @param NotifyProbe|null          $probe      通知網址測試；未提供時不可測試
     * @param bool                      $permitted  目前的管理員是否可執行操作
     * @param InfoResend|null           $resend     繳費資訊的重寄；未提供時不可重寄
     * @param (\Closure(): list<array{purpose: string, url: string}>)|null $targets 取得目前的設定會連線的綠界主機
     * @param ReachCheck|null           $reach      對外連線檢查；未提供時不可檢查
     */
    public function __construct(
        private readonly StateStore $state,
        private readonly string $sessionKey,
        private readonly string $whmcsToken = '',
        private readonly ?\Closure $webhook = null,
        private readonly ?\Closure $endpoints = null,
        private readonly ?NotifyProbe $probe = null,
        private readonly bool $permitted = true,
        private readonly ?InfoResend $resend = null,
        private readonly ?\Closure $targets = null,
        private readonly ?ReachCheck $reach = null,
    ) {
    }

    /**
     * 處理表單送出的操作。不是本類別的操作時回傳 null。
     *
     * @param array<mixed> $post
     *
     * @return array{ok: bool, message: string, lines?: list<string>}|null lines 為逐項列出的補充內容
     */
    public function handle(array $post, int $now): ?array
    {
        $action = is_string($post[self::ACTION] ?? null) ? $post[self::ACTION] : '';
        if (!in_array($action, self::ACTIONS, true)) {
            return null;
        }

        if (!$this->permitted) {
            return ['ok' => false, 'message' => Operators::denied()];
        }

        if (!$this->verified($post, $now)) {
            return ['ok' => false, 'message' => AdminText::t('頁面已逾時，請重新整理後再試。')];
        }

        if ($action === self::TEST) {
            try {
                return $this->test($now);
            } catch (\Throwable) {
                return ['ok' => false, 'message' => AdminText::t('操作未能完成，請稍後再試。')];
            }
        }

        if ($action === self::PROBE) {
            try {
                return $this->probe($now);
            } catch (\Throwable) {
                return ['ok' => false, 'message' => AdminText::t('操作未能完成，請稍後再試。')];
            }
        }

        if ($action === self::REACH) {
            try {
                return $this->reach($now);
            } catch (\Throwable) {
                return ['ok' => false, 'message' => AdminText::t('操作未能完成，請稍後再試。')];
            }
        }

        $record = is_string($post[self::RECORD] ?? null) ? $post[self::RECORD] : '';
        if ($action === self::RESEND) {
            try {
                return $this->resend($record, $now);
            } catch (\Throwable) {
                return ['ok' => false, 'message' => AdminText::t('操作未能完成，請稍後再試。')];
            }
        }
        if ($action === self::SETTLE_DIFF) {
            if (!StatementCheck::settle($this->state, $record)) {
                return ['ok' => false, 'message' => AdminText::t('找不到該差異，可能已標示為已處理或已逾保留期限。')];
            }
            self::log('對帳差異已標示為已處理（' . $record . '）');

            return ['ok' => true, 'message' => AdminText::t('已標示為已處理，不再計入待處理事項。')];
        }
        if ($action === self::REOPEN_DIFF) {
            if (!StatementCheck::reopen($this->state, $record)) {
                return ['ok' => false, 'message' => AdminText::t('找不到該差異，可能已還原或已逾保留期限。')];
            }
            self::log('對帳差異已還原為未處理（' . $record . '）');

            return ['ok' => true, 'message' => AdminText::t('已還原為未處理。')];
        }
        if ($action === self::SETTLE) {
            if (!Alerts::settle($this->state, $record)) {
                return ['ok' => false, 'message' => AdminText::t('找不到該事件，可能已標示為已處理或已逾保留期限。')];
            }
            self::log('異常事件已標示為已處理（' . $record . '）');

            return ['ok' => true, 'message' => AdminText::t('已標示為已處理，不再計入待處理事項。')];
        }

        if (!Alerts::reopen($this->state, $record)) {
            return ['ok' => false, 'message' => AdminText::t('找不到該事件，可能已還原或已逾保留期限。')];
        }
        self::log('異常事件已還原為未處理（' . $record . '）');

        return ['ok' => true, 'message' => AdminText::t('已還原為未處理。')];
    }

    /**
     * 表單是否帶有與目前登入階段相符的驗證碼。
     *
     * @param array<mixed> $post
     */
    public function verified(array $post, int $now): bool
    {
        $token = is_string($post[self::TOKEN] ?? null) ? $post[self::TOKEN] : '';
        $expected = $this->token($now);

        return $expected !== '' && hash_equals($expected, $token);
    }

    /** 表單的驗證欄位。取不到登入階段時回傳空字串，表單不應顯示。 */
    public function fields(int $now): string
    {
        $token = $this->token($now);
        if ($token === '') {
            return '';
        }

        return '<input type="hidden" name="' . self::TOKEN . '" value="' . $token . '">'
            . ($this->whmcsToken === '' ? '' : '<input type="hidden" name="token" value="' . Checkout::e($this->whmcsToken) . '">');
    }

    /**
     * 操作按鈕的表單。取不到登入階段或連結時回傳空字串。
     *
     * @param string $record 事件或差異的代號與識別值；不需指定對象的操作為空字串
     * @param string $class  按鈕的類別
     */
    public function form(string $moduleLink, string $action, string $label, int $now, string $record = '', string $class = 'btn btn-default btn-sm'): string
    {
        $fields = $this->permitted ? $this->fields($now) : '';
        if ($moduleLink === '' || $fields === '') {
            return '';
        }

        return '<form method="post" action="' . Checkout::e($moduleLink) . '" style="display:inline-block;margin:0">'
            . '<input type="hidden" name="' . self::ACTION . '" value="' . Checkout::e($action) . '">'
            . $fields
            . ($record === '' ? '' : '<input type="hidden" name="' . self::RECORD . '" value="' . Checkout::e($record) . '">')
            . '<input type="submit" class="' . Checkout::e($class) . '" value="' . Checkout::e($label) . '">'
            . '</form>';
    }

    /** 是否可測試通知網址。 */
    public function canProbe(): bool
    {
        return $this->probe !== null && $this->endpoints !== null;
    }

    /** 是否可檢查對外連線。 */
    public function canReach(): bool
    {
        return $this->reach !== null && $this->targets !== null;
    }

    /** 是否有可傳送測試訊息的對象。 */
    public function canTest(): bool
    {
        return $this->target() !== null;
    }

    private function target(): ?Webhook
    {
        if (!$this->resolvedReady) {
            $this->resolvedReady = true;
            try {
                $this->resolved = $this->webhook === null ? null : ($this->webhook)();
            } catch (\Throwable) {
                $this->resolved = null;
            }
        }

        return $this->resolved;
    }

    /**
     * @return array{ok: bool, message: string}
     */
    private function test(int $now): array
    {
        $webhook = $this->target();
        if ($webhook === null) {
            return ['ok' => false, 'message' => AdminText::t('尚未設定可用的 Webhook 網址、自訂 Webhook 網址或 Telegram，未傳送測試訊息。')];
        }

        $last = (int) $this->state->get(self::TEST_STATE);
        if ($last > 0 && abs($now - $last) < self::TEST_INTERVAL) {
            return ['ok' => false, 'message' => AdminText::t('距離上次測試傳送未滿 %d 秒，請稍後再試。', self::TEST_INTERVAL)];
        }

        $this->state->put(self::TEST_STATE, (string) $now, $now);
        $results = $webhook->results(
            '綠界 ECPay：測試訊息',
            '<p>此為測試訊息，用於確認通知設定。收到此訊息表示此對象可接收模組的通知。</p>',
            Webhook::TEST,
            $now
        );

        $shown = [];
        $logged = [];
        foreach ($results as $service => $ok) {
            $label = self::LABELS[$service] ?? $service;
            $shown[] = AdminText::t('%1$s %2$s', $service === Webhook::CUSTOM ? AdminText::t('自訂 Webhook') : $label, $ok ? AdminText::t('成功') : AdminText::t('失敗'));
            $logged[] = ($service === Webhook::CUSTOM ? '自訂 Webhook' : $label) . ($ok ? ' 成功' : ' 失敗');
        }
        self::log('已傳送通知的測試訊息（' . implode('、', $logged) . '）');

        $failed = in_array(false, $results, true);

        return [
            'ok' => !$failed,
            'message' => AdminText::t('測試訊息的傳送結果：%s。', implode(AdminText::t('、'), $shown))
                . ($failed ? AdminText::t('傳送失敗時，請確認設定的內容，以及主機可透過 HTTPS 連線至該服務。') : ''),
        ];
    }

    /**
     * @return array{ok: bool, message: string, lines?: list<string>}
     */
    private function probe(int $now): array
    {
        if ($this->probe === null || $this->endpoints === null) {
            return ['ok' => false, 'message' => AdminText::t('目前無法測試通知網址。')];
        }

        $endpoints = ($this->endpoints)();
        if ($endpoints === []) {
            return ['ok' => false, 'message' => AdminText::t('尚未啟用付款方式，沒有可測試的通知網址。')];
        }

        $last = (int) $this->state->get(self::PROBE_STATE);
        if ($last > 0 && abs($now - $last) < self::PROBE_INTERVAL) {
            return ['ok' => false, 'message' => AdminText::t('距離上次測試未滿 %d 秒，請稍後再試。', self::PROBE_INTERVAL)];
        }

        $this->state->put(self::PROBE_STATE, (string) $now, $now);
        $results = $this->probe->run($endpoints);
        try {
            NotifyProbe::remember($this->state, $endpoints, $results, $now);
        } catch (\Throwable) {
            // 僅供設定精靈顯示
        }

        $passed = 0;
        $untested = 0;
        $groups = [];
        foreach ($results as $entry) {
            if ($entry['result'] === NotifyProbe::OK) {
                $passed++;

                continue;
            }
            if (in_array($entry['result'], NotifyProbe::UNTESTED, true)) {
                $untested++;
            }
            $groups[$entry['result'] . '|' . $entry['detail']][] = $entry['label'] . ($entry['info'] ? AdminText::t('（取號通知）') : '');
        }

        $lines = [];
        foreach ($groups as $key => $labels) {
            [$result, $detail] = explode('|', $key, 2);
            $lines[] = AdminText::t('%1$s：%2$s', implode(AdminText::t('、'), $labels), self::probeText($result, $detail));
        }

        $tested = count($results) - $untested;
        $failed = NotifyProbe::failures($results);
        self::log('已測試通知網址（' . $tested . ' 個端點，' . $failed . ' 個未正常回應）');

        return [
            'ok' => $failed === 0 && $tested > 0,
            'message' => AdminText::t('通知網址測試：已測試 %1$d 個端點，%2$d 個正常回應。', $tested, $passed)
                . AdminText::t('此測試由主機連線至自身的通知網址，無法驗證僅限制外部來源的防火牆、WAF 或 CDN 規則。'),
        ] + ($lines === [] ? [] : ['lines' => $lines]);
    }

    /**
     * @return array{ok: bool, message: string, lines?: list<string>}
     */
    private function reach(int $now): array
    {
        if ($this->reach === null || $this->targets === null) {
            return ['ok' => false, 'message' => AdminText::t('目前無法檢查對外連線。')];
        }

        $targets = ($this->targets)();
        if ($targets === []) {
            return ['ok' => false, 'message' => AdminText::t('尚未啟用付款方式，沒有可檢查的主機。')];
        }

        $last = (int) $this->state->get(self::REACH_STATE);
        if ($last > 0 && abs($now - $last) < self::REACH_INTERVAL) {
            return ['ok' => false, 'message' => AdminText::t('距離上次檢查未滿 %d 秒，請稍後再試。', self::REACH_INTERVAL)];
        }

        $this->state->put(self::REACH_STATE, (string) $now, $now);
        $results = $this->reach->run($targets);
        try {
            ReachCheck::remember($this->state, $targets, $results, $now);
        } catch (\Throwable) {
            // 僅供設定精靈與診斷報告顯示
        }

        $lines = [];
        foreach ($results as $entry) {
            $lines[] = AdminText::t(
                '%1$s（%2$s）：%3$s',
                $entry['host'],
                self::purposeText($entry['purpose']),
                self::reachText($entry['result'], $entry['status'])
            );
        }

        $checked = ReachCheck::checked($results);
        $failed = ReachCheck::failures($results);
        self::log('已檢查對外連線（' . $checked . ' 個主機，' . $failed . ' 個無法連線）');

        return [
            'ok' => $failed === 0 && $checked === count($targets),
            'message' => AdminText::t('對外連線檢查：已檢查 %1$d 個綠界主機，%2$d 個可連線。', $checked, $checked - $failed)
                . AdminText::t('請求不含特店編號與金鑰；此檢查不驗證金鑰，也不驗證綠界連回通知網址的方向。'),
            'lines' => $lines,
        ];
    }

    private static function purposeText(string $purpose): string
    {
        return match ($purpose) {
            ReachCheck::VENDOR => AdminText::t('對帳檔下載'),
            ReachCheck::CODE => AdminText::t('超商條碼'),
            ReachCheck::INVOICE => AdminText::t('電子發票'),
            default => AdminText::t('訂單查詢與退款'),
        };
    }

    private static function reachText(string $result, int $status): string
    {
        return match ($result) {
            ReachCheck::OK => AdminText::t('可連線（HTTP %d）。', $status),
            ReachCheck::DNS => AdminText::t('無法解析主機名稱。請確認主機的 DNS 設定。'),
            ReachCheck::REFUSED => AdminText::t('無法建立連線。請確認主機的防火牆允許對外的 HTTPS（443）連線。'),
            ReachCheck::TIMED_OUT => AdminText::t('連線逾時。請確認主機的防火牆允許對外的 HTTPS（443）連線。'),
            ReachCheck::TLS => AdminText::t('TLS 交握或憑證驗證失敗。請確認主機的 CA 憑證清單為最新，且 cURL 支援 TLS 1.2。'),
            ReachCheck::SKIPPED => AdminText::t('已達檢查時間上限，未檢查。'),
            default => AdminText::t('連線失敗。'),
        };
    }

    /**
     * 將交易的繳費資訊再寄給客戶一次。
     *
     * @param string $merchantTradeNo 特店交易編號
     *
     * @return array{ok: bool, message: string}
     */
    private function resend(string $merchantTradeNo, int $now): array
    {
        if ($this->resend === null) {
            return ['ok' => false, 'message' => AdminText::t('目前無法重寄繳費資訊。')];
        }

        $trade = $this->resend->find($merchantTradeNo);
        if ($trade === null) {
            return ['ok' => false, 'message' => AdminText::t('查無此交易的紀錄，未寄送。')];
        }

        $result = $this->resend->send($trade, $now);
        if ($result['sent']) {
            self::log('已重寄繳費資訊（帳單 #' . (int) $trade['invoiceId'] . '）');
        }

        return ['ok' => $result['sent'], 'message' => $result['message']];
    }

    private static function probeText(string $result, string $detail): string
    {
        return match ($result) {
            NotifyProbe::REDIRECT => AdminText::t('回應重新導向（HTTP %s）。請將通知網址設為最終的網址。', $detail),
            NotifyProbe::STATUS => AdminText::t('回應 HTTP %s。', $detail),
            NotifyProbe::REPLY => AdminText::t('端點回應「%s」。', $detail),
            NotifyProbe::CONTENT => AdminText::t('回應內容不是模組的回覆，可能已由登入頁、維護頁或防護機制的驗證頁取代。'),
            NotifyProbe::PLAIN => AdminText::t('網址為 http，未測試。'),
            NotifyProbe::INVALID => AdminText::t('網址不符格式，未測試。'),
            NotifyProbe::SKIPPED => AdminText::t('已達測試時間上限，未測試。'),
            default => AdminText::t('無法連線或逾時。部分主機不允許連回自身，此結果不代表綠界無法連線。'),
        };
    }

    /** 驗證碼綁定管理員的登入階段。無法取得金鑰時為空字串。 */
    private function token(int $now): string
    {
        if ($this->token !== null) {
            return $this->token;
        }
        if ($this->sessionKey === '') {
            return $this->token = '';
        }

        try {
            $key = (string) $this->state->read(self::KEY_STATE);
            if (strlen($key) < 64) {
                $this->state->put(self::KEY_STATE, bin2hex(random_bytes(32)), $now);
                $key = (string) $this->state->get(self::KEY_STATE);
            }
        } catch (\Throwable) {
            $key = '';
        }

        return $this->token = strlen($key) < 64 ? '' : hash_hmac('sha256', Digest::MODULE . '|' . $this->sessionKey, $key);
    }

    private static function log(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('ECPay 總覽：' . $message);
        }
    }
}
