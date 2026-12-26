<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 處理綠界的付款結果通知與取號結果通知。
 *
 * 先驗證來源，通過後才讀取通知內容；未通過驗證的通知不寫入資料庫。
 *
 * @see https://developers.ecpay.com.tw/2878/
 * @see https://developers.ecpay.com.tw/2881/
 */
final class CallbackHandler
{
    public const KIND_PAYMENT = 'payment';
    public const KIND_INFO = 'info';

    /** 成功回應。綠界收到其他內容會重送通知。 */
    public const ACK = '1|OK';

    private const LOG_VALUE_MAX = 200;

    /** 未通過驗證的請求，每個付款方式每小時寫入 Gateway Log 的筆數上限。 */
    public const UNVERIFIED_LOG_MAX_PER_HOUR = 60;

    private const UNVERIFIED_LOG_STATE = 'rejected:';

    /** 測試模式下通過檢查碼的通知另行計數，上限相同。 */
    private const TEST_LOG_STATE = 'tested:';

    /**
     * 僅出現在建單請求的欄位（小寫）。
     *
     * 建單表單與通知使用同一組金鑰，且表單內容對客戶可見；
     * 含有這些欄位的請求視為建單表單，檢查碼正確也不處理。
     * 檢查碼的計算不分大小寫，欄位名稱以小寫比對。
     */
    private const CHECKOUT_ONLY_FIELDS = [
        'choosepayment', 'totalamount', 'returnurl', 'encrypttype', 'merchanttradedate', 'itemname',
    ];

    /** 處理中的通知的時間。 */
    private int $now = 0;

    private const UNVERIFIED_LOG_FIELDS = [
        'MerchantID', 'MerchantTradeNo', 'TradeNo', 'RtnCode', 'TradeAmt',
        'PaymentType', 'SimulatePaid', 'CustomField1', 'CustomField2', 'CustomField3',
    ];

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly Ledger $ledger,
        private readonly ?Mailer $mailer = null,
        private readonly ?Alerts $alerts = null,
        private readonly ?StateStore $state = null,
    ) {
    }

    /**
     * @return string 要回給綠界的內容
     */
    public function handle(string $kind, string $rawBody, int $now, string $remoteAddr = ''): string
    {
        $this->now = $now;

        $post = FormBody::parse($rawBody);
        if ($post === null) {
            return '0|Bad Request';
        }

        if (!$this->settings->isConfigured()) {
            $this->logUnverified($post, $this->settings->usesPublicTestCredentials()
                ? '拒絕：正式模式不可使用綠界公開的測試特店或測試金鑰'
                : '拒絕：模組尚未設定特店編號與金鑰');

            return '0|Not Configured';
        }

        // 來源 IP 限制（選用），不取代檢查碼驗證。
        if (!IpAllowList::allows($this->settings->allowedIps, $remoteAddr)) {
            $source = (string) preg_replace('/[^0-9A-Fa-f:.]/', '?', substr($remoteAddr, 0, 45));
            $this->logUnverified($post, '拒絕：來源 IP 不在允許清單（' . $source . '）');

            return '0|IP Not Allowed';
        }

        // 驗證來源
        if (!CheckMacValue::verify($post, $this->settings->hashKey, $this->settings->hashIv)) {
            $this->logUnverified($post, '拒絕：檢查碼錯誤');

            return '0|CheckMacValue Error';
        }

        if (!hash_equals($this->settings->merchantId, $post['MerchantID'] ?? '')) {
            $this->log($post, '拒絕：特店編號不符');

            return '0|MerchantID Error';
        }

        foreach ($post as $name => $value) {
            if (in_array(strtolower((string) $name), self::CHECKOUT_ONLY_FIELDS, true)) {
                $this->logUnverified($post, '拒絕：內容為建單表單，非綠界通知');

                return '0|Invalid Field';
            }
            // 檢查碼的來源字串以「&名稱=值」串接且不跳脫：值含有此形式時，同一檢查碼可對應不同的欄位組合。
            if (preg_match('/&[A-Za-z][A-Za-z0-9_]{0,39}=/', $value) === 1) {
                $this->logUnverified($post, '拒絕：欄位值含有欄位分隔的內容');

                return '0|Invalid Field';
            }
        }

        // 建單時寫入的付款方式須與接收通知的端點一致。
        if (($post['CustomField2'] ?? '') !== $this->settings->method->module()) {
            $this->log($post, '拒絕：付款方式不符');

            return '0|Payment Method Error';
        }

        $trade = $this->trade($post);
        if ($trade === null) {
            $this->log($post, '拒絕：缺少必要欄位或格式錯誤');

            return '0|Invalid Field';
        }

        // 測試金鑰為公開資訊，檢查碼無法證明通知來自綠界：僅處理模組建立的訂單。
        if ($this->settings->testMode && $this->settings->canRecord()) {
            try {
                $mismatch = $this->testTradeMismatch($trade);
            } catch (\Throwable $e) {
                $this->log($post, '錯誤：無法核對測試模式的訂單紀錄（' . get_class($e) . '）');

                return '0|Error';
            }
            if ($mismatch !== null) {
                $this->log($post, '拒絕：' . $mismatch);

                return '0|Unknown Trade';
            }
        }

        // 以下為已通過驗證的通知
        try {
            return $kind === self::KIND_INFO
                ? $this->handleInfo($post, $trade, $now)
                : $this->handlePayment($post, $trade, $now);
        } catch (\Throwable $e) {
            $this->log($post, '錯誤：處理通知時發生例外（' . get_class($e) . '）');
            if ($kind === self::KIND_PAYMENT
                && ($post['RtnCode'] ?? '') === '1'
                && ($post['SimulatePaid'] ?? '0') === '0'
                && $this->settings->canRecord()
            ) {
                $this->alert(Alerts::BOOK_ERROR, '收到綠界的付款通知，入帳時發生例外（' . get_class($e) . '）。', $trade, $now);
            }

            // 不回 1|OK，由綠界重送。
            return '0|Error';
        }
    }

    /**
     * @param array<string, string> $post
     * @param array{invoiceId: int, merchantTradeNo: string, tradeNo: string, amount: int, paymentType: string, base: ?BaseAmount} $trade
     */
    private function handlePayment(array $post, array $trade, int $now): string
    {
        if (($post['RtnCode'] ?? '') !== '1') {
            $this->log($post, '付款未成功（RtnCode ' . $this->short($post['RtnCode'] ?? '') . '）');

            return self::ACK;
        }

        // 模擬付款不入帳。
        $simulated = $post['SimulatePaid'] ?? '0';
        if ($simulated === '1') {
            // 查詢訂單的回應無法分辨模擬付款，這筆交易停止排程查詢。
            try {
                $this->store->markSimulated(
                    $trade['merchantTradeNo'],
                    $trade['invoiceId'],
                    $this->settings->method->module(),
                    $this->settings->merchantId,
                    $trade['amount'],
                    $now,
                    $this->settings->canRecord()
                );
            } catch (\Throwable) {
                // 標記失敗不影響本次處理結果
            }
            $this->log($post, '模擬付款：未入帳');

            return self::ACK;
        }
        if ($simulated !== '0') {
            // 規格僅定義 0 與 1，其他值不入帳，交由人工確認。
            $this->log($post, '拒絕：SimulatePaid 的值無法辨識');

            return '0|Invalid Field';
        }

        if (!$this->settings->canRecord()) {
            $this->log($post, '測試模式：未入帳');

            return self::ACK;
        }

        $invoice = $this->store->invoice($trade['invoiceId']);
        if ($invoice === null) {
            $this->log($post, '拒絕：找不到帳單 #' . $trade['invoiceId']);
            $this->alert(Alerts::UNBOOKED, '收到綠界的付款通知，但 WHMCS 找不到對應的帳單，款項未入帳。', $trade, $now);

            return '0|Invoice Not Found';
        }
        if ($trade['base'] === null && $invoice['currency'] !== 'TWD') {
            $this->log($post, '拒絕：帳單 #' . $trade['invoiceId'] . ' 非新臺幣帳單，需人工處理');
            $this->alert(Alerts::UNBOOKED, '收到綠界的付款通知，但帳單非新臺幣帳單，款項未入帳。', $trade, $now);

            return '0|Currency Error';
        }
        if ($trade['base'] !== null && $invoice['currency'] !== $trade['base']->currency) {
            $this->log($post, '拒絕：帳單 #' . $trade['invoiceId'] . ' 的幣別與訂單不符，需人工處理');
            $this->alert(Alerts::UNBOOKED, '收到綠界的付款通知，但帳單的幣別與訂單不符，款項未入帳。', $trade, $now);

            return '0|Currency Error';
        }

        $outcome = (new Booker($this->store, $this->ledger))->book(
            $this->settings->method->module(),
            $this->settings->merchantId,
            $trade,
            self::fee($post['PaymentTypeChargeFee'] ?? ''),
            $now
        );

        if ($outcome === Booker::BOOKED || $outcome === Booker::ALREADY) {
            try {
                $this->store->saveDetails($trade['merchantTradeNo'], PaidDetails::fromFields($post));
                $paidAt = PaidDetails::paidAt($post);
                if ($paidAt !== null) {
                    $this->store->savePaidAt($trade['merchantTradeNo'], $paidAt);
                }
            } catch (\Throwable) {
                // 付款明細與付款時間僅供退款判斷、後台顯示與對帳，未儲存不影響入帳
            }
        }

        switch ($outcome) {
            case Booker::ALREADY:
                $this->log($post, '重複通知：先前已入帳');

                return self::ACK;

            case Booker::BUSY:
                $this->log($post, '重複通知：另一個通知正在入帳');

                return '0|Processing';

            case Booker::FAILED:
                $this->log($post, '錯誤：WHMCS 未寫入入帳紀錄');
                $this->alert(Alerts::BOOK_ERROR, '收到綠界的付款通知，但 WHMCS 未寫入入帳紀錄。', $trade, $now);

                return '0|Error';
        }

        $this->log($post, '付款成功：帳單 #' . $trade['invoiceId'] . ' 入帳 ' . ($trade['base'] === null
            ? 'NT$ ' . $trade['amount']
            : $trade['base']->label() . '（收款 NT$ ' . $trade['amount'] . '）'));

        return self::ACK;
    }

    /**
     * @param array<string, string> $post
     * @param array{invoiceId: int, merchantTradeNo: string, tradeNo: string, amount: int, paymentType: string, base: ?BaseAmount} $trade
     */
    private function handleInfo(array $post, array $trade, int $now): string
    {
        $method = $this->settings->method;

        // 全部付款方式依通知的 PaymentType 判斷實際的付款方式。
        $kind = $method->infoKind($trade['paymentType']);
        $successCode = $kind?->infoSuccessCode();
        if ($kind === null || $successCode === null) {
            if ($method === PaymentMethod::All) {
                $this->log($post, '通知已收到：此付款方式沒有需儲存的繳費資訊');

                return self::ACK;
            }
            $this->log($post, '拒絕：此付款方式沒有取號通知');

            return '0|Not Supported';
        }

        if (($post['RtnCode'] ?? '') !== $successCode) {
            $this->log($post, ($kind === PaymentMethod::Bnpl ? '無卡分期申請未成功' : '取號未成功')
                . '（RtnCode ' . $this->short($post['RtnCode'] ?? '') . '）');

            return self::ACK;
        }

        if (!$this->settings->canRecord()) {
            $this->log($post, '測試模式：未儲存繳費資訊');

            return self::ACK;
        }

        $info = PaymentInfo::fromNotification($kind, $post, $now);
        if ($info === null) {
            $this->log($post, '拒絕：繳費資訊格式不符');

            return '0|Invalid Payment Info';
        }

        $invoice = $this->store->invoice($trade['invoiceId']);
        if ($invoice === null) {
            $this->log($post, '拒絕：找不到帳單 #' . $trade['invoiceId']);

            return '0|Invoice Not Found';
        }

        $saved = $this->store->saveInfo(
            $trade['merchantTradeNo'],
            $trade['invoiceId'],
            $method->module(),
            $this->settings->merchantId,
            $trade['tradeNo'],
            $trade['amount'],
            $trade['paymentType'],
            $info['data'],
            $info['expireAt'],
            $now,
            $this->settings->autoQuery ? CheckSchedule::nextForPending($info['expireAt'], $now) : null,
            $trade['base'] === null ? '' : $trade['base']->field()
        );

        $mailNote = $saved
            ? $this->mailInfo($kind, $info, $trade, $invoice['clientId'], $now)
            : '';

        $done = $kind === PaymentMethod::Bnpl ? '已收到無卡分期申請' : '取號成功';
        $this->log($post, $saved
            ? $done . '：帳單 #' . $trade['invoiceId'] . $mailNote
            : '通知已收到：此交易入帳中或已入帳，資料未更新');

        return self::ACK;
    }

    /**
     * 取號後寄送繳費資訊給客戶。同一筆交易僅寄送一次，寄送失敗不影響通知的處理結果。
     *
     * @param array{data: array<string, string>, expireAt: int} $info
     * @param array{invoiceId: int, merchantTradeNo: string, tradeNo: string, amount: int, paymentType: string, base: ?BaseAmount} $trade
     *
     * @return string 附加於金流紀錄的說明
     */
    private function mailInfo(PaymentMethod $kind, array $info, array $trade, int $clientId, int $now): string
    {
        if (!$this->settings->infoEmail || $this->mailer === null || !$kind->hasPaymentInfo()) {
            return '';
        }

        try {
            if (!$this->store->claimMail($trade['merchantTradeNo'], $now)) {
                return '';
            }

            $mail = PaymentInfo::mailFor(
                $this->settings,
                $this->store,
                $kind,
                $info['data'],
                $trade['invoiceId'],
                $trade['amount'],
                $info['expireAt'],
                $clientId
            );

            if ($mail !== null && $this->mailer->sendInvoiceMail($trade['invoiceId'], $mail['subject'], $mail['html'])) {
                return '；已寄送繳費資訊';
            }
        } catch (\Throwable) {
            // 視同未寄出
        }

        $this->alert(Alerts::MAIL_FAILED, '客戶已取號，繳費資訊信件未能寄出。', $trade, $now);

        return '；繳費資訊信件未寄出';
    }

    /**
     * @param array{invoiceId: int, merchantTradeNo: string, tradeNo: string, amount: int, paymentType: string, base: ?BaseAmount} $trade
     */
    private function alert(string $event, string $message, array $trade, int $now): void
    {
        $this->alerts?->raise(
            $event,
            $trade['merchantTradeNo'],
            $message,
            Alerts::tradeFacts($trade['invoiceId'], $trade['merchantTradeNo'], $trade['tradeNo'], $trade['amount']),
            $now
        );
    }

    /**
     * 測試模式的通知是否對應模組建立的訂單。
     *
     * 付款表單產生時已留下紀錄、金額與紀錄相符，且帳單仍指定本付款方式的交易才處理；
     * 尚未入帳的交易另須帳單為未付款狀態。
     * 「已產生付款表單」的紀錄不比對付款方式，理由同 TradeStore::saveInfo()。
     *
     * @param array{invoiceId: int, merchantTradeNo: string, tradeNo: string, amount: int, paymentType: string, base: ?BaseAmount} $trade
     *
     * @return string|null 不符時的原因
     */
    private function testTradeMismatch(array $trade): ?string
    {
        $module = $this->settings->method->module();

        $known = $this->store->findTrade($trade['merchantTradeNo']);
        if ($known === null
            || $known['invoiceId'] !== $trade['invoiceId']
            || $known['merchantId'] !== $this->settings->merchantId
            || ($known['gateway'] !== $module && $known['status'] !== TradeStore::STATUS_CREATED)
        ) {
            return '測試模式僅處理由付款表單建立的訂單，查無這筆交易的紀錄';
        }

        if ($known['amount'] !== $trade['amount']
            || $known['base'] !== ($trade['base'] === null ? '' : $trade['base']->field())
        ) {
            return '測試模式的通知金額與付款表單的紀錄不符';
        }

        if ($this->store->invoiceGateway($trade['invoiceId']) !== $module) {
            return '測試模式僅處理指定本付款方式的帳單';
        }

        // 已入帳或入帳中的交易由後續流程回應重送的通知。
        if (in_array($known['status'], [TradeStore::STATUS_CREATED, TradeStore::STATUS_PENDING], true)) {
            $invoice = $this->store->invoice($trade['invoiceId']);
            if ($invoice === null
                || !in_array(strtolower($invoice['status']), Reconciler::OPEN_INVOICE_STATUSES, true)
            ) {
                return '測試模式僅處理 Unpaid 狀態的帳單';
            }
        }

        return null;
    }

    /**
     * 取出並檢查各類通知共通的欄位。
     *
     * @param array<string, string> $post
     *
     * @return array{invoiceId: int, merchantTradeNo: string, tradeNo: string, amount: int, paymentType: string, base: ?BaseAmount}|null
     */
    private function trade(array $post): ?array
    {
        $invoiceId = $post['CustomField1'] ?? '';
        $merchantTradeNo = $post['MerchantTradeNo'] ?? '';
        $tradeNo = $post['TradeNo'] ?? '';
        $amount = $post['TradeAmt'] ?? '';
        $paymentType = $post['PaymentType'] ?? '';

        if (preg_match('/\A[1-9][0-9]{0,9}\z/', $invoiceId) !== 1
            || preg_match('/\A[0-9A-Za-z]{1,20}\z/', $merchantTradeNo) !== 1
            || preg_match('/\A[0-9A-Za-z]{1,20}\z/', $tradeNo) !== 1
            // 金額須為正整數；WHMCS 會將 0 或空值視為付清全額。
            || preg_match('/\A[1-9][0-9]{0,8}\z/', $amount) !== 1
            || preg_match('/\A[0-9A-Za-z_]{1,50}\z/', $paymentType) !== 1
            || !isset($post['RtnCode'])
        ) {
            return null;
        }

        // 交易編號結尾須為帳單編號。
        if (!str_ends_with($merchantTradeNo, $invoiceId)) {
            return null;
        }

        // 外幣帳單換算收款的訂單帶有帳單幣別金額。
        $base = null;
        if (($post['CustomField3'] ?? '') !== '') {
            $base = BaseAmount::parse($post['CustomField3']);
            if ($base === null) {
                return null;
            }
        }

        return [
            'invoiceId' => (int) $invoiceId,
            'merchantTradeNo' => $merchantTradeNo,
            'tradeNo' => $tradeNo,
            'amount' => (int) $amount,
            'paymentType' => $paymentType,
            'base' => $base,
        ];
    }

    /** 綠界回報的手續費；格式不符時視為未提供。 */
    public static function fee(string $fee): string
    {
        return preg_match('/\A[0-9]{1,9}(?:\.[0-9]{1,4})?\z/', $fee) === 1 ? $fee : '0';
    }

    /**
     * 未通過驗證的通知僅記錄部分欄位，且只保留英數字。
     *
     * @param array<string, string> $post
     * @param bool $tested 測試模式下通過檢查碼的通知；與未通過驗證的請求分開計數
     */
    private function logUnverified(array $post, string $status, bool $tested = false): void
    {
        // 缺少檢查碼或交易編號的請求不記錄。
        if (preg_match('/\A[0-9A-Fa-f]{64}\z/', $post[CheckMacValue::FIELD] ?? '') !== 1
            || preg_match('/\A[0-9A-Za-z]{1,20}\z/', $post['MerchantTradeNo'] ?? '') !== 1
        ) {
            return;
        }

        $count = $this->countLogged($tested ? self::TEST_LOG_STATE : self::UNVERIFIED_LOG_STATE);
        if ($count > self::UNVERIFIED_LOG_MAX_PER_HOUR) {
            return;
        }
        if ($count === self::UNVERIFIED_LOG_MAX_PER_HOUR) {
            $status .= '（' . ($tested ? '測試模式的通知' : '未通過驗證的請求') . '已達每小時 '
                . self::UNVERIFIED_LOG_MAX_PER_HOUR . ' 筆的紀錄上限，本小時內不再記錄）';
        }

        $data = [];
        foreach (self::UNVERIFIED_LOG_FIELDS as $name) {
            if (isset($post[$name])) {
                $value = (string) preg_replace('/[^0-9A-Za-z_.\-]/', '?', $post[$name]);
                $data[$name] = substr($value, 0, 50);
            }
        }

        try {
            $this->ledger->log($data, $status);
        } catch (\Throwable) {
            // 紀錄寫入失敗不影響處理結果
        }
    }

    /**
     * @param array<string, string> $post
     */
    private function log(array $post, string $status): void
    {
        // 測試金鑰為公開資訊，測試模式下通過檢查碼的通知不代表來自綠界。
        if ($this->settings->testMode) {
            $this->logUnverified($post, $status, true);

            return;
        }

        $data = [];
        foreach ($post as $name => $value) {
            if ($name === CheckMacValue::FIELD) {
                continue;
            }
            $data[(string) $name] = $this->short($value);
        }

        try {
            $this->ledger->log($data, $status);
        } catch (\Throwable) {
            // 紀錄寫入失敗不影響處理結果
        }
    }

    /**
     * 本小時內以部分欄位記錄的筆數（含本次）。無法計數時回傳 0，不限制。
     *
     * 每個付款方式一筆狀態紀錄，內容為「小時序號:筆數」。
     *
     * @param string $prefix 狀態名稱的前綴
     */
    private function countLogged(string $prefix): int
    {
        if ($this->state === null) {
            return 0;
        }

        try {
            $name = $prefix . $this->settings->method->module();
            $hour = intdiv($this->now, 3600);
            $parts = explode(':', (string) $this->state->get($name), 2);
            $count = count($parts) === 2 && $parts[0] === (string) $hour ? (int) $parts[1] : 0;
            if ($count > self::UNVERIFIED_LOG_MAX_PER_HOUR) {
                return $count;
            }

            $this->state->put($name, $hour . ':' . ($count + 1), $this->now);

            return $count + 1;
        } catch (\Throwable) {
            return 0;
        }
    }

    private function short(string $value): string
    {
        return mb_strlen($value, 'UTF-8') > self::LOG_VALUE_MAX
            ? mb_substr($value, 0, self::LOG_VALUE_MAX, 'UTF-8') . '…'
            : $value;
    }
}
