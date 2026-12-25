<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 付款通知未送達時，向綠界查詢訂單並補入帳。由 WHMCS 排程執行。
 *
 * 僅查詢模組記錄的交易編號。查詢結果須通過檢查碼驗證，
 * 且帳單編號、付款方式、金額與記錄相符才入帳。
 * 入帳流程與付款通知相同。
 *
 * @see https://developers.ecpay.com.tw/2890/
 */
final class Reconciler
{
    /** 每次排程的查詢筆數上限。 */
    public const MAX_PER_RUN = 10;

    /** 每次排程的執行時間上限（秒）。 */
    private const TIME_BUDGET = 25;

    /** 查詢間隔（微秒）。 */
    private const PAUSE = 250000;

    /** 綠界回 HTTP 403 後暫停查詢的時間（秒）。 */
    private const RATE_LIMIT_PAUSE = 2100;
    private const ERROR_PAUSE = 900;
    private const RETRY_PAUSE = 600;

    /** 未收到任何通知的付款表單紀錄保留時間（秒）。 */
    private const KEEP_CREATED_SECONDS = 30 * 86400;

    /** 交易建立超過此時間即停止查詢，略長於 ATM 最長繳費期限（60 天）。 */
    private const KEEP_CHECKS_SECONDS = 90 * 86400;

    /** 輪替付款方式查詢順序的間隔（秒）。 */
    private const ROTATE_SECONDS = 300;

    /** 查詢訂單回應的 TradeStatus。 */
    private const TRADE_PAID = '1';
    private const TRADE_NOT_FOUND = '10200047';

    /** 處理已付款交易的結果。 */
    private const RESULT_BOOKED = 'booked';
    private const RESULT_ALREADY = 'already';
    private const RESULT_BUSY = 'busy';
    private const RESULT_MISMATCH = 'mismatch';
    private const RESULT_NO_INVOICE = 'no_invoice';
    private const RESULT_CLOSED = 'closed';
    private const RESULT_OTHER_GATEWAY = 'other_gateway';
    private const RESULT_ERROR = 'error';

    /** 僅處理這些狀態的帳單，其他狀態交由人工確認。 */
    public const OPEN_INVOICE_STATUSES = ['unpaid', 'payment pending'];

    /** 本輪是否遭綠界限制查詢頻率。 */
    private bool $rateLimited = false;

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly Ledger $ledger,
        private readonly EcpayApi $api,
        private readonly int $pause = 0,
        private readonly ?Alerts $alerts = null,
    ) {
    }

    /**
     * 排程進入點：逐一處理已啟用且開啟排程查詢的付款方式。
     */
    public static function runAll(int $now): void
    {
        $store = TradeStore::fromWhmcs();

        try {
            $store->pruneCreated($now - self::KEEP_CREATED_SECONDS);
            $store->expireChecks($now - self::KEEP_CHECKS_SECONDS);
            $store->settleStaleClaims($now);
        } catch (\Throwable $e) {
            // 清理失敗不影響查詢
            if (function_exists('logActivity')) {
                logActivity('ECPay reconcile (cleanup): ' . get_class($e));
            }
        }

        if (!$store->hasDueChecks($now)) {
            return;
        }

        $api = new EcpayApi(new CurlHttpClient());
        $deadline = microtime(true) + self::TIME_BUDGET;
        $budget = self::MAX_PER_RUN;
        $active = $store->activeGateways();

        foreach (self::rotated(PaymentMethod::cases(), $now) as $method) {
            if ($budget < 1 || microtime(true) >= $deadline) {
                break;
            }

            $module = $method->module();
            if ($active !== null && !in_array($module, $active, true)) {
                continue;
            }

            try {
                $params = getGatewayVariables($module);
                if (!is_array($params) || empty($params['type'])) {
                    continue;
                }

                $settings = Settings::fromParams($method, $params);
                $reconciler = new self(
                    $settings,
                    $store,
                    new WhmcsLedger($module, (string) ($params['name'] ?? $module)),
                    $api,
                    self::PAUSE,
                    Alerts::forSettings($settings)
                );
                $budget -= $reconciler->run($now, $budget, $deadline);

                // 頻率限制以特店為單位，本輪不再查詢其他付款方式。
                if ($reconciler->wasRateLimited()) {
                    $store->deferChecks(null, $now + self::RATE_LIMIT_PAUSE);
                    break;
                }
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay reconcile (' . $module . '): ' . get_class($e));
                }
            }
        }
    }

    /**
     * 依時間輪替付款方式的順序，分散每輪的查詢額度。
     *
     * @param list<PaymentMethod> $methods
     *
     * @return list<PaymentMethod>
     */
    public static function rotated(array $methods, int $now): array
    {
        $offset = intdiv($now, self::ROTATE_SECONDS) % count($methods);

        return array_merge(array_slice($methods, $offset), array_slice($methods, 0, $offset));
    }

    public function wasRateLimited(): bool
    {
        return $this->rateLimited;
    }

    /**
     * @return int 這次向綠界查了幾筆
     */
    public function run(int $now, int $limit, float $deadline = INF): int
    {
        if ($limit < 1
            || !$this->settings->autoQuery
            || !$this->settings->isConfigured()
            || !$this->settings->canRecord()
        ) {
            return 0;
        }

        $module = $this->settings->method->module();
        $queried = 0;
        $this->rateLimited = false;

        foreach ($this->store->dueChecks($module, $this->settings->merchantId, $now, $limit) as $row) {
            if (microtime(true) >= $deadline) {
                break;
            }
            if ($queried > 0 && $this->pause > 0) {
                usleep($this->pause);
            }
            $queried++;

            try {
                $data = $this->api->queryTrade($this->settings, $row['merchantTradeNo'], $now);
            } catch (ApiException $e) {
                if ($e->answered) {
                    // 綠界有回應但驗證失敗：僅此筆計為已查詢並排定下次時間，其餘照常。
                    $this->store->scheduleCheck($row['merchantTradeNo'], $this->next($row, $now));
                    $this->log($row, [], '補查失敗：綠界的回應未通過驗證，將依時間表再次查詢。'
                        . '若每一筆皆如此，請確認特店編號、HashKey、HashIV');
                    continue;
                }

                // 無法連線或遭限制頻率：延後此付款方式的全部查詢，結束本輪。
                $this->rateLimited = $e->rateLimited;
                $this->store->deferChecks($module, $now + ($e->rateLimited ? self::RATE_LIMIT_PAUSE : self::ERROR_PAUSE));
                $this->log($row, [], $e->rateLimited
                    ? '補查暫停：綠界回應查詢過於頻繁，約 35 分鐘後重試'
                    : '補查失敗：無法連線至綠界，15 分鐘後重試');
                break;
            }

            $this->apply($row, $data, $now);
        }

        return $queried;
    }

    /**
     * 由管理員於後台帳單頁發起的單筆查詢。不受「漏接通知時向綠界查詢」設定限制，
     * 驗證與入帳規則同排程查詢；綠界回報尚未付款時不變更查詢時間表。
     *
     * @return string 顯示給管理員的結果
     */
    public function checkNow(string $merchantTradeNo, int $now): string
    {
        if (!$this->settings->isConfigured()) {
            return AdminText::t('此付款方式尚未設定特店編號與金鑰，未查詢。');
        }
        if (!$this->settings->canRecord()) {
            return AdminText::t('測試模式僅記錄通知、不入帳，未查詢。');
        }

        $row = $this->store->findTrade($merchantTradeNo);
        if ($row === null
            || $row['gateway'] !== $this->settings->method->module()
            || $row['merchantId'] !== $this->settings->merchantId
        ) {
            return AdminText::t('查無此交易的紀錄，或交易不屬於目前設定的特店，未查詢。');
        }
        if ($row['status'] === TradeStore::STATUS_PAID) {
            return AdminText::t('此交易已入帳。');
        }
        if ($row['status'] === TradeStore::STATUS_PROCESSING) {
            return AdminText::t('此交易正在入帳，請稍後重新整理。');
        }
        if ($row['simulated']) {
            return AdminText::t('此交易收過模擬付款通知，查詢結果無法分辨模擬付款，不提供查詢入帳。');
        }

        try {
            $data = $this->api->queryTrade($this->settings, $merchantTradeNo, $now);
        } catch (ApiException $e) {
            if ($e->answered) {
                return AdminText::t('綠界的回應未通過驗證，請確認特店編號、HashKey、HashIV。');
            }

            return $e->rateLimited
                ? AdminText::t('綠界回應查詢過於頻繁，請於約 35 分鐘後再試。')
                : AdminText::t('無法連線至綠界，請稍後再試。');
        }

        $status = $data['TradeStatus'] ?? '';
        if ($status !== self::TRADE_PAID) {
            return match ($status) {
                '0' => AdminText::t('綠界回報：訂單已成立，尚未付款。'),
                self::TRADE_NOT_FOUND => AdminText::t('綠界回報：查無此訂單，客戶可能未進入付款頁。'),
                default => AdminText::t(
                    '綠界回報：尚未付款（TradeStatus %s）。',
                    substr((string) preg_replace('/[^0-9A-Za-z]/', '?', $status), 0, 20)
                ),
            };
        }

        return match ($this->paid($row, $data, $now)) {
            self::RESULT_BOOKED => AdminText::t(
                '綠界回報已付款，帳單 #%s 已入帳 NT$ %s。請重新整理頁面。',
                (string) $row['invoiceId'],
                number_format($row['amount'])
            ),
            self::RESULT_ALREADY => AdminText::t('綠界回報已付款，此交易先前已入帳。請重新整理頁面。'),
            self::RESULT_BUSY => AdminText::t('綠界回報已付款，另一個程序正在入帳，請稍後重新整理。'),
            self::RESULT_MISMATCH => AdminText::t('綠界回報已付款，但帳單編號、付款方式或金額與交易紀錄不符，未入帳，需人工確認。'),
            self::RESULT_NO_INVOICE => AdminText::t('綠界回報已付款，但查無帳單或帳單非新臺幣，未入帳，需人工確認。'),
            self::RESULT_CLOSED => AdminText::t('綠界回報已付款，但帳單不是 Unpaid 狀態，未入帳。請確認是否已以其他方式收款，避免重複入帳。'),
            self::RESULT_OTHER_GATEWAY => AdminText::t('綠界回報已付款，但帳單未指定此付款方式。測試模式僅入帳指定此付款方式的帳單，未入帳。'),
            default => AdminText::t('綠界回報已付款，但入帳時發生錯誤，詳見 Gateway Log。'),
        };
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, status: string, amount: int, createdAt: int, expireAt: ?int, checks: int, base: string} $row
     * @param array<string, string> $data 已驗證的查詢結果
     */
    private function apply(array $row, array $data, int $now): void
    {
        $status = $data['TradeStatus'] ?? '';

        if ($status === self::TRADE_PAID) {
            $this->paid($row, $data, $now);

            return;
        }

        // 第二次仍查無訂單：略過中間各次，僅保留時間表上的最後一次。
        if ($status === self::TRADE_NOT_FOUND
            && $row['status'] === TradeStore::STATUS_CREATED
            && $row['checks'] >= 1
        ) {
            $this->store->scheduleCheck(
                $row['merchantTradeNo'],
                CheckSchedule::lastForCreated($this->settings->method, $row['createdAt'], $now)
            );

            return;
        }

        $this->store->scheduleCheck($row['merchantTradeNo'], $this->next($row, $now));
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, status: string, amount: int, createdAt: int, expireAt: ?int, checks: int, base: string} $row
     * @param array<string, string> $data
     *
     * @return string 本類別的 RESULT_ 常數之一
     */
    private function paid(array $row, array $data, int $now): string
    {
        $module = $this->settings->method->module();
        $tradeNo = $data['TradeNo'] ?? '';
        $amount = $data['TradeAmt'] ?? '';
        $paymentType = $data['PaymentType'] ?? '';

        // 帳單編號、付款方式、金額須與記錄相符。
        if (($data['CustomField1'] ?? '') !== (string) $row['invoiceId']
            || ($data['CustomField2'] ?? '') !== $module
            || preg_match('/\A[0-9A-Za-z]{1,20}\z/', $tradeNo) !== 1
            || preg_match('/\A[1-9][0-9]{0,8}\z/', $amount) !== 1
            || preg_match('/\A[0-9A-Za-z_]{1,50}\z/', $paymentType) !== 1
            || (int) $amount !== $row['amount']
            || ($data['CustomField3'] ?? '') !== $row['base']
        ) {
            $this->store->scheduleCheck($row['merchantTradeNo'], null);
            $this->log($row, $data, '補查：綠界回報已付款，但內容與交易紀錄不符，未入帳，需人工確認');
            $this->alert(Alerts::UNBOOKED, '向綠界查詢訂單的結果為已付款，但帳單編號、付款方式或金額與交易紀錄不符，款項未入帳。', $row, $data, $now);

            return self::RESULT_MISMATCH;
        }

        // 查詢前通知可能已先行入帳。
        if ($this->store->isPaid($row['merchantTradeNo']) || $this->store->transactionExists($tradeNo)) {
            $this->store->completePayment($row['merchantTradeNo'], $now);

            return self::RESULT_ALREADY;
        }

        // 外幣帳單換算收款的訂單帶有帳單幣別金額，帳單幣別須與其相符。
        $base = BaseAmount::parse($row['base']);
        if ($row['base'] !== '' && $base === null) {
            $this->store->scheduleCheck($row['merchantTradeNo'], null);
            $this->log($row, $data, '補查：綠界回報已付款，但交易紀錄的帳單幣別金額無法辨識，未入帳，需人工確認');
            $this->alert(Alerts::UNBOOKED, '向綠界查詢訂單的結果為已付款，但交易紀錄的帳單幣別金額無法辨識，款項未入帳。', $row, $data, $now);

            return self::RESULT_MISMATCH;
        }

        $invoice = $this->store->invoice($row['invoiceId']);
        if ($invoice === null || $invoice['currency'] !== ($base === null ? 'TWD' : $base->currency)) {
            $this->store->scheduleCheck($row['merchantTradeNo'], null);
            $this->log($row, $data, '補查：綠界回報已付款，但查無帳單或帳單幣別不符，未入帳，需人工確認');
            $this->alert(Alerts::UNBOOKED, '向綠界查詢訂單的結果為已付款，但查無帳單或帳單幣別不符，款項未入帳。', $row, $data, $now);

            return self::RESULT_NO_INVOICE;
        }

        // 測試特店為公開共用：測試模式僅入帳仍指定本付款方式的帳單。
        if ($this->settings->testMode && $this->store->invoiceGateway($row['invoiceId']) !== $module) {
            $this->store->scheduleCheck($row['merchantTradeNo'], null);
            $this->log($row, $data, '補查：測試模式僅處理指定本付款方式的帳單，未入帳');

            return self::RESULT_OTHER_GATEWAY;
        }

        // 帳單可能已由人工處理，避免重複收款。
        if (!in_array(strtolower($invoice['status']), self::OPEN_INVOICE_STATUSES, true)) {
            $this->store->scheduleCheck($row['merchantTradeNo'], null);
            $this->log($row, $data, '補查：綠界回報已付款，但帳單 #' . $row['invoiceId'] . ' 不是 Unpaid 狀態，未入帳，需人工確認');
            $this->alert(Alerts::UNBOOKED, '向綠界查詢訂單的結果為已付款，但帳單不是 Unpaid 狀態，款項未入帳。請確認是否已以其他方式收款。', $row, $data, $now);

            return self::RESULT_CLOSED;
        }

        try {
            $outcome = (new Booker($this->store, $this->ledger))->book(
                $module,
                $this->settings->merchantId,
                [
                    'invoiceId' => $row['invoiceId'],
                    'merchantTradeNo' => $row['merchantTradeNo'],
                    'tradeNo' => $tradeNo,
                    'amount' => (int) $amount,
                    'paymentType' => $paymentType,
                    'base' => $base,
                ],
                CallbackHandler::fee($data['PaymentTypeChargeFee'] ?? ''),
                $now
            );
        } catch (\Throwable $e) {
            // 入帳失敗：延後重試。
            $this->store->scheduleCheck($row['merchantTradeNo'], $now + self::RETRY_PAUSE);
            $this->log($row, $data, '補查錯誤：入帳時發生例外（' . get_class($e) . '）');
            $this->alert(Alerts::BOOK_ERROR, '向綠界查詢訂單的結果為已付款，入帳時發生例外（' . get_class($e) . '）。', $row, $data, $now);

            return self::RESULT_ERROR;
        }

        switch ($outcome) {
            case Booker::BOOKED:
                try {
                    $this->store->saveDetails($row['merchantTradeNo'], PaidDetails::fromFields($data));
                    $paidAt = PaidDetails::paidAt($data);
                    if ($paidAt !== null) {
                        $this->store->savePaidAt($row['merchantTradeNo'], $paidAt);
                    }
                } catch (\Throwable) {
                    // 付款明細與付款時間僅供退款判斷、後台顯示與對帳，未儲存不影響入帳
                }
                $this->log($row, $data, '補查入帳：未收到付款通知，經向綠界查詢確認已付款，帳單 #'
                    . $row['invoiceId'] . ' 入帳 ' . ($base === null
                        ? 'NT$ ' . (int) $amount
                        : $base->label() . '（收款 NT$ ' . (int) $amount . '）'));

                return self::RESULT_BOOKED;

            case Booker::ALREADY:
                return self::RESULT_ALREADY;

            case Booker::BUSY:
                $this->store->scheduleCheck($row['merchantTradeNo'], $now + self::RETRY_PAUSE);

                return self::RESULT_BUSY;

            default:
                $this->store->scheduleCheck($row['merchantTradeNo'], $now + self::RETRY_PAUSE);
                $this->log($row, $data, '補查錯誤：WHMCS 未寫入入帳紀錄');
                $this->alert(Alerts::BOOK_ERROR, '向綠界查詢訂單的結果為已付款，但 WHMCS 未寫入入帳紀錄。', $row, $data, $now);

                return self::RESULT_ERROR;
        }
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, status: string, amount: int, createdAt: int, expireAt: ?int, checks: int, base: string} $row
     * @param array<string, string> $data
     */
    private function alert(string $event, string $message, array $row, array $data, int $now): void
    {
        $tradeNo = $data['TradeNo'] ?? '';

        $this->alerts?->raise(
            $event,
            $row['merchantTradeNo'],
            $message,
            Alerts::tradeFacts(
                $row['invoiceId'],
                $row['merchantTradeNo'],
                preg_match('/\A[0-9A-Za-z]{1,20}\z/', $tradeNo) === 1 ? $tradeNo : '',
                $row['amount']
            ),
            $now
        );
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, status: string, amount: int, createdAt: int, expireAt: ?int, checks: int, base: string} $row
     */
    private function next(array $row, int $now): ?int
    {
        return $row['status'] === TradeStore::STATUS_PENDING
            ? CheckSchedule::nextForPending($row['expireAt'], $now)
            : CheckSchedule::nextForCreated($this->settings->method, $row['createdAt'], $now);
    }

    /**
     * @param array{merchantTradeNo: string, invoiceId: int, status: string, amount: int, createdAt: int, expireAt: ?int, checks: int, base: string} $row
     * @param array<string, string> $data
     */
    private function log(array $row, array $data, string $status): void
    {
        $entry = [
            'MerchantTradeNo' => $row['merchantTradeNo'],
            'InvoiceID' => (string) $row['invoiceId'],
        ];
        foreach (['TradeNo', 'TradeAmt', 'PaymentType', 'PaymentDate', 'TradeStatus'] as $name) {
            if (isset($data[$name])) {
                $value = (string) preg_replace('/[^0-9A-Za-z_.\-\/: ]/', '?', $data[$name]);
                $entry[$name] = substr($value, 0, 50);
            }
        }

        try {
            $this->ledger->log($entry, $status);
        } catch (\Throwable) {
            // 紀錄寫入失敗不影響查詢
        }
    }
}
