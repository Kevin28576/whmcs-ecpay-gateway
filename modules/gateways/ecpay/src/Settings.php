<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 單一付款方式的設定值，取自 WHMCS 傳入的 $params。
 */
final class Settings
{
    public const PRODUCTION_HOST = 'https://payment.ecpay.com.tw';
    public const STAGE_HOST = 'https://payment-stage.ecpay.com.tw';

    public const PRODUCTION_URL = self::PRODUCTION_HOST . '/Cashier/AioCheckOut/V5';
    public const STAGE_URL = self::STAGE_HOST . '/Cashier/AioCheckOut/V5';

    /** 超商條碼查詢 API 的主機。 */
    public const PRODUCTION_CODE_HOST = 'https://ecpayment.ecpay.com.tw';
    public const STAGE_CODE_HOST = 'https://ecpayment-stage.ecpay.com.tw';

    /** 廠商管理後台的主機。 */
    public const PRODUCTION_VENDOR_HOST = 'https://vendor.ecpay.com.tw';
    public const STAGE_VENDOR_HOST = 'https://vendor-stage.ecpay.com.tw';

    /** 繳費期限提醒可設定的最長提前時間（小時）。 */
    public const REMIND_HOURS_MAX = 720;

    /**
     * 綠界公開的測試特店。
     * @see https://developers.ecpay.com.tw/2856/
     */
    public const STAGE_MERCHANT_ID = '3002607';
    public const STAGE_HASH_KEY = 'pwFHCqoQZGmho4w6';
    public const STAGE_HASH_IV = 'EkRm7iFT261dpevs';

    /**
     * 測試特店的商家檢查碼，取自綠界官方 SDK 的查詢信用卡明細範例。
     * @see https://developers.ecpay.com.tw/2894/
     */
    public const STAGE_CREDIT_CHECK_CODE = '62861749';

    /**
     * 綠界各服務公開的測試特店與金鑰。正式模式不接受這些值。
     */
    private const PUBLIC_TEST_MERCHANT_IDS = [
        '3002607', '3002599', '3003008', '2000132', '2000933', '2000214', '3085340',
    ];
    private const PUBLIC_TEST_HASH_KEYS = [
        'pwFHCqoQZGmho4w6', '5294y06JbISpM5x9', 'XBERn1YOvpM9nfZc', 'ejCk326UnaZWKisg', 'HwiqPsywG1hLQNuN',
    ];

    public const DECIMAL_CEIL = 'ceil';
    public const DECIMAL_BLOCK = 'block';

    public const DEFAULT_ITEM_NAME = '{company} Invoice {invoiceid}';

    /**
     * 可設定的分期期數。3、6、12、18、24 為一般分期，其餘依特店與銀行的合約；
     * 未開通的期數由綠界改為一次付清。
     *
     * @see https://developers.ecpay.com.tw/2870/
     */
    public const INSTALLMENT_PERIODS = [3, 5, 6, 8, 9, 10, 12, 18, 24, 30];
    public const DEFAULT_INSTALLMENTS = '3,6,12';

    /**
     * 電子支付可指定的子付款方式（ChooseSubPayment）；未指定時由客戶在綠界付款頁選擇。
     *
     * @see https://developers.ecpay.com.tw/5679/
     */
    public const DIGITAL_SUB_PAYMENTS = ['Jkopay', 'iPASS'];

    /**
     * ATM 與 WebATM 可指定的銀行（ChooseSubPayment）。僅列出綠界文件中標示為提供中的項目。
     *
     * @see https://developers.ecpay.com.tw/5679/
     */
    public const ATM_BANKS = [
        'BOT' => '臺灣銀行',
        'CHINATRUST' => '中國信託',
        'FIRST' => '第一銀行',
        'LAND' => '土地銀行',
        'CATHAY' => '國泰世華銀行',
        'PANHSIN' => '板信銀行',
    ];
    public const WEBATM_BANKS = [
        'BOT' => '臺灣銀行',
        'CHINATRUST' => '中國信託',
        'FIRST' => '第一銀行',
        'LAND' => '土地銀行',
    ];

    /**
     * 超商代碼可指定的超商（ChooseSubPayment）。
     *
     * @see https://developers.ecpay.com.tw/5679/
     */
    public const CVS_STORES = [
        'IBON' => '7-ELEVEN（ibon）',
        'FAMILY' => '全家',
        'HILIFE' => '萊爾富',
        'OK' => 'OK 超商',
    ];

    /**
     * 可轉為三段式條碼的超商代碼：通知的 PaymentType 對應查詢 API 的 CVSType。
     * 未指定超商（CVS_CVS）與 OK 超商不支援。
     *
     * @see https://developers.ecpay.com.tw/39086/
     */
    public const CVS_BARCODE_TYPES = [
        'CVS_IBON' => 'iBon',
        'CVS_FAMILY' => 'Family',
        'CVS_HILIFE' => 'Hilife',
    ];

    /**
     * ChoosePayment 為 ALL 時可隱藏的付款方式（IgnorePayment）。
     *
     * @see https://developers.ecpay.com.tw/2862/
     */
    public const IGNORABLE_PAYMENTS = [
        'Credit', 'WebATM', 'ATM', 'CVS', 'BARCODE', 'ApplePay', 'TWQR', 'BNPL', 'WeiXin',
    ];

    /**
     * 銀聯卡選項對應的 UnionPay 值：0 由客戶選擇、1 僅銀聯卡、2 不顯示銀聯卡。
     * 未設定時不送出此參數。
     *
     * @see https://developers.ecpay.com.tw/2866/
     */
    public const UNION_PAY_VALUES = ['optional' => '0', 'only' => '1', 'hidden' => '2'];
    public const UNION_PAY_ONLY = '1';

    /**
     * 綠界PAY 可搭配的 ChoosePayment；模組提供信用卡與 ALL。
     *
     * @see https://developers.ecpay.com.tw/53379/
     */
    public const GWPAY_PAYMENTS = ['Credit', 'ALL'];
    public const GWPAY_DEVICE = 'gwpay';

    /**
     * 信用卡彈性分期的金額門檻。達到門檻時，綠界信用卡付款頁提供持卡人自付處理費的分期選項；
     * 建立訂單時沒有對應參數，模組僅在帳單頁提示。
     *
     * @see https://developers.ecpay.com.tw/41284/
     */
    public const FLEXIBLE_INSTALLMENT_MIN = 1000;

    private function __construct(
        public readonly PaymentMethod $method,
        public readonly bool $testMode,
        public readonly bool $testFullFlow,
        public readonly string $merchantId,
        public readonly string $hashKey,
        public readonly string $hashIv,
        public readonly string $invoicePrefix,
        public readonly string $itemNameFormat,
        public readonly string $notifyBaseUrl,
        public readonly string $decimalMode,
        public readonly ?int $minAmount,
        public readonly ?int $maxAmount,
        public readonly ?int $expire,
        public readonly string $allowedIps,
        public readonly string $installments,
        public readonly bool $autoQuery,
        public readonly string $choosePayment,
        public readonly string $subPayment,
        public readonly bool $flexibleNote,
        public readonly string $unionPay,
        public readonly bool $redeem,
        public readonly bool $bindingCard,
        public readonly string $ignorePayment,
        public readonly string $creditCheckCode,
        public readonly bool $infoEmail,
        public readonly bool $cvsBarcode,
        public readonly string $systemUrl,
        public readonly bool $adminAlert,
        public readonly int $remindHours,
        public readonly bool $dailyStatement,
        public readonly int $keepMonths,
        public readonly bool $mailAlert = false,
        public readonly bool $statementAlert = false,
        public readonly bool $fundingStatement = false,
        public readonly bool $expiredEmail = false,
    ) {
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function fromParams(PaymentMethod $method, array $params): self
    {
        $testMode = self::flag($params, 'testMode');

        // 綠界文件載明的金額範圍固定套用，後台設定只能縮小範圍。
        [$limitMin, $limitMax] = $method->amountLimits();
        $minAmount = self::positiveInt($params, 'MinAmount');
        $maxAmount = self::positiveInt($params, 'MaxAmount');
        if ($limitMin !== null) {
            $minAmount = max($minAmount ?? $limitMin, $limitMin);
        }
        if ($limitMax !== null) {
            $maxAmount = min($maxAmount ?? $limitMax, $limitMax);
        }

        return new self(
            method: $method,
            testMode: $testMode,
            testFullFlow: $testMode && self::flag($params, 'testFullFlow'),
            merchantId: $testMode ? self::STAGE_MERCHANT_ID : self::text($params, 'MerchantID'),
            hashKey: $testMode ? self::STAGE_HASH_KEY : self::text($params, 'HashKey'),
            hashIv: $testMode ? self::STAGE_HASH_IV : self::text($params, 'HashIV'),
            invoicePrefix: (string) preg_replace('/[^0-9A-Za-z]/', '', self::text($params, 'InvoicePrefix')),
            itemNameFormat: self::text($params, 'ItemName') ?: self::DEFAULT_ITEM_NAME,
            notifyBaseUrl: self::text($params, 'NotifyUrl'),
            decimalMode: self::text($params, 'DecimalAmount') === self::DECIMAL_BLOCK
                ? self::DECIMAL_BLOCK
                : self::DECIMAL_CEIL,
            minAmount: $minAmount,
            maxAmount: $maxAmount,
            expire: self::expire($method, $params),
            // 測試環境的通知來源不同，測試模式不套用來源 IP 限制。
            allowedIps: $testMode ? '' : self::text($params, 'AllowedIps'),
            installments: self::installments(self::text($params, 'CreditInstallment')),
            autoQuery: self::flag($params, 'AutoQuery'),
            choosePayment: $method === PaymentMethod::Gwpay
                ? self::oneOf(self::text($params, 'GwpayPayment'), self::GWPAY_PAYMENTS, $method->choosePayment())
                : $method->choosePayment(),
            subPayment: match ($method) {
                PaymentMethod::DigitalPayment => self::oneOf(self::text($params, 'DigitalSubPayment'), self::DIGITAL_SUB_PAYMENTS, ''),
                PaymentMethod::Atm => self::oneOf(self::text($params, 'AtmBank'), array_keys(self::ATM_BANKS), ''),
                PaymentMethod::WebAtm => self::oneOf(self::text($params, 'WebAtmBank'), array_keys(self::WEBATM_BANKS), ''),
                PaymentMethod::Cvs => self::oneOf(self::text($params, 'CvsStore'), array_keys(self::CVS_STORES), ''),
                default => '',
            },
            // 彈性分期僅出現在一次付清的信用卡付款頁。
            flexibleNote: $method === PaymentMethod::Credit && self::flag($params, 'FlexibleInstallmentNote'),
            // 銀聯卡、紅利折抵、記憶卡號僅適用於信用卡一次付清，不可與分期參數併用。
            unionPay: $method === PaymentMethod::Credit
                ? (self::UNION_PAY_VALUES[self::text($params, 'UnionPay')] ?? '')
                : '',
            redeem: $method === PaymentMethod::Credit && self::flag($params, 'Redeem'),
            bindingCard: $method === PaymentMethod::Credit && self::flag($params, 'BindingCard'),
            ignorePayment: $method === PaymentMethod::All
                ? self::ignorePayment(self::text($params, 'IgnorePayment'))
                : '',
            creditCheckCode: $method->supportsRefund()
                ? self::creditCheckCode($testMode ? self::STAGE_CREDIT_CHECK_CODE : self::text($params, 'CreditCheckCode'))
                : '',
            infoEmail: ($method->hasPaymentInfo() || $method === PaymentMethod::All) && self::flag($params, 'InfoEmail'),
            cvsBarcode: $method === PaymentMethod::Cvs && self::flag($params, 'CvsBarcode'),
            systemUrl: self::text($params, 'systemurl'),
            adminAlert: self::flag($params, 'AdminAlert'),
            remindHours: $method->hasPaymentInfo() || $method === PaymentMethod::All
                ? min(self::positiveInt($params, 'RemindHours') ?? 0, self::REMIND_HOURS_MAX)
                : 0,
            dailyStatement: self::flag($params, 'DailyStatement'),
            keepMonths: self::keepMonths(self::positiveInt($params, 'KeepMonths')),
            mailAlert: ($method->hasPaymentInfo() || $method === PaymentMethod::All) && self::flag($params, 'MailAlert'),
            statementAlert: self::flag($params, 'StatementAlert'),
            // 綠界的測試環境不提供信用卡撥款對帳檔。
            fundingStatement: !$testMode && self::flag($params, 'FundingStatement'),
            expiredEmail: ($method->hasPaymentInfo() || $method === PaymentMethod::All) && self::flag($params, 'ExpiredEmail'),
        );
    }

    /** 交易紀錄的保留月數；未設定時為 0（永久保留），低於下限時以下限計。 */
    private static function keepMonths(?int $months): int
    {
        return $months === null
            ? 0
            : max(Retention::MIN_MONTHS, min($months, Retention::MAX_MONTHS));
    }

    /**
     * 將隱藏的付款方式整理為綠界要求的格式：以 # 分隔、不重複。
     * 不在清單內的值略過；全部隱藏時視為未設定。
     */
    public static function ignorePayment(string $value): string
    {
        $wanted = [];
        foreach (preg_split('/[\s,;#，、；]+/u', $value) ?: [] as $token) {
            $wanted[strtolower($token)] = true;
        }

        $ignored = [];
        foreach (self::IGNORABLE_PAYMENTS as $payment) {
            if (isset($wanted[strtolower($payment)])) {
                $ignored[] = $payment;
            }
        }

        return count($ignored) === count(self::IGNORABLE_PAYMENTS) ? '' : implode('#', $ignored);
    }

    /** 商家檢查碼為整數；格式不符時視為未設定。 */
    private static function creditCheckCode(string $value): string
    {
        return preg_match('/\A[0-9]{1,10}\z/', $value) === 1 ? $value : '';
    }

    /**
     * 下拉選單的值僅接受清單內的項目，其餘使用預設值。
     *
     * @param list<string> $allowed
     */
    private static function oneOf(string $value, array $allowed, string $default): string
    {
        return in_array($value, $allowed, true) ? $value : $default;
    }

    /**
     * 將分期期數整理為綠界要求的格式：由小到大、逗號分隔、不重複。
     * 沒有合法期數時使用預設值。
     */
    public static function installments(string $value): string
    {
        $periods = [];
        foreach (preg_split('/[\s,;，、]+/u', $value) ?: [] as $token) {
            if (preg_match('/\A[0-9]{1,2}\z/', $token) === 1 && in_array((int) $token, self::INSTALLMENT_PERIODS, true)) {
                $periods[(int) $token] = true;
            }
        }
        if ($periods === []) {
            return self::DEFAULT_INSTALLMENTS;
        }

        ksort($periods);

        return implode(',', array_keys($periods));
    }

    public function isConfigured(): bool
    {
        return preg_match('/\A[0-9A-Za-z]{1,10}\z/', $this->merchantId) === 1
            && $this->hashKey !== ''
            && $this->hashIv !== ''
            && ($this->testMode || !$this->usesPublicTestCredentials());
    }

    /**
     * 是否填入綠界公開的測試特店或測試金鑰。
     * 未啟用測試模式卻填入這些值時視為尚未設定。
     */
    /**
     * 綠界各服務公開的測試特店編號。
     *
     * @return list<string>
     */
    public static function publicTestMerchants(): array
    {
        return self::PUBLIC_TEST_MERCHANT_IDS;
    }

    public function usesPublicTestCredentials(): bool
    {
        return in_array($this->merchantId, self::PUBLIC_TEST_MERCHANT_IDS, true)
            || in_array($this->hashKey, self::PUBLIC_TEST_HASH_KEYS, true);
    }

    public function apiUrl(): string
    {
        return $this->testMode ? self::STAGE_URL : self::PRODUCTION_URL;
    }

    /** 查詢與請退款 API 的主機，固定於程式內，不可由設定或輸入覆寫。 */
    public function apiHost(): string
    {
        return $this->testMode ? self::STAGE_HOST : self::PRODUCTION_HOST;
    }

    /** 廠商管理後台的主機，用於下載對帳媒體檔。 */
    public function vendorHost(): string
    {
        return $this->testMode ? self::STAGE_VENDOR_HOST : self::PRODUCTION_VENDOR_HOST;
    }

    /** 超商條碼查詢 API 的主機。 */
    public function codeHost(): string
    {
        return $this->testMode ? self::STAGE_CODE_HOST : self::PRODUCTION_CODE_HOST;
    }

    /** 是否可查詢信用卡明細（已設定商家檢查碼）。 */
    public function canQueryCreditDetail(): bool
    {
        return $this->creditCheckCode !== '';
    }

    /**
     * 是否允許把通知寫進資料庫（入帳、儲存繳費資訊）。
     *
     * 測試金鑰為公開資訊，測試模式預設只記錄通知，
     * 另行勾選「測試模式允許入帳」才寫入。
     */
    public function canRecord(): bool
    {
        return !$this->testMode || $this->testFullFlow;
    }

    /**
     * 各付款方式的繳費期限與範圍。
     *
     * @see https://developers.ecpay.com.tw/2872/ ATM：天，1～60，預設 3
     * @see https://developers.ecpay.com.tw/2874/ 超商代碼：分鐘，上限 43200，預設 10080
     * @see https://developers.ecpay.com.tw/2876/ 超商條碼：天，1～30，預設 7
     *
     * @param array<string, mixed> $params
     */
    private static function expire(PaymentMethod $method, array $params): ?int
    {
        [$key, $default, $max] = match ($method) {
            PaymentMethod::Atm => ['ExpireDate', 3, 60],
            PaymentMethod::Cvs => ['StoreExpireDate', 10080, 43200],
            PaymentMethod::Barcode => ['StoreExpireDate', 7, 30],
            default => [null, null, null],
        };
        if ($key === null) {
            return null;
        }

        $value = self::positiveInt($params, $key) ?? $default;

        return min($value, $max);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function text(array $params, string $key): string
    {
        $value = $params[$key] ?? '';

        return is_scalar($value) ? trim((string) $value) : '';
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function flag(array $params, string $key): bool
    {
        return in_array(strtolower(self::text($params, $key)), ['on', '1', 'yes', 'true'], true);
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function positiveInt(array $params, string $key): ?int
    {
        $value = self::text($params, $key);
        if (preg_match('/\A[1-9][0-9]{0,8}\z/', $value) !== 1) {
            return null;
        }

        return (int) $value;
    }
}
