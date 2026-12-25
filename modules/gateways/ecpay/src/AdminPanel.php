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
    public const RESEND_SECONDS = InfoResend::SECONDS;

    public const STATE_PREFIX = InfoResend::STATE_PREFIX;

    private const MAX_ROWS = 20;

    /** @var array<string, array{settings: Settings, ledger: Ledger}|null> */
    private array $gateways = [];

    private ?InfoResend $resender = null;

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

            // 目前的管理員不在總覽模組設定的可執行操作的角色之內時，不提供查詢與重寄。
            $permitted = Operators::forOverview()->allowed();

            return (new self(
                $store,
                $gateway,
                new EcpayApi(new CurlHttpClient()),
                !$permitted || $sessionId === '' || $adminId === '' ? '' : $sessionId . '|' . $adminId,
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
        $html .= '<h2>' . AdminText::t('綠界 ECPay 交易紀錄') . '</h2>';
        if ($notice !== '') {
            $html .= AdminUi::box(AdminUi::INFO, '', Checkout::e($notice));
        }
        $html .= AdminUi::TABLE_OPEN . '<tr>'
            . '<th>' . AdminText::t('交易編號') . '</th>'
            . '<th>' . AdminText::t('付款方式') . '</th>'
            . '<th>' . AdminText::t('金額') . '</th>'
            . '<th>' . AdminText::t('狀態') . '</th>'
            . '<th>' . AdminText::t('繳費資訊與付款明細') . '</th>'
            . '<th>' . AdminText::t('時間') . '</th><th></th>'
            . '</tr>';
        foreach ($trades as $trade) {
            $html .= $this->row($invoiceId, $trade, $now);
        }
        $html .= AdminUi::TABLE_CLOSE;
        $html .= '<p>'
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
        if ($gateway === null || $this->resendKind($trade, $now) === null) {
            return AdminText::t('此交易沒有可寄送的繳費資訊，未寄送。');
        }

        $expected = $this->token($gateway['settings'], $invoiceId, $merchantTradeNo, self::RESEND_PARAM);
        if ($expected === null || !hash_equals($expected, $token)) {
            return AdminText::t('重寄連結已失效，請重新整理頁面後再試。');
        }

        return $this->resender()->send(['invoiceId' => $invoiceId] + $trade, $now)['message'];
    }

    /**
     * 可由目前的管理員重寄繳費資訊的交易，回傳其付款方式。
     *
     * @param array<string, mixed> $trade
     */
    private function resendKind(array $trade, int $now): ?PaymentMethod
    {
        return $this->sessionKey === '' || $this->mailer === null ? null : InfoResend::kind($trade, $now);
    }

    private function resender(): InfoResend
    {
        return $this->resender ??= new InfoResend(
            $this->store,
            fn (string $module): ?array => $this->gatewayFor($module),
            $this->mailer,
            $this->state
        );
    }

    /**
     * @param array{merchantTradeNo: string, gateway: string, merchantId: string, tradeNo: string, amount: int, paymentType: string, status: string, info: array<string, string>, expireAt: ?int, createdAt: int, updatedAt: int, nextCheckAt: ?int, details: array<string, string>, simulated: bool, paidAt: ?int, refundPending: bool, base: string} $trade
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
            $numbers[] = '<span class="textgrey">' . AdminText::t('綠界 %s', Checkout::e($trade['tradeNo'])) . '</span>';
        }

        $methods = [Checkout::e($label)];
        if ($trade['paymentType'] !== '') {
            $methods[] = '<span class="textgrey">' . Checkout::e($trade['paymentType']) . '</span>';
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
                $actions[] = '<a class="btn btn-default btn-sm" href="' . Checkout::e($url) . '">' . Checkout::e($text) . '</a>';
            }
        }

        return '<tr>'
            . '<td' . AdminUi::LEFT . '>' . implode('<br>', $numbers) . '</td>'
            . '<td>' . implode('<br>', $methods) . '</td>'
            . '<td>NT$ ' . number_format($trade['amount']) . self::baseNote($trade['base']) . '</td>'
            . '<td>' . Checkout::e(self::status($trade, $method, $now)) . '</td>'
            . '<td' . AdminUi::LEFT . '>' . implode('<br>', array_map([Checkout::class, 'e'], self::facts($trade))) . '</td>'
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

    /** 外幣帳單換算收款的交易，於金額下方列出帳單幣別的金額。 */
    private static function baseNote(string $field): string
    {
        $base = BaseAmount::parse($field);

        return $base === null ? '' : '<br><small>' . Checkout::e($base->label()) . '</small>';
    }

    /**
     * 交易狀態的顯示文字。
     *
     * @param array<string, mixed> $trade TradeStore::tradesForInvoice() 的單筆交易
     */
    public static function status(array $trade, ?PaymentMethod $method, int $now): string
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
            $facts[] = AdminText::t('銀行代碼 %1$s　帳號 %2$s', Banks::label((string) $info['BankCode'], AdminText::current()), (string) $info['vAccount']);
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
