<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台帳單頁的綠界交易紀錄，以及由管理員發起的單筆訂單查詢與繳費資訊重寄。
 *
 * @see https://developers.whmcs.com/hooks-reference/output/
 */
final class AdminPanel
{
    /** 帳單頁網址中要求查詢或重寄的交易編號與其驗證碼。 */
    public const QUERY_PARAM = 'ecpay_query';
    public const RESEND_PARAM = 'ecpay_resend';
    public const TOKEN_PARAM = 'ecpay_token';

    /** 同一筆交易兩次重寄的最短間隔（秒）。 */
    public const RESEND_SECONDS = 300;

    public const STATE_PREFIX = 'resend:';

    private const MAX_ROWS = 20;

    /** @var array<string, array{settings: Settings, ledger: Ledger}|null> */
    private array $gateways = [];

    /**
     * @param \Closure(string): (array{settings: Settings, ledger: Ledger}|null) $gateway    依模組名稱取得設定；未啟用時回傳 null
     * @param string                                                             $sessionKey 管理員登入階段的識別值，空字串時不提供查詢與重寄
     * @param Mailer|null                                                        $mailer     未提供時不提供重寄
     */
    public function __construct(
        private readonly TradeStore $store,
        private readonly \Closure $gateway,
        private readonly EcpayApi $api,
        private readonly string $sessionKey,
        private readonly ?Mailer $mailer = null,
        private readonly ?StateStore $state = null,
    ) {
    }

    /**
     * AdminInvoicesControlsOutput 的進入點。
     *
     * @param array<string, mixed> $vars
     */
    public static function render(array $vars, int $now): string
    {
        $invoiceId = is_numeric($vars['invoiceid'] ?? null) ? (int) $vars['invoiceid'] : 0;
        if ($invoiceId < 1) {
            return '';
        }

        try {
            $store = TradeStore::fromWhmcs();
            $active = $store->activeGateways();

            $gateway = static function (string $module) use ($active): ?array {
                if ($active !== null && !in_array($module, $active, true)) {
                    return null;
                }

                $params = getGatewayVariables($module);
                if (!is_array($params) || empty($params['type'])) {
                    return null;
                }

                return [
                    'settings' => Settings::fromParams(PaymentMethod::fromModule($module), $params),
                    'ledger' => new WhmcsLedger($module, (string) ($params['name'] ?? $module)),
                ];
            };

            $sessionId = (string) session_id();
            $adminId = is_scalar($_SESSION['adminid'] ?? null) ? (string) $_SESSION['adminid'] : '';

            return (new self(
                $store,
                $gateway,
                new EcpayApi(new CurlHttpClient()),
                $sessionId === '' || $adminId === '' ? '' : $sessionId . '|' . $adminId,
                new WhmcsMailer(),
                StateStore::fromWhmcs()
            ))->html($invoiceId, $_GET, $now);
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity('ECPay admin panel: ' . get_class($e));
            }

            return '';
        }
    }

    /**
     * @param array<mixed> $query 帳單頁的查詢參數
     */
    public function html(int $invoiceId, array $query, int $now): string
    {
        $trades = $this->store->tradesForInvoice($invoiceId, self::MAX_ROWS);
        if ($trades === []) {
            return '';
        }

        // 語言以最近一筆交易的付款方式設定為準。
        return AdminText::with(
            AdminText::forGateway((string) $trades[0]['gateway']),
            fn (): string => $this->panel($invoiceId, $trades, $query, $now)
        );
    }

    /**
     * @param list<array<string, mixed>> $trades
     * @param array<mixed>               $query
     */
    private function panel(int $invoiceId, array $trades, array $query, int $now): string
    {
        $notice = '';
        $token = $query[self::TOKEN_PARAM] ?? '';
        $token = is_string($token) ? $token : '';
        $wanted = $query[self::QUERY_PARAM] ?? null;
        $resend = $query[self::RESEND_PARAM] ?? null;
        if (is_string($wanted) && $wanted !== '') {
            $notice = $this->query($invoiceId, $trades, $wanted, $token, $now);
            $trades = $this->store->tradesForInvoice($invoiceId, self::MAX_ROWS);
        } elseif (is_string($resend) && $resend !== '') {
            $notice = $this->resend($invoiceId, $trades, $resend, $token, $now);
        }

        $html = '<div class="ecpay-admin-panel" style="margin:15px 0;text-align:left">';
        $html .= '<h3 style="font-size:15px;margin:0 0 8px">' . AdminText::t('綠界 ECPay 交易紀錄') . '</h3>';
        if ($notice !== '') {
            $html .= '<div class="alert alert-info" style="margin-bottom:8px">' . Checkout::e($notice) . '</div>';
        }
        $html .= '<table class="table table-condensed table-striped" style="width:100%"><thead><tr>'
            . '<th>' . AdminText::t('交易編號') . '</th>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th>' . AdminText::t('金額') . '</th>'
            . '<th>' . AdminText::t('狀態') . '</th>'
            . '<th>' . AdminText::t('繳費資訊與付款明細') . '</th>'
            . '<th>' . AdminText::t('時間') . '</th><th></th>'
            . '</tr></thead><tbody>';
        foreach ($trades as $trade) {
            $html .= $this->row($invoiceId, $trade, $now);
        }
        $html .= '</tbody></table>';
        $html .= '<p class="text-muted small">'
            . AdminText::t('時間為臺灣時間。「向綠界查詢」即時查詢該筆訂單，確認已付款且帳單編號、付款方式、金額相符即入帳。「重寄繳費資訊」將該筆交易的繳費資訊再寄給客戶一次。')
            . '</p>';
        $html .= '</div>';

        return $html;
    }

    /**
     * @param list<array<string, mixed>> $trades
     *
     * @return string 顯示給管理員的結果
     */
    private function query(int $invoiceId, array $trades, string $merchantTradeNo, string $token, int $now): string
    {
        $trade = null;
        foreach ($trades as $candidate) {
            if ($candidate['merchantTradeNo'] === $merchantTradeNo) {
                $trade = $candidate;
                break;
            }
        }
        if ($trade === null) {
            return AdminText::t('查無此交易的紀錄，未查詢。');
        }

        $gateway = $this->gatewayFor((string) $trade['gateway']);
        if ($gateway === null) {
            return AdminText::t('此交易的付款方式未啟用，未查詢。');
        }

        $expected = $this->token($gateway['settings'], $invoiceId, $merchantTradeNo, self::QUERY_PARAM);
        if ($expected === null || !hash_equals($expected, $token)) {
            return AdminText::t('查詢連結已失效，請重新整理頁面後再試。');
        }

        $result = (new Reconciler(
            $gateway['settings'],
            $this->store,
            $gateway['ledger'],
            $this->api
        ))->checkNow($merchantTradeNo, $now);

        return AdminText::t('交易 %s：', $merchantTradeNo) . $result;
    }

    /**
     * 將繳費資訊再寄給客戶一次。僅限帳單頁目前顯示的那一筆繳費資訊。
     *
     * @param list<array<string, mixed>> $trades
     *
     * @return string 顯示給管理員的結果
     */
    private function resend(int $invoiceId, array $trades, string $merchantTradeNo, string $token, int $now): string
    {
        $trade = null;
        foreach ($trades as $candidate) {
            if ($candidate['merchantTradeNo'] === $merchantTradeNo) {
                $trade = $candidate;
                break;
            }
        }
        if ($trade === null) {
            return AdminText::t('查無此交易的紀錄，未寄送。');
        }

        $gateway = $this->gatewayFor((string) $trade['gateway']);
        $kind = $this->resendKind($trade, $now);
        if ($gateway === null || $kind === null) {
            return AdminText::t('此交易沒有可寄送的繳費資訊，未寄送。');
        }

        $settings = $gateway['settings'];
        $expected = $this->token($settings, $invoiceId, $merchantTradeNo, self::RESEND_PARAM);
        if ($expected === null || !hash_equals($expected, $token)) {
            return AdminText::t('重寄連結已失效，請重新整理頁面後再試。');
        }
        if (!$settings->isConfigured() || !$settings->canRecord()) {
            return AdminText::t('此付款方式尚未完成設定，未寄送。');
        }

        $prefix = AdminText::t('交易 %s：', $merchantTradeNo);
        try {
            $clientId = Reminder::payer(
                $settings,
                $this->store,
                ['merchantTradeNo' => $merchantTradeNo, 'invoiceId' => $invoiceId],
                $now
            );
            if ($clientId === null) {
                return $prefix . AdminText::t('帳單已非 Unpaid 狀態，或此筆已不是帳單頁顯示的繳費資訊，未寄送。');
            }

            $name = self::STATE_PREFIX . $merchantTradeNo;
            $last = $this->state?->get($name);
            if ($last !== null && ctype_digit($last) && $now - (int) $last < self::RESEND_SECONDS && $now >= (int) $last) {
                return $prefix . AdminText::t('繳費資訊已於 %1$s 寄送，%2$d 分鐘內不重複寄送。', self::time((int) $last), (int) (self::RESEND_SECONDS / 60));
            }
            // 信件內容維持繁體中文。
            $mail = AdminText::with(AdminText::ZH, fn (): ?array => PaymentInfo::mailFor(
                $settings,
                $this->store,
                $kind,
                $trade['info'],
                $invoiceId,
                (int) $trade['amount'],
                (int) $trade['expireAt'],
                $clientId
            ));
            $sent = $mail !== null && $this->mailer !== null
                && $this->mailer->sendInvoiceMail($invoiceId, $mail['subject'], $mail['html']);
            if ($sent) {
                $this->state?->put($name, (string) $now, $now);
            }
        } catch (\Throwable) {
            $sent = false;
        }

        try {
            $gateway['ledger']->log(
                ['MerchantTradeNo' => $merchantTradeNo, 'InvoiceID' => (string) $invoiceId],
                $sent
                    ? '重寄繳費資訊：帳單 #' . $invoiceId . ' 已寄送'
                    : '重寄繳費資訊：帳單 #' . $invoiceId . ' 信件未寄出'
            );
        } catch (\Throwable) {
            // 紀錄寫入失敗不影響結果
        }

        return $prefix . ($sent ? AdminText::t('繳費資訊已寄送給客戶。') : AdminText::t('信件未能寄出，請確認 WHMCS 的郵件設定。'));
    }

    /**
     * 交易為已取號、尚未逾期的 ATM、超商代碼或超商條碼時，回傳其付款方式。
     *
     * @param array<string, mixed> $trade
     */
    private function resendKind(array $trade, int $now): ?PaymentMethod
    {
        if ($this->sessionKey === ''
            || $this->mailer === null
            || $trade['status'] !== TradeStore::STATUS_PENDING
            || $trade['info'] === []
            || $trade['expireAt'] === null
            || $trade['expireAt'] <= $now
        ) {
            return null;
        }

        try {
            $kind = PaymentMethod::fromModule((string) $trade['gateway'])->infoKind((string) $trade['paymentType']);
        } catch (\Throwable) {
            return null;
        }

        return $kind !== null && $kind->hasPaymentInfo() ? $kind : null;
    }

    /**
     * @param array{merchantTradeNo: string, gateway: string, merchantId: string, tradeNo: string, amount: int, paymentType: string, status: string, info: array<string, string>, expireAt: ?int, createdAt: int, updatedAt: int, nextCheckAt: ?int, details: array<string, string>, simulated: bool, paidAt: ?int, refundPending: bool} $trade
     */
    private function row(int $invoiceId, array $trade, int $now): string
    {
        try {
            $method = PaymentMethod::fromModule($trade['gateway']);
            $label = $method->adminLabel();
        } catch (\Throwable) {
            $method = null;
            $label = $trade['gateway'];
        }

        $numbers = [Checkout::e($trade['merchantTradeNo'])];
        if ($trade['tradeNo'] !== '') {
            $numbers[] = '<span class="text-muted">' . AdminText::t('綠界 %s', Checkout::e($trade['tradeNo'])) . '</span>';
        }

        $methods = [Checkout::e($label)];
        if ($trade['paymentType'] !== '') {
            $methods[] = '<span class="text-muted">' . Checkout::e($trade['paymentType']) . '</span>';
        }

        $times = [AdminText::t('建立 %s', self::time($trade['createdAt']))];
        if ($trade['paidAt'] !== null) {
            $times[] = AdminText::t('付款 %s', self::time($trade['paidAt']));
        }
        if ($trade['status'] !== TradeStore::STATUS_PAID && $trade['nextCheckAt'] !== null) {
            $times[] = AdminText::t('下次排程查詢 %s', self::time($trade['nextCheckAt']));
        }

        $actions = [];
        $offered = [
            self::QUERY_PARAM => $this->canQuery($trade) ? AdminText::t('向綠界查詢') : null,
            self::RESEND_PARAM => $this->resendKind($trade, $now) !== null ? AdminText::t('重寄繳費資訊') : null,
        ];
        foreach ($offered as $param => $text) {
            if ($text === null) {
                continue;
            }
            $gateway = $this->gatewayFor($trade['gateway']);
            $token = $gateway === null
                ? null
                : $this->token($gateway['settings'], $invoiceId, $trade['merchantTradeNo'], $param);
            if ($token !== null && $gateway['settings']->isConfigured() && $gateway['settings']->canRecord()) {
                $url = 'invoices.php?action=edit&id=' . $invoiceId
                    . '&' . $param . '=' . rawurlencode($trade['merchantTradeNo'])
                    . '&' . self::TOKEN_PARAM . '=' . $token;
                $actions[] = '<a class="btn btn-default btn-xs" href="' . Checkout::e($url) . '">' . Checkout::e($text) . '</a>';
            }
        }

        return '<tr>'
            . '<td>' . implode('<br>', $numbers) . '</td>'
            . '<td>' . implode('<br>', $methods) . '</td>'
            . '<td>NT$ ' . number_format($trade['amount']) . self::baseNote($trade['base'] ?? '') . '</td>'
            . '<td>' . Checkout::e(self::status($trade, $method, $now)) . '</td>'
            . '<td>' . implode('<br>', array_map([Checkout::class, 'e'], self::facts($trade))) . '</td>'
            . '<td>' . implode('<br>', array_map([Checkout::class, 'e'], $times)) . '</td>'
            . '<td>' . implode(' ', $actions) . '</td>'
            . '</tr>';
    }

    /**
     * @param array<string, mixed> $trade
     */
    private function canQuery(array $trade): bool
    {
        return $this->sessionKey !== ''
            && !$trade['simulated']
            && in_array($trade['status'], [TradeStore::STATUS_CREATED, TradeStore::STATUS_PENDING], true);
    }

    /**
     * @param array<string, mixed> $trade
     */
    /** 外幣帳單換算收款的交易，於金額下方列出帳單幣別的金額。 */
    private static function baseNote(string $field): string
    {
        $base = BaseAmount::parse($field);

        return $base === null ? '' : '<br><small>' . Checkout::e($base->label()) . '</small>';
    }

    private static function status(array $trade, ?PaymentMethod $method, int $now): string
    {
        $kind = $method?->infoKind((string) $trade['paymentType']);

        $status = match ($trade['status']) {
            TradeStore::STATUS_PAID => AdminText::t('已入帳'),
            TradeStore::STATUS_PROCESSING => AdminText::t('入帳中'),
            TradeStore::STATUS_PENDING => match (true) {
                $kind === PaymentMethod::Bnpl => AdminText::t('已送出無卡分期申請'),
                $trade['expireAt'] !== null && $trade['expireAt'] < $now => AdminText::t('已取號，已逾繳費期限'),
                default => AdminText::t('已取號，待繳費'),
            },
            default => AdminText::t('已產生付款表單，尚未收到通知'),
        };

        if ($trade['simulated']) {
            $status .= AdminText::t('（收過模擬付款通知）');
        }
        if ($trade['refundPending']) {
            $status .= AdminText::t('（有結果不明的退款）');
        }

        return $status;
    }

    /**
     * @param array<string, mixed> $trade
     *
     * @return list<string>
     */
    private static function facts(array $trade): array
    {
        $info = $trade['info'];
        $facts = [];

        if (isset($info['BankCode'], $info['vAccount'])) {
            $facts[] = AdminText::t('銀行代碼 %1$s　帳號 %2$s', (string) $info['BankCode'], (string) $info['vAccount']);
        }
        if (isset($info['PaymentNo'])) {
            $facts[] = AdminText::t('繳費代碼 %s', (string) $info['PaymentNo']);
        }
        if (isset($info['Barcode1'], $info['Barcode2'], $info['Barcode3'])) {
            $facts[] = AdminText::t('條碼 %1$s / %2$s / %3$s', (string) $info['Barcode1'], (string) $info['Barcode2'], (string) $info['Barcode3']);
        }
        if ($trade['expireAt'] !== null && $trade['status'] !== TradeStore::STATUS_PAID) {
            $facts[] = AdminText::t('繳費期限 %s', self::time($trade['expireAt']));
        }

        return array_merge($facts, PaidDetails::describe($trade['details']));
    }

    /**
     * 連結的驗證碼，綁定動作、帳單、交易與管理員的登入階段。
     */
    private function token(Settings $settings, int $invoiceId, string $merchantTradeNo, string $action): ?string
    {
        if ($this->sessionKey === '' || $settings->hashKey === '' || $settings->hashIv === '') {
            return null;
        }

        return hash_hmac(
            'sha256',
            $action . '|' . $invoiceId . '|' . $merchantTradeNo . '|' . $this->sessionKey,
            $settings->hashKey . '|' . $settings->hashIv
        );
    }

    /**
     * @return array{settings: Settings, ledger: Ledger}|null
     */
    private function gatewayFor(string $module): ?array
    {
        if (!array_key_exists($module, $this->gateways)) {
            try {
                $this->gateways[$module] = ($this->gateway)($module);
            } catch (\Throwable) {
                $this->gateways[$module] = null;
            }
        }

        return $this->gateways[$module];
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
