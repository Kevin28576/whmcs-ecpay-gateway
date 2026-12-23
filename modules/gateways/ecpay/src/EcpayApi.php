<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 查詢訂單、信用卡請退款、查詢信用卡明細、超商條碼查詢與對帳媒體檔下載。
 *
 * @see https://developers.ecpay.com.tw/2890/ 查詢訂單
 * @see https://developers.ecpay.com.tw/2885/ 信用卡請退款
 * @see https://developers.ecpay.com.tw/2894/ 查詢信用卡單筆明細記錄
 * @see https://developers.ecpay.com.tw/39086/ 超商代碼轉三段式條碼
 * @see https://developers.ecpay.com.tw/2896/ 下載特店對帳媒體檔
 */
final class EcpayApi
{
    public const QUERY_PATH = '/Cashier/QueryTradeInfo/V5';
    public const ACTION_PATH = '/CreditDetail/DoAction';
    public const CREDIT_DETAIL_PATH = '/CreditDetail/QueryTrade/V2';
    public const CVS_BARCODE_PATH = '/1.0.0/Cashier/QueryCVSBarcode';
    public const STATEMENT_PATH = '/PaymentMedia/TradeNoAio';
    public const FUNDING_PATH = '/CreditDetail/FundingReconDetail';

    /** 退刷 */
    public const ACTION_REFUND = 'R';
    /** 取消：取消尚未送出的關帳 */
    public const ACTION_CANCEL = 'E';
    /** 放棄：以訂單全額取消尚未關帳的授權 */
    public const ACTION_ABANDON = 'N';

    /** 信用卡明細的交易狀態。 */
    public const STATE_AUTHORIZED = '已授權';
    public const STATE_UNAUTHORIZED = '未授權';
    public const STATE_CANCELLED = '已取消';
    public const STATE_CLOSING = '要關帳';
    public const STATE_CLOSED = '已關帳';
    public const STATE_CLOSE_CANCELLED = '操作取消';

    private const STATES = [
        self::STATE_AUTHORIZED, self::STATE_UNAUTHORIZED, self::STATE_CANCELLED,
        self::STATE_CLOSING, self::STATE_CLOSED, self::STATE_CLOSE_CANCELLED,
    ];

    private const MAX_CLOSE_ENTRIES = 200;

    private const MAX_FIELDS = 80;
    private const MAX_VALUE_BYTES = 1024;
    private const MESSAGE_MAX = 200;

    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * 下載特店對帳媒體檔：付款日期落在指定區間、已付款的交易。
     *
     * 回應不含檢查碼，內容僅供查核。綠界限制每分鐘僅能下載一個檔案，
     * 且須先於綠界廠商管理後台的「系統介接設定」加入主機的對外 IP。
     *
     * @see https://developers.ecpay.com.tw/2896/
     *
     * @param string $beginDate 起始日期（yyyy-MM-dd，臺灣時間）
     * @param string $endDate   結束日期（yyyy-MM-dd，臺灣時間）
     *
     * @return string CSV 內容
     *
     * @throws ApiException 無法連線或回應非 HTTP 200
     */
    public function statement(Settings $settings, string $beginDate, string $endDate): string
    {
        $fields = [
            'MerchantID' => $settings->merchantId,
            // 2：依付款日期
            'DateType' => '2',
            'BeginDate' => $beginDate,
            'EndDate' => $endDate,
            // 1：已付款
            'PaymentStatus' => '1',
            // 0：第一版格式
            'MediaFormated' => '0',
            // 2：UTF-8
            'CharSet' => '2',
        ];
        $fields[CheckMacValue::FIELD] = CheckMacValue::generate($fields, $settings->hashKey, $settings->hashIv);

        $response = $this->http->download($settings->vendorHost() . self::STATEMENT_PATH, $fields);
        if ($response['status'] !== 200) {
            throw new ApiException('Unexpected HTTP status ' . $response['status']);
        }

        return $response['body'];
    }

    /**
     * 下載信用卡撥款對帳檔，範圍為指定日期撥款至特店綠界帳戶的交易。
     *
     * 回應不含檢查碼，內容僅供查核。綠界於銀行營業日 14:00 後提供資料，
     * 且須先於綠界廠商管理後台的「系統介接設定」加入主機的對外 IP。測試環境不提供此 API。
     *
     * @see https://developers.ecpay.com.tw/2898/
     *
     * @param string $date 撥款入帳日期（yyyy-MM-dd，臺灣時間）
     *
     * @return string CSV 內容
     *
     * @throws ApiException 測試模式、無法連線或回應非 HTTP 200
     */
    public function funding(Settings $settings, string $date): string
    {
        if ($settings->testMode) {
            throw new ApiException('Not available in the stage environment', notSent: true);
        }

        $fields = [
            'MerchantID' => $settings->merchantId,
            // enter：依撥款至特店綠界帳戶的日期
            'PayDateType' => 'enter',
            'StartDate' => $date,
            'EndDate' => $date,
            // 2：UTF-8
            'CharSet' => '2',
        ];
        $fields[CheckMacValue::FIELD] = CheckMacValue::generate($fields, $settings->hashKey, $settings->hashIv);

        $response = $this->http->download($settings->apiHost() . self::FUNDING_PATH, $fields);
        if ($response['status'] !== 200) {
            throw new ApiException('Unexpected HTTP status ' . $response['status']);
        }

        return $response['body'];
    }

    /**
     * 查詢訂單。回傳內容已通過檢查碼驗證，且特店編號與交易編號相符。
     *
     * @return array<string, string>
     *
     * @throws ApiException 查不到可信任的結果
     */
    public function queryTrade(Settings $settings, string $merchantTradeNo, int $now): array
    {
        $fields = [
            'MerchantID' => $settings->merchantId,
            'MerchantTradeNo' => $merchantTradeNo,
            'TimeStamp' => (string) $now,
        ];
        $fields[CheckMacValue::FIELD] = CheckMacValue::generate($fields, $settings->hashKey, $settings->hashIv);

        $response = $this->http->post($settings->apiHost() . self::QUERY_PATH, $fields);

        // 查詢過於頻繁時綠界回 HTTP 403。
        if ($response['status'] === 403) {
            throw new ApiException('ECPay is limiting requests', true);
        }
        if ($response['status'] !== 200) {
            throw new ApiException('Unexpected HTTP status ' . $response['status']);
        }

        $data = self::verified($response['body'], $settings);
        if ($data === null) {
            throw new ApiException('The response could not be verified', answered: true);
        }
        if (!hash_equals($settings->merchantId, $data['MerchantID'] ?? '')
            || ($data['MerchantTradeNo'] ?? '') !== $merchantTradeNo
        ) {
            throw new ApiException('The response is for a different trade', answered: true);
        }

        return $data;
    }

    /**
     * 以查詢一筆不存在的訂單確認特店編號與金鑰。
     *
     * 金鑰正確時綠界回覆 HTTP 200 與通過檢查碼驗證的內容；
     * 金鑰不符時 TradeStatus 為 10200073，特店編號不存在時為 10200074。
     *
     * @see https://developers.ecpay.com.tw/2890/
     *
     * @return string KeyCheck 的狀態值
     *
     * @throws ApiException 無法連線
     */
    public function credentialStatus(Settings $settings, int $now): string
    {
        $fields = [
            'MerchantID' => $settings->merchantId,
            'MerchantTradeNo' => 'KEYCHECK' . $now,
            'TimeStamp' => (string) $now,
        ];
        $fields[CheckMacValue::FIELD] = CheckMacValue::generate($fields, $settings->hashKey, $settings->hashIv);

        $response = $this->http->post($settings->apiHost() . self::QUERY_PATH, $fields);

        if ($response['status'] === 200) {
            $data = self::verified($response['body'], $settings);

            return $data !== null && hash_equals($settings->merchantId, $data['MerchantID'] ?? '')
                ? KeyCheck::VALID
                : KeyCheck::UNKNOWN;
        }

        $data = self::parse($response['body'], false, false) ?? [];

        return match ($data['TradeStatus'] ?? '') {
            '10200073' => KeyCheck::BAD_KEY,
            '10200074' => KeyCheck::BAD_MERCHANT,
            default => KeyCheck::UNKNOWN,
        };
    }

    /**
     * 信用卡請退款。
     *
     * 回應沒有檢查碼。僅帶有 RtnCode 的回應視為明確結果，
     * 逾時或無法解析的回應視為結果不明（請求可能已被處理）。
     * 確定請求未送出時 sent 為 false。
     *
     * @return array{definite: bool, ok: bool, sent: bool, code: string, message: string}
     */
    public function doAction(Settings $settings, string $merchantTradeNo, string $tradeNo, string $action, int $amount): array
    {
        $fields = [
            'MerchantID' => $settings->merchantId,
            'MerchantTradeNo' => $merchantTradeNo,
            'TradeNo' => $tradeNo,
            'Action' => $action,
            'TotalAmount' => (string) $amount,
        ];
        $fields[CheckMacValue::FIELD] = CheckMacValue::generate($fields, $settings->hashKey, $settings->hashIv);

        $unknown = ['definite' => false, 'ok' => false, 'sent' => true, 'code' => '', 'message' => ''];

        try {
            $response = $this->http->post($settings->apiHost() . self::ACTION_PATH, $fields);
        } catch (ApiException $e) {
            return array_replace($unknown, ['sent' => !$e->notSent]);
        }
        if ($response['status'] !== 200) {
            return ['code' => 'HTTP ' . $response['status']] + $unknown;
        }

        $data = self::parse($response['body'], false, false);
        if ($data === null || preg_match('/\A-?[0-9]{1,10}\z/', $data['RtnCode'] ?? '') !== 1) {
            return $unknown;
        }
        if (isset($data[CheckMacValue::FIELD])
            && !CheckMacValue::verify($data, $settings->hashKey, $settings->hashIv)
        ) {
            return $unknown;
        }
        // 回應若帶有交易編號，須與請求相同。
        if ((isset($data['MerchantTradeNo']) && $data['MerchantTradeNo'] !== $merchantTradeNo)
            || (isset($data['TradeNo']) && $data['TradeNo'] !== '' && $data['TradeNo'] !== $tradeNo)
        ) {
            return $unknown;
        }

        $message = (string) preg_replace('/[\x00-\x1F\x7F<>]+/', ' ', $data['RtnMsg'] ?? '');

        return [
            'definite' => true,
            'ok' => $data['RtnCode'] === '1',
            'sent' => true,
            'code' => $data['RtnCode'],
            'message' => mb_substr(trim($message), 0, self::MESSAGE_MAX, 'UTF-8'),
        ];
    }

    /**
     * 查詢信用卡單筆明細，取得關帳狀態與已退刷金額。
     *
     * 回應為 JSON，沒有檢查碼。關帳明細中金額為正的紀錄為關帳、為負的為退刷；
     * 交易狀態取最後一筆關帳紀錄的狀態，尚無關帳紀錄時取授權狀態。
     *
     * @param string $authId 授權單號，即付款通知的 gwsr
     *
     * @return array{state: string, amount: int, refunded: int}
     *
     * @throws ApiException 查不到可用的結果
     */
    public function creditDetail(Settings $settings, string $authId, int $amount): array
    {
        $fields = [
            'MerchantID' => $settings->merchantId,
            'CreditRefundId' => $authId,
            'CreditAmount' => (string) $amount,
            'CreditCheckCode' => $settings->creditCheckCode,
        ];
        $fields[CheckMacValue::FIELD] = CheckMacValue::generate($fields, $settings->hashKey, $settings->hashIv);

        $response = $this->http->post($settings->apiHost() . self::CREDIT_DETAIL_PATH, $fields);

        // 查詢過於頻繁時綠界回 HTTP 403。
        if ($response['status'] === 403) {
            throw new ApiException('ECPay is limiting requests', true);
        }
        if ($response['status'] !== 200) {
            throw new ApiException('Unexpected HTTP status ' . $response['status']);
        }

        $data = self::json($response['body']);
        $value = $data['RtnValue'] ?? null;
        if ($data === null || ($data['RtnMsg'] ?? '') !== '' || !is_array($value)) {
            throw new ApiException('The credit detail is not available', answered: true);
        }

        $tradeId = $value['TradeID'] ?? '';
        $tradeId = is_int($tradeId) ? (string) $tradeId : $tradeId;
        $tradeAmount = self::integer($value['amount'] ?? null);
        $state = $value['status'] ?? '';
        if (!is_string($tradeId) || preg_match('/\A[0-9]{1,16}\z/', $tradeId) !== 1
            || ltrim($tradeId, '0') !== ltrim($authId, '0')
            || $tradeAmount !== $amount
            || !is_string($state) || !in_array($state, self::STATES, true)
        ) {
            throw new ApiException('The credit detail is for a different trade', answered: true);
        }

        $entries = $value['close_data'] ?? null;
        if ($entries !== null && (!is_array($entries) || count($entries) > self::MAX_CLOSE_ENTRIES)) {
            throw new ApiException('The credit detail could not be read', answered: true);
        }

        $refunded = 0;
        foreach ($entries ?? [] as $entry) {
            $entryAmount = is_array($entry) ? self::integer($entry['amount'] ?? null) : null;
            $entryState = is_array($entry) ? ($entry['status'] ?? '') : '';
            if ($entryAmount === null || !is_string($entryState) || !in_array($entryState, self::STATES, true)) {
                throw new ApiException('The credit detail could not be read', answered: true);
            }

            if ($entryAmount > 0) {
                $state = $entryState;
            } elseif ($entryAmount < 0 && in_array($entryState, [self::STATE_CLOSING, self::STATE_CLOSED], true)) {
                $refunded += -$entryAmount;
            }
        }

        return ['state' => $state, 'amount' => $tradeAmount, 'refunded' => $refunded];
    }

    /**
     * 將超商代碼轉為三段式條碼。每次轉出的條碼有效時間為 10 分鐘。
     *
     * @param string $cvsType Settings::CVS_BARCODE_TYPES 的值
     *
     * @return array{Barcode1: string, Barcode2: string, Barcode3: string}
     *
     * @throws ApiException 無法取得條碼（含訂單已付款或已過期）
     */
    public function cvsBarcode(Settings $settings, string $paymentNo, string $cvsType, int $now): array
    {
        $encrypted = Aes::encrypt(
            ['MerchantID' => $settings->merchantId, 'PaymentNo' => $paymentNo, 'CVSType' => $cvsType],
            $settings->hashKey,
            $settings->hashIv
        );
        if ($encrypted === null) {
            throw new ApiException('The request could not be encrypted', notSent: true);
        }

        $body = json_encode([
            'MerchantID' => $settings->merchantId,
            'RqHeader' => ['Timestamp' => $now],
            'Data' => $encrypted,
        ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        $response = $this->http->postJson($settings->codeHost() . self::CVS_BARCODE_PATH, $body);
        if ($response['status'] === 403) {
            throw new ApiException('ECPay is limiting requests', true);
        }
        if ($response['status'] !== 200) {
            throw new ApiException('Unexpected HTTP status ' . $response['status']);
        }

        $outer = self::json($response['body']);
        if ($outer === null || (string) ($outer['TransCode'] ?? '') !== '1' || !is_string($outer['Data'] ?? null)) {
            throw new ApiException('The request was not accepted', answered: true);
        }

        $data = Aes::decrypt($outer['Data'], $settings->hashKey, $settings->hashIv);
        $info = $data['CVSInfo'] ?? null;
        if ($data === null
            || (string) ($data['RtnCode'] ?? '') !== '1'
            || !hash_equals($settings->merchantId, (string) ($data['MerchantID'] ?? ''))
            || (isset($data['PaymentNo']) && $data['PaymentNo'] !== $paymentNo)
            || !is_array($info)
        ) {
            throw new ApiException('The barcode is not available', answered: true);
        }

        $codes = [];
        foreach (['Barcode1', 'Barcode2', 'Barcode3'] as $name) {
            $code = $info[$name] ?? '';
            if (!is_string($code) || preg_match(PaymentInfo::BARCODE_PATTERN, $code) !== 1) {
                throw new ApiException('The barcode could not be read', answered: true);
            }
            $codes[$name] = $code;
        }

        return $codes;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function json(string $body): ?array
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }

        $data = json_decode(trim($body), true, 16);

        return is_array($data) ? $data : null;
    }

    /** 綠界以數字或數字字串表示整數。 */
    private static function integer(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_string($value) && preg_match('/\A-?[0-9]{1,10}\z/', $value) === 1 ? (int) $value : null;
    }

    /**
     * 解析回應並驗證檢查碼。
     *
     * 回應格式為以 & 串接的「名稱=值」，值未經 URL 編碼；
     * 原樣解析驗證失敗時，改以 URL 解碼後再驗證一次。
     *
     * @return array<string, string>|null
     */
    private static function verified(string $body, Settings $settings): ?array
    {
        foreach ([false, true] as $decode) {
            $data = self::parse($body, $decode);
            if ($data !== null && CheckMacValue::verify($data, $settings->hashKey, $settings->hashIv)) {
                return $data;
            }
        }

        return null;
    }

    /**
     * @param bool $strict 為 true 時，任一欄位格式不符即視為整份無效；為 false 時僅略過該欄位（訊息文字可能含 & 或 =）
     *
     * @return array<string, string>|null 格式不合時回傳 null
     */
    private static function parse(string $body, bool $decode, bool $strict = true): ?array
    {
        if (str_starts_with($body, "\xEF\xBB\xBF")) {
            $body = substr($body, 3);
        }
        $body = trim($body);
        if ($body === '' || preg_match('//u', $body) !== 1) {
            return null;
        }

        $fields = [];
        foreach (explode('&', $body) as $pair) {
            if ($pair === '') {
                continue;
            }

            $parts = explode('=', $pair, 2);
            $name = $decode ? urldecode($parts[0]) : $parts[0];
            $value = $parts[1] ?? '';
            if ($decode) {
                $value = urldecode($value);
            }

            if (preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/', $name) !== 1
                || array_key_exists($name, $fields)
                || strlen($value) > self::MAX_VALUE_BYTES
                || preg_match('//u', $value) !== 1
            ) {
                if ($strict) {
                    return null;
                }
                continue;
            }

            $fields[$name] = $value;
            if (count($fields) > self::MAX_FIELDS) {
                return null;
            }
        }

        return $fields === [] ? null : $fields;
    }
}
