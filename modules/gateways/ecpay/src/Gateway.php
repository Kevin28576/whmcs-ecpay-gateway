<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * WHMCS 金流模組函式（MetaData、config、link、refund）的共用實作。
 *
 * @see https://developers.whmcs.com/payment-gateways/third-party-gateway/
 */
final class Gateway
{
    /** 帳單頁網址中要求顯示超商條碼的參數。 */
    public const BARCODE_QUERY = 'ecpay_barcode';

    /** 轉出的條碼暫存時間（秒），略短於綠界的 10 分鐘有效時間。 */
    private const BARCODE_SECONDS = 540;

    /** 外幣帳單的換算金額與依匯率推算結果的容許差距（比例）。 */
    private const RATE_TOLERANCE = 0.01;

    /**
     * @return array<string, string>
     */
    public static function metaData(PaymentMethod $method): array
    {
        return [
            'DisplayName' => '綠界 ECPay - ' . $method->label(),
            'APIVersion' => '1.1',
        ];
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    public static function config(PaymentMethod $method): array
    {
        return AdminText::with(
            AdminText::forGateway($method->module()),
            static fn (): array => self::withEnvironment($method, self::fields($method))
        );
    }

    /**
     * 設定欄位，文字為目前的後台語言。不含環境檢查。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields(PaymentMethod $method): array
    {
        $config = [
            'FriendlyName' => [
                'Type' => 'System',
                'Value' => '綠界 ECPay - ' . $method->label(),
            ],
            'MerchantID' => [
                'FriendlyName' => AdminText::t('特店編號'),
                'Type' => 'text',
                'Size' => '12',
                'Default' => '',
                'Description' => AdminText::t('綠界特店編號（MerchantID）。'),
            ],
            'HashKey' => [
                'FriendlyName' => 'HashKey',
                'Type' => 'password',
                'Size' => '20',
                'Default' => '',
                'Description' => AdminText::t('於綠界廠商管理後台「系統開發管理 → 系統介接設定」取得。'),
            ],
            'HashIV' => [
                'FriendlyName' => 'HashIV',
                'Type' => 'password',
                'Size' => '20',
                'Default' => '',
                'Description' => AdminText::t('取得方式同 HashKey。'),
            ],
            'InvoicePrefix' => [
                'FriendlyName' => AdminText::t('交易編號前綴'),
                'Type' => 'text',
                'Size' => '8',
                'Default' => '',
                'Description' => AdminText::t('選填，限英數字。交易編號為「前綴＋10 位時間戳＋帳單編號」，上限 20 字，超出時自動縮短前綴。'),
            ],
            'ItemName' => [
                'FriendlyName' => AdminText::t('商品名稱'),
                'Type' => 'text',
                'Size' => '40',
                'Default' => Settings::DEFAULT_ITEM_NAME,
                'Description' => AdminText::t('顯示於綠界付款頁。可使用 {company}（公司名稱）與 {invoiceid}（帳單編號），符號將被移除。'),
            ],
        ];

        if ($method === PaymentMethod::Installment) {
            $config['CreditInstallment'] = [
                'FriendlyName' => AdminText::t('分期期數'),
                'Type' => 'text',
                'Size' => '20',
                'Default' => Settings::DEFAULT_INSTALLMENTS,
                'Description' => AdminText::t(
                    '提供客戶選擇的期數，以逗號分隔，例如 3,6,12。可用值：%s。實際可用期數依綠界開通內容而定，未開通的期數將由綠界改為一次付清。',
                    implode(AdminText::t('、'), Settings::INSTALLMENT_PERIODS)
                ),
            ];
        }

        if ($method === PaymentMethod::Credit) {
            $config['FlexibleInstallmentNote'] = [
                'FriendlyName' => AdminText::t('帳單頁提示彈性分期'),
                'Type' => 'yesno',
                'Description' => AdminText::t(
                    '帳單金額達 %s 元時，於付款按鈕旁提示可在綠界付款頁選擇分期（處理費由持卡人負擔）。彈性分期為綠界付款頁的附加服務，無法由本模組啟用或停用；勾選前請確認綠界帳號已提供此服務。',
                    number_format(Settings::FLEXIBLE_INSTALLMENT_MIN)
                ),
            ];
        }

        if ($method === PaymentMethod::Credit) {
            $config['UnionPay'] = [
                'FriendlyName' => AdminText::t('銀聯卡'),
                'Type' => 'dropdown',
                'Options' => [
                    'default' => AdminText::t('依綠界預設'),
                    'optional' => AdminText::t('由客戶選擇是否使用銀聯卡'),
                    'only' => AdminText::t('僅銀聯卡'),
                    'hidden' => AdminText::t('不顯示銀聯卡'),
                ],
                'Description' => AdminText::t('銀聯卡須另向綠界申請。銀聯卡不支援紅利折抵與記憶卡號，選擇「僅銀聯卡」時不送出這兩項設定。'),
            ];
            $config['Redeem'] = [
                'FriendlyName' => AdminText::t('紅利折抵'),
                'Type' => 'yesno',
                'Description' => AdminText::t('於綠界付款頁提供信用卡紅利折抵。使用紅利折抵的交易僅能全額退款。'),
            ];
            $config['BindingCard'] = [
                'FriendlyName' => AdminText::t('記憶卡號'),
                'Type' => 'yesno',
                'Description' => AdminText::t('客戶可於綠界付款頁儲存卡號供下次付款使用，以「特店編號＋WHMCS 客戶編號」識別。僅支援 Visa、Mastercard、JCB。'),
            ];
        }

        if ($method === PaymentMethod::Atm || $method === PaymentMethod::WebAtm) {
            $banks = $method === PaymentMethod::Atm ? Settings::ATM_BANKS : Settings::WEBATM_BANKS;
            $config[$method === PaymentMethod::Atm ? 'AtmBank' : 'WebAtmBank'] = [
                'FriendlyName' => AdminText::t('指定銀行'),
                'Type' => 'dropdown',
                'Options' => ['all' => AdminText::t('由客戶於綠界付款頁選擇')] + self::optionLabels($banks),
                'Description' => AdminText::t('指定後，客戶將直接使用該銀行，無法改選。可用銀行依綠界開通內容而定')
                    . ($method === PaymentMethod::Atm ? AdminText::t('；板信銀行每月例行維護期間無法建立訂單。') : AdminText::t('。')),
            ];
        }

        if ($method === PaymentMethod::Cvs) {
            $config['CvsStore'] = [
                'FriendlyName' => AdminText::t('指定超商'),
                'Type' => 'dropdown',
                'Options' => ['all' => AdminText::t('由客戶於綠界付款頁選擇')] + self::optionLabels(Settings::CVS_STORES),
                'Description' => AdminText::t('指定後，客戶將直接取得該超商的繳費代碼，無法改選。可用超商依綠界開通內容而定。'),
            ];
        }

        if ($method === PaymentMethod::DigitalPayment) {
            $config['DigitalSubPayment'] = [
                'FriendlyName' => AdminText::t('電子支付種類'),
                'Type' => 'dropdown',
                'Options' => [
                    'all' => AdminText::t('由客戶於綠界付款頁選擇'),
                    'Jkopay' => AdminText::t('僅街口支付'),
                    'iPASS' => AdminText::t('僅一卡通 iPASS MONEY'),
                ],
                'Description' => AdminText::t('指定後，客戶將直接進入該電子支付的付款頁。請確認綠界帳號已開通。'),
            ];
        }

        if ($method === PaymentMethod::Gwpay) {
            $config['GwpayPayment'] = [
                'FriendlyName' => AdminText::t('綠界PAY 可用的付款方式'),
                'Type' => 'dropdown',
                'Options' => [
                    'Credit' => AdminText::t('信用卡'),
                    'ALL' => AdminText::t('全部（由客戶於綠界PAY 選擇）'),
                ],
                'Description' => AdminText::t('選擇「全部」時，客戶可於綠界PAY 選用綠界帳號已開通的付款方式。若選擇 ATM 或超商，繳費資訊僅顯示於綠界PAY，帳單於實際繳費後入帳。'),
            ];
        }

        if ($method === PaymentMethod::All) {
            $config['IgnorePayment'] = [
                'FriendlyName' => AdminText::t('隱藏的付款方式'),
                'Type' => 'text',
                'Size' => '40',
                'Default' => '',
                'Description' => AdminText::t(
                    '選填。不顯示於綠界付款頁的付款方式，以逗號分隔，例如 ATM,CVS。可用值：%s。未隱藏的付款方式依綠界開通內容顯示。',
                    implode(AdminText::t('、'), Settings::IGNORABLE_PAYMENTS)
                ),
            ];
        }

        if ($method->supportsRefund()) {
            $config['CreditCheckCode'] = [
                'FriendlyName' => AdminText::t('商家檢查碼'),
                'Type' => 'password',
                'Size' => '12',
                'Default' => '',
                'Description' => AdminText::t(
                    '選填。於綠界廠商管理後台「信用卡收單 → 信用卡授權資訊」取得。填寫後，後台退款會先向綠界查詢該筆交易的關帳狀態與已退刷金額，再決定送出的動作；前次退款結果不明時，再次退款會先確認前次請求是否成立。'
                ),
            ];
        }

        if ($method->hasPaymentInfo() || $method === PaymentMethod::All) {
            $config['InfoEmail'] = [
                'FriendlyName' => AdminText::t('取號後寄送繳費資訊'),
                'Type' => 'yesno',
                'Description' => AdminText::t('客戶取得 ATM 帳號、超商代碼或超商條碼後，寄送一封含繳費資訊與期限的信件。同一筆交易僅寄送一次。'),
            ];
            $config['RemindHours'] = [
                'FriendlyName' => AdminText::t('繳費期限前提醒（小時）'),
                'Type' => 'text',
                'Size' => '6',
                'Default' => '',
                'Description' => AdminText::t(
                    '選填。已取號且尚未繳費的帳單，於繳費期限前此時數內寄送一封提醒信，同一筆交易僅提醒一次；留空則不提醒，上限 %d 小時。繳費期間短於此時數兩倍的交易不提醒。由 WHMCS 排程執行，須一併上傳 includes/hooks/ecpay.php。',
                    Settings::REMIND_HOURS_MAX
                ),
            ];
            $config['ExpiredEmail'] = [
                'FriendlyName' => AdminText::t('繳費期限屆滿後通知客戶'),
                'Type' => 'yesno',
                'Description' => AdminText::t(
                    '已取號的帳單於繳費期限屆滿 %1$d 分鐘後仍未繳費時，寄送一封信通知客戶重新取號。超商條碼為屆滿 %2$d 天後，因綠界於繳費兩天後才通知付款結果。同一張帳單有多筆取號時，僅通知最晚的一筆；同一筆交易僅通知一次；啟用之前已屆滿的交易不通知。由 WHMCS 排程執行。',
                    intdiv(ExpiryNotice::GRACE, 60),
                    intdiv(ExpiryNotice::BARCODE_GRACE, 86400)
                ),
            ];
            $config['MailAlert'] = [
                'FriendlyName' => AdminText::t('信件未寄出時通知管理員'),
                'Type' => 'yesno',
                'Description' => AdminText::t('寄給客戶的繳費資訊、繳費期限提醒或取號逾期通知未能寄出時，寄信給接收系統通知的管理員。未勾選時事件仍記錄於總覽頁，不寄信。'),
            ];
        }

        if ($method === PaymentMethod::Cvs) {
            $config['CvsBarcode'] = [
                'FriendlyName' => AdminText::t('帳單頁提供超商條碼'),
                'Type' => 'yesno',
                'Description' => AdminText::t(
                    '已取號的帳單頁顯示「顯示超商條碼」按鈕，將繳費代碼轉為可於櫃檯出示的三段式條碼，條碼每次有效 10 分鐘。僅適用於「指定超商」為 7-ELEVEN、全家或萊爾富的交易。'
                ),
            ];
        }

        if ($method === PaymentMethod::Atm) {
            $config['ExpireDate'] = [
                'FriendlyName' => AdminText::t('繳費期限（天）'),
                'Type' => 'text',
                'Size' => '5',
                'Default' => '3',
                'Description' => AdminText::t('1～60 天。'),
            ];
        } elseif ($method === PaymentMethod::Cvs) {
            $config['StoreExpireDate'] = [
                'FriendlyName' => AdminText::t('繳費期限（分鐘）'),
                'Type' => 'text',
                'Size' => '7',
                'Default' => '10080',
                'Description' => AdminText::t('單位為分鐘。10080 為 7 天，上限 43200（30 天）。'),
            ];
        } elseif ($method === PaymentMethod::Barcode) {
            $config['StoreExpireDate'] = [
                'FriendlyName' => AdminText::t('繳費期限（天）'),
                'Type' => 'text',
                'Size' => '5',
                'Default' => '7',
                'Description' => AdminText::t('1～30 天。'),
            ];
        }

        [$limitMin, $limitMax] = $method->amountLimits();
        $limitNote = $limitMin === null
            ? AdminText::t('實際限制依綠界合約為準。')
            : AdminText::sentences(
                AdminText::t(
                    '綠界規定此付款方式的金額範圍為%s～%s 元，模組固定套用，此處僅能縮小範圍。',
                    number_format($limitMin),
                    number_format((int) $limitMax)
                ),
                $method === PaymentMethod::Bnpl ? AdminText::t('裕富無卡分期最低為 1,000 元。') : ''
            );

        $config += [
            'MinAmount' => [
                'FriendlyName' => AdminText::t('最低金額'),
                'Type' => 'text',
                'Size' => '8',
                'Default' => '',
                'Description' => AdminText::sentences(AdminText::t('選填。帳單金額低於此數時不顯示付款按鈕。'), $limitNote),
            ],
            'MaxAmount' => [
                'FriendlyName' => AdminText::t('最高金額'),
                'Type' => 'text',
                'Size' => '8',
                'Default' => '',
                'Description' => AdminText::t('選填。帳單金額高於此數時不顯示付款按鈕。'),
            ],
            'DecimalAmount' => [
                'FriendlyName' => AdminText::t('金額含小數時'),
                'Type' => 'dropdown',
                'Options' => [
                    Settings::DECIMAL_CEIL => AdminText::t('無條件進位後收款'),
                    Settings::DECIMAL_BLOCK => AdminText::t('不提供此付款方式'),
                ],
                'Description' => AdminText::t('綠界僅接受整數金額。'),
            ],
            'NotifyUrl' => [
                'FriendlyName' => AdminText::t('通知網址'),
                'Type' => 'text',
                'Size' => '40',
                'Default' => '',
                'Description' => AdminText::t(
                    '選填。綠界回傳通知使用的 WHMCS 網址，留空時使用系統網址。網站使用 CDN 時，請填入直接連至主機的網址，例如 https://notify.example.com。通知端點：%s。',
                    implode(AdminText::t('、'), self::notifyPaths($method))
                ),
            ],
            'AllowedIps' => [
                'FriendlyName' => AdminText::t('通知來源 IP'),
                'Type' => 'textarea',
                'Rows' => '3',
                'Cols' => '40',
                'Default' => '',
                'Description' => AdminText::t('選填。僅接受來自這些 IP 的通知，可填多筆 IP 或 CIDR 網段，以空白或逗號分隔；留空則不限制。綠界的通知來源 IP 請洽綠界客服。比對對象為主機端的連線來源，通知經過 CDN 或反向代理時請勿填寫。測試模式不套用。'),
            ],
            'AutoQuery' => [
                'FriendlyName' => AdminText::t('漏接通知時向綠界查詢'),
                'Type' => 'yesno',
                'Description' => AdminText::t('付款通知未送達時，由 WHMCS 排程向綠界查詢訂單，確認已付款即補入帳。須一併上傳 includes/hooks/ecpay.php，詳見 README。'),
            ],
            'AdminAlert' => [
                'FriendlyName' => AdminText::t('異常時通知管理員'),
                'Type' => 'yesno',
                'Description' => AdminText::t(
                    '款項需人工處理時寄信給接收系統通知的管理員：綠界已收款但未入帳、入帳失敗、退款結果不明。同一筆交易的同一事件僅通知一次，各類通知合計每小時上限 %d 封。未勾選時事件仍記錄於總覽頁，不寄信。',
                    Alerts::MAX_PER_HOUR
                ),
            ],
            'StatementAlert' => [
                'FriendlyName' => AdminText::t('對帳結果通知管理員'),
                'Type' => 'yesno',
                'Description' => AdminText::t('每日對帳或信用卡撥款對帳發現差異、無法完成時，寄信給接收系統通知的管理員。未勾選時差異仍寫入 Gateway Log 並列於總覽頁，不寄信。'),
            ],
            'DailyStatement' => [
                'FriendlyName' => AdminText::t('每日對帳'),
                'Type' => 'yesno',
                'Description' => AdminText::t(
                    '每日下載綠界的對帳媒體檔，比對前三日已付款的交易與 WHMCS 的入帳紀錄，差異寫入 Gateway Log；已勾選「對帳結果通知管理員」時一併寄信。同一特店編號只需於一個付款方式啟用。須先至綠界廠商管理後台的「系統介接設定」加入主機的對外 IP，並上傳 includes/hooks/ecpay.php。對帳結果僅供查核，不據以入帳。'
                ),
            ],
            'FundingStatement' => [
                'FriendlyName' => AdminText::t('信用卡撥款對帳'),
                'Type' => 'yesno',
                'Description' => AdminText::t(
                    '每日下午下載綠界的信用卡撥款對帳檔，彙總前一日撥款入帳的交易金額、手續費與撥款金額，並與模組的交易紀錄比對，結果寫入 Gateway Log；已勾選「對帳結果通知管理員」時，差異一併寄信。同一特店編號只需於一個付款方式啟用。須先至綠界廠商管理後台的「系統介接設定」加入主機的對外 IP，並上傳 includes/hooks/ecpay.php。綠界的測試環境不提供此對帳檔，測試模式不執行。對帳結果僅供查核，不據以入帳或退款。'
                ),
            ],
            'KeepMonths' => [
                'FriendlyName' => AdminText::t('交易紀錄保留月數'),
                'Type' => 'text',
                'Size' => '5',
                'Default' => '',
                'Description' => AdminText::t(
                    '選填，%d～%d，留空為永久保留。已入帳的交易，以及未入帳且已逾繳費期限的交易，超過此月數後由排程刪除。刪除後該筆交易無法由 WHMCS 後台退款，後台交易資訊與帳單頁的交易紀錄也不再顯示；WHMCS 的帳單、入帳紀錄與 Gateway Log 不受影響。須上傳 includes/hooks/ecpay.php。',
                    Retention::MIN_MONTHS,
                    Retention::MAX_MONTHS
                ),
            ],
            'testMode' => [
                'FriendlyName' => AdminText::t('測試模式'),
                'Type' => 'yesno',
                'Description' => AdminText::t('使用綠界測試環境與公開的測試特店，不使用上方填寫的特店編號與金鑰。測試模式收到的通知僅記錄，不入帳。'),
            ],
            'testFullFlow' => [
                'FriendlyName' => AdminText::t('測試模式允許入帳'),
                'Type' => 'yesno',
                'Description' => AdminText::t('建議僅於獨立的測試站使用。測試金鑰為公開資訊，通知僅在付款表單已由模組留下紀錄、金額相符，且帳單指定本付款方式時處理。於正式站測試時，請勿勾選 Show on Order Form，並於測試完成後取消勾選。'),
            ],
            AdminText::SETTING => [
                'FriendlyName' => AdminText::t('後台語言'),
                'Type' => 'dropdown',
                'Options' => [AdminText::ZH => '繁體中文', AdminText::EN => 'English'],
                'Description' => AdminText::t('此設定頁、後台交易資訊與後台帳單頁交易紀錄的顯示語言。信件、Gateway Log、Activity Log 與客戶中心不受此設定影響。'),
            ],
        ];

        return $config;
    }

    /**
     * 加上環境檢查的結果。無法檢查時不顯示此欄位。
     *
     * @param array<string, array<string, mixed>> $config
     *
     * @return array<string, array<string, mixed>>
     */
    private static function withEnvironment(PaymentMethod $method, array $config): array
    {
        try {
            $report = Environment::report($method);
            try {
                $keys = KeyCheck::forConfigPage($method, time());
            } catch (\Throwable) {
                $keys = null;
            }
            if ($keys !== null) {
                $report['ok'] = $report['ok'] && $keys['ok'];
                $report['lines'][] = $keys['line'];
            }
            $config['EnvironmentCheck'] = [
                'FriendlyName' => AdminText::t('環境檢查'),
                'Type' => 'dropdown',
                'Options' => ['status' => $report['ok'] ? AdminText::t('未發現問題') : AdminText::t('有項目需要處理')],
                'Description' => implode(AdminText::t('；'), $report['lines']) . AdminText::t('。'),
            ];
        } catch (\Throwable) {
            // 無法檢查時不顯示此欄位
        }

        return $config;
    }

    /**
     * @param array<string, mixed> $params
     */
    public static function link(PaymentMethod $method, array $params): string
    {
        $whmcsLanguage = Lang::whmcsLanguage($params);
        $locale = Lang::locale($whmcsLanguage);

        try {
            return self::buildLink($method, $params, $whmcsLanguage, $locale);
        } catch (NoticeException $e) {
            return self::notice($locale, $e->getMessage(), $e->vars);
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity('ECPay gateway (' . $method->module() . '): ' . get_class($e) . ' - ' . $e->getMessage());
            }

            return self::notice($locale, 'unavailable');
        }
    }

    /**
     * 外幣帳單換算收款時，本次支付的帳單幣別金額（帳單餘額）。
     *
     * WHMCS 傳入的換算金額須與帳單餘額依 tblcurrencies 匯率換算的結果相符，
     * 不符時不產生付款表單。
     *
     * @throws NoticeException
     */
    private static function baseAmount(
        PaymentMethod $method,
        TradeStore $store,
        int $invoiceId,
        string $currency,
        string $converted,
    ): BaseAmount {
        $amounts = $store->invoiceAmounts($invoiceId);
        $base = $amounts === null ? null : BaseAmount::of($currency, $amounts['balance']);
        $rates = $store->currencyRates([$currency, 'TWD']);

        if ($base !== null && is_numeric($converted) && isset($rates[$currency], $rates['TWD'])) {
            $expected = $base->cents / 100 / $rates[$currency] * $rates['TWD'];
            if (abs((float) $converted - $expected) <= max(1.0, $expected * self::RATE_TOLERANCE)) {
                return $base;
            }
        }

        if (function_exists('logActivity')) {
            logActivity('ECPay gateway (' . $method->module() . '): the converted amount of invoice #' . $invoiceId
                . ' does not match its balance and the currency rates');
        }

        throw new NoticeException('unavailable');
    }

    /**
     * @param array<string, mixed> $params
     */
    private static function buildLink(PaymentMethod $method, array $params, string $whmcsLanguage, string $locale): string
    {
        $settings = Settings::fromParams($method, $params);
        if (!$settings->isConfigured()) {
            throw new NoticeException('not_configured');
        }

        $invoiceId = (int) ($params['invoiceid'] ?? 0);
        $now = time();
        $store = TradeStore::fromWhmcs();

        // WHMCS 傳入的幣別須為 TWD。
        // 外幣帳單僅於啟用「Convert To For Processing」、由 WHMCS 換算為新臺幣後受理。
        $invoice = $store->invoice($invoiceId);
        if ($invoice === null) {
            throw new NoticeException('unavailable');
        }
        if ($invoice['currency'] === '' || strtoupper(trim((string) ($params['currency'] ?? ''))) !== 'TWD') {
            throw new NoticeException('twd_only');
        }

        $rawAmount = trim((string) ($params['amount'] ?? ''));
        $base = $invoice['currency'] === 'TWD'
            ? null
            : self::baseAmount($method, $store, $invoiceId, $invoice['currency'], $rawAmount);
        // 換算後的金額通常帶有小數，一律進位為整數。
        $amount = Checkout::amount($rawAmount, $base === null ? $settings->decimalMode : Settings::DECIMAL_CEIL);
        if ($amount === null) {
            $hasDecimals = preg_match('/\A[0-9]+\.[0-9]*[1-9][0-9]*\z/', $rawAmount) === 1;

            throw new NoticeException(
                $hasDecimals && $settings->decimalMode === Settings::DECIMAL_BLOCK ? 'decimal_blocked' : 'unavailable'
            );
        }
        if ($settings->minAmount !== null && $amount['amount'] < $settings->minAmount) {
            throw new NoticeException('amount_min', ['min' => number_format($settings->minAmount)]);
        }
        if ($settings->maxAmount !== null && $amount['amount'] > $settings->maxAmount) {
            throw new NoticeException('amount_max', ['max' => number_format($settings->maxAmount)]);
        }

        $banner = $settings->testMode ? self::notice($locale, 'test_mode') : '';

        $html = $banner;

        if ($method->hasInfoNotification()) {
            $active = $store->findActiveInfo(
                $invoiceId,
                $method->module(),
                $settings->merchantId,
                $amount['amount'],
                $now,
                $base === null ? '' : $base->field()
            );
            $kind = $active === null ? null : $method->infoKind($active['paymentType']);

            if ($active !== null && $kind !== null && $kind->hasPaymentInfo()) {
                // 已取號、金額未變且未過期：顯示既有的繳費資訊，不重新取號。
                $info = PaymentInfo::render($kind, $active['info'], $amount['amount'], $active['expireAt'], $locale);
                if ($kind === PaymentMethod::Cvs && $settings->cvsBarcode) {
                    $info .= self::cvsBarcode($settings, $store, $active, $params, $locale, $now);
                }
                if ($method !== PaymentMethod::All) {
                    return $banner . $info;
                }

                // 全部付款方式：保留按鈕供客戶改選其他付款方式。
                $html .= $info . self::note($locale, 'all_switch_note');
            } elseif ($active !== null && $kind === PaymentMethod::Bnpl) {
                // 無卡分期：提示已送出申請，並保留按鈕供未通過者重新申請。
                $html .= '<div class="alert alert-info">' . Checkout::e(Lang::get($locale, 'bnpl_applied')) . '</div>';
            }
        }

        $fields = Checkout::fields($settings, $invoiceId, $amount['amount'], [
            'systemUrl' => (string) ($params['systemurl'] ?? ''),
            'returnUrl' => (string) ($params['returnurl'] ?? ''),
            'company' => (string) ($params['companyname'] ?? ''),
            'language' => Lang::ecpayLanguage($whmcsLanguage),
            'now' => $now,
            'clientId' => $invoice['clientId'],
            'base' => $base === null ? '' : $base->field(),
        ]);

        // 已啟用排程查詢時記錄交易編號供查詢使用；測試模式一律記錄，供通知核對。記錄失敗不影響表單的顯示。
        if ($settings->canRecord() && ($settings->autoQuery || $settings->testMode)) {
            try {
                $store->recordCheckout(
                    $fields['MerchantTradeNo'],
                    $invoiceId,
                    $method->module(),
                    $settings->merchantId,
                    $amount['amount'],
                    $now,
                    $settings->autoQuery ? CheckSchedule::first($method, $now) : null,
                    $base === null ? '' : $base->field()
                );
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay gateway (' . $method->module() . '): could not record checkout - ' . get_class($e));
                }
            }
        }

        if ($base !== null) {
            $html .= self::note($locale, 'converted_note', [
                'currency' => $base->currency,
                'amount' => number_format($amount['amount']),
            ]);
        } elseif ($amount['rounded']) {
            $html .= self::note($locale, 'charge_note', ['amount' => number_format($amount['amount'])]);
        }
        $methodNote = match ($method) {
            PaymentMethod::WebAtm => 'webatm_note',
            PaymentMethod::ApplePay => 'applepay_note',
            PaymentMethod::Twqr, PaymentMethod::WeiXin, PaymentMethod::DigitalPayment => 'app_note',
            PaymentMethod::Gwpay => 'gwpay_note',
            PaymentMethod::Bnpl => 'bnpl_note',
            PaymentMethod::All => 'all_note',
            default => null,
        };
        if ($methodNote !== null) {
            $html .= self::note($locale, $methodNote);
        }
        if ($settings->flexibleNote && $amount['amount'] >= Settings::FLEXIBLE_INSTALLMENT_MIN) {
            $html .= self::note($locale, 'flexible_note', ['min' => number_format(Settings::FLEXIBLE_INSTALLMENT_MIN)]);
        }

        $buttonText = trim((string) ($params['langpaynow'] ?? '')) ?: 'Pay Now';

        return $html . Checkout::formHtml($settings->apiUrl(), $fields, $buttonText);
    }

    /**
     * 超商代碼的三段式條碼。客戶點選按鈕後才向綠界查詢，
     * 有效時間內重複開啟使用暫存的結果。
     *
     * @see https://developers.ecpay.com.tw/39086/
     *
     * @param array{merchantTradeNo: string, info: array<string, string>, expireAt: int, paymentType: string} $active
     * @param array<string, mixed> $params
     */
    private static function cvsBarcode(
        Settings $settings,
        TradeStore $store,
        array $active,
        array $params,
        string $locale,
        int $now
    ): string {
        $cvsType = Settings::CVS_BARCODE_TYPES[$active['paymentType']] ?? null;
        $paymentNo = $active['info']['PaymentNo'] ?? '';
        if ($cvsType === null || $paymentNo === '') {
            return '';
        }

        if (($_GET[self::BARCODE_QUERY] ?? '') !== '1') {
            $url = trim(is_scalar($params['returnurl'] ?? null) ? (string) $params['returnurl'] : '');
            if (preg_match('#\Ahttps?://[\x21-\x7E]+\z#', $url) !== 1 || preg_match('/[<>"\'`#]/', $url) === 1) {
                return '';
            }

            return '<p><a class="btn btn-default btn-sm" href="'
                . Checkout::e($url . (str_contains($url, '?') ? '&' : '?') . self::BARCODE_QUERY . '=1') . '">'
                . Checkout::e(Lang::get($locale, 'cvs_barcode_button')) . '</a></p>';
        }

        try {
            $cached = $store->cachedBarcode($active['merchantTradeNo'], $now);
            if ($cached === null) {
                $codes = (new EcpayApi(new CurlHttpClient()))->cvsBarcode($settings, $paymentNo, $cvsType, $now);
                $cached = ['codes' => $codes, 'until' => $now + self::BARCODE_SECONDS];
                $store->cacheBarcode($active['merchantTradeNo'], $codes, $cached['until']);
            }

            return PaymentInfo::renderCvsBarcodes($cached['codes'], $cached['until'], $locale);
        } catch (\Throwable $e) {
            if (!$e instanceof ApiException && function_exists('logActivity')) {
                logActivity('ECPay gateway (' . $settings->method->module() . '): barcode - ' . get_class($e));
            }

            return self::notice($locale, 'cvs_barcode_unavailable');
        }
    }

    /**
     * 後台退款。
     *
     * @see https://developers.whmcs.com/payment-gateways/refunds/
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed> status 為 success、declined 或 error
     */
    public static function refund(PaymentMethod $method, array $params): array
    {
        if (!$method->supportsRefund()) {
            return self::identified(Refund::unsupported(), $params);
        }

        try {
            $settings = Settings::fromParams($method, $params);
            $refund = new Refund(
                $settings,
                TradeStore::fromWhmcs(),
                new EcpayApi(new CurlHttpClient()),
                Alerts::forSettings($settings)
            );

            $text = static fn (string $key): string => is_scalar($params[$key] ?? null) ? (string) $params[$key] : '';

            return self::identified($refund->run($text('transid'), $text('amount'), $text('currency'), time()), $params);
        } catch (\Throwable $e) {
            return self::identified([
                'status' => Refund::ERROR,
                'rawdata' => [
                    'Result' => '退款時發生錯誤（' . get_class($e) . '）。請至綠界廠商管理後台確認交易狀態，請勿直接重試',
                ],
            ], $params);
        }
    }

    /**
     * 於退款結果加上帳單編號與交易編號，供 Gateway Log 辨識。
     *
     * @param array{status: string, rawdata: array<string, string>, transid?: string, fees?: string} $result
     * @param array<string, mixed>                                                                   $params
     *
     * @return array{status: string, rawdata: array<string, string>, transid?: string, fees?: string}
     */
    private static function identified(array $result, array $params): array
    {
        $ids = ['InvoiceId' => $params['invoiceid'] ?? null];
        if (!isset($result['rawdata']['TradeNo'])) {
            $ids['TransactionId'] = $params['transid'] ?? null;
        }
        foreach ($ids as $name => $value) {
            $value = is_scalar($value) ? trim((string) $value) : '';
            if (preg_match('/\A[\x21-\x7E]{1,100}\z/', $value) === 1) {
                $result['rawdata'][$name] = $value;
            }
        }

        return $result;
    }

    /**
     * 後台交易資訊（WHMCS 8.2 起）。
     *
     * @see https://developers.whmcs.com/payment-gateways/transaction-information/
     *
     * @param array<string, mixed> $params
     */
    public static function transactionInformation(PaymentMethod $method, array $params): \WHMCS\Billing\Payment\Transaction\Information
    {
        $text = static fn (string $key): string => is_scalar($params[$key] ?? null) ? trim((string) $params[$key]) : '';
        $transactionId = $text('transactionId') ?: $text('transid');

        $details = AdminText::with(
            AdminText::locale($params[AdminText::SETTING] ?? null),
            static function () use ($method, $params, $transactionId): array {
                try {
                    return (new TransactionInfo(
                        Settings::fromParams($method, $params),
                        TradeStore::fromWhmcs(),
                        new EcpayApi(new CurlHttpClient())
                    ))->lookup($transactionId, time());
                } catch (\Throwable $e) {
                    return TransactionInfo::unavailable($transactionId, AdminText::t('無法取得交易資訊（%s）', get_class($e)));
                }
            }
        );

        return TransactionInfo::fill(new \WHMCS\Billing\Payment\Transaction\Information(), $details);
    }

    /**
     * 設定頁下拉選單的銀行與超商名稱。
     *
     * @param array<string, string> $options
     *
     * @return array<string, string>
     */
    private static function optionLabels(array $options): array
    {
        return array_map(static fn (string $label): string => match ($label) {
            '臺灣銀行' => AdminText::t('臺灣銀行'),
            '中國信託' => AdminText::t('中國信託'),
            '第一銀行' => AdminText::t('第一銀行'),
            '土地銀行' => AdminText::t('土地銀行'),
            '國泰世華銀行' => AdminText::t('國泰世華銀行'),
            '板信銀行' => AdminText::t('板信銀行'),
            '7-ELEVEN（ibon）' => AdminText::t('7-ELEVEN（ibon）'),
            '全家' => AdminText::t('全家'),
            '萊爾富' => AdminText::t('萊爾富'),
            'OK 超商' => AdminText::t('OK 超商'),
            default => $label,
        }, $options);
    }

    /**
     * 此付款方式的通知端點路徑，供設定防火牆與 WAF 時參考。
     *
     * @return list<string>
     */
    public static function notifyPaths(PaymentMethod $method): array
    {
        $paths = ['/modules/gateways/callback/' . $method->module() . '.php'];
        if ($method->hasInfoNotification()) {
            $paths[] = '/modules/gateways/callback/' . $method->module() . '_info.php';
        }

        return $paths;
    }

    /**
     * @param array<string, string|int> $vars
     */
    private static function notice(string $locale, string $key, array $vars = []): string
    {
        return '<div class="alert alert-warning">' . Checkout::e(Lang::get($locale, $key, $vars)) . '</div>';
    }

    /**
     * @param array<string, string|int> $vars
     */
    private static function note(string $locale, string $key, array $vars = []): string
    {
        return '<p class="small text-muted">' . Checkout::e(Lang::get($locale, $key, $vars)) . '</p>';
    }
}
