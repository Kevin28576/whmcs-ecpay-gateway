<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use PDO;
use WhmcsEcpay\AdminText;
use WhmcsEcpay\AdminUi;
use WhmcsEcpay\Callback;
use WhmcsEcpay\Checkout;
use WhmcsEcpay\CurlHttpClient;
use WhmcsEcpay\FormBody;
use WhmcsEcpay\Lang;
use WhmcsEcpay\Operators;
use WhmcsEcpay\StateStore;
use WhmcsEcpay\Webhook;
use WhmcsEcpay\WhmcsAdminNotifier;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 電子發票 addon 模組的設定、啟用、後台頁面、客戶中心頁面與 hook 的進入點。
 *
 * @see https://developers.whmcs.com/addon-modules/
 * @see https://developers.whmcs.com/addon-modules/client-area-output/
 * @see https://developers.whmcs.com/hooks-reference/invoices-and-quotes/
 */
final class Module
{
    /** 排程每次處理的筆數上限。 */
    public const QUEUE_LIMIT = 20;

    /** 線上折讓通知檔的路徑，與金流的通知檔位於同一個資料夾。 */
    public const NOTIFY_PATH = '/modules/gateways/callback/ecpay_invoice.php';

    /** 排程每次確認的逾期線上折讓筆數上限。 */
    private const EXPIRE_LIMIT = 5;

    /** 排程每次處理的退款發票筆數上限。 */
    private const REFUND_LIMIT = 5;

    private const CLIENT_LIMIT = 100;

    /** 登入階段中暫存開立方式儲存結果的名稱；轉回帳戶資料頁後顯示一次。 */
    private const FLASH = 'ecpay_invoice_choice';

    /** 暫存的儲存結果可顯示的秒數。 */
    private const FLASH_TTL = 600;

    /** WHMCS 的使用者權限：修改帳戶資料。 */
    private const PROFILE_PERMISSION = 'profile';
    private const INVOICES_PERMISSION = 'invoices';

    /**
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return AdminText::with(AdminText::forAddon(Config::MODULE), static function (): array {
            AdminText::alignOptions(Config::MODULE, self::dropdowns());

            return self::settings();
        });
    }

    /**
     * 設定欄位，文字為目前的後台語言。
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fields(): array
    {
        return self::settings()['fields'];
    }

    /**
     * 設定頁的內容，文字為目前的後台語言。
     *
     * @return array<string, mixed>
     */
    private static function settings(): array
    {
        return [
            'name' => AdminText::t('綠界 ECPay 電子發票'),
            'description' => AdminText::t('帳單付款後向綠界開立 B2C 電子發票，並於後台查詢、列印、作廢、折讓與註銷重開。'),
            'version' => '1.0',
            'author' => 'Kevin28576',
            'language' => 'chinese',
            'fields' => [
                'MerchantID' => [
                    'FriendlyName' => AdminText::t('特店編號'),
                    'Type' => 'text',
                    'Size' => '20',
                    'Description' => AdminText::t('綠界電子發票的特店編號（MerchantID）。'),
                ],
                'HashKey' => [
                    'FriendlyName' => 'HashKey',
                    'Type' => 'password',
                    'Size' => '30',
                    'Description' => AdminText::t('電子發票的 HashKey，與金流的金鑰不同。於綠界廠商管理後台的「系統介接設定」取得。'),
                ],
                'HashIV' => [
                    'FriendlyName' => 'HashIV',
                    'Type' => 'password',
                    'Size' => '30',
                    'Description' => AdminText::t('電子發票的 HashIV。'),
                ],
                'TestMode' => [
                    'FriendlyName' => AdminText::t('測試模式'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('使用綠界測試環境與公開的測試特店，不使用所填的特店編號與金鑰。測試環境開立的發票不會上傳財政部。'),
                ],
                AdminText::SETTING => [
                    'FriendlyName' => AdminText::t('後台語言'),
                    'Type' => 'dropdown',
                    'Options' => AdminText::OPTIONS,
                    'Default' => '繁體中文',
                    'Description' => AdminText::t('設定頁、後台頁面與後台帳單頁的顯示語言。信件與 Activity Log 維持繁體中文；紀錄的說明以繁體中文儲存，顯示時轉為此語言。'),
                ],
                'AutoIssue' => [
                    'FriendlyName' => AdminText::t('付款後自動開立'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('帳單付款後排入待開立，由 WHMCS 排程開立。未勾選時僅能於後台手動開立。'),
                ],
                'IssueDelayDays' => [
                    'FriendlyName' => AdminText::t('付款後延遲開立天數'),
                    'Type' => 'text',
                    'Size' => '5',
                    'Default' => '0',
                    'Description' => AdminText::t('0 至 %d。自動開立的發票於付款後第幾日開立，0 為排程下次執行時開立。開立前帳單若已不是 Paid 狀態（例如已退款）則不開立。', Config::MAX_DELAY_DAYS),
                ],
                'TaxType' => [
                    'FriendlyName' => AdminText::t('課稅類別'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::TAX_OPTIONS),
                    'Default' => AdminText::t('應稅'),
                    'Description' => AdminText::t('應稅的稅額由綠界依含稅金額計算。「依 WHMCS 稅額判定」逐張依帳單判定：有課稅的項目為應稅，其餘依「未課稅項目的課稅類別」；須啟用 WHMCS 的 Tax Configuration，且稅率為 5%。各課稅類別的適用條件依營業稅法，由營業人自行認定。'),
                ],
                'UntaxedType' => [
                    'FriendlyName' => AdminText::t('未課稅項目的課稅類別'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::UNTAXED_OPTIONS),
                    'Default' => AdminText::t('零稅率'),
                    'Description' => AdminText::t('課稅類別為「依 WHMCS 稅額判定」時使用。未課稅指帳單的稅率為 0（例如 Tax Exempt 的客戶），或帳單項目未勾選 Taxed。'),
                ],
                'MixedTax' => [
                    'FriendlyName' => AdminText::t('混合稅率發票'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('同一張帳單同時含應稅與未課稅的項目時，開立混合稅率發票。須先向綠界申請核可；未勾選時此類帳單列為開立失敗。'),
                ],
                'ZeroTaxReason' => [
                    'FriendlyName' => AdminText::t('零稅率原因'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::zeroTaxOptions()),
                    'Default' => self::options(Config::ZERO_TAX_REASON_UNSET),
                    'Description' => AdminText::t('零稅率發票與含零稅率項目的混合稅率發票，自 115 年 1 月 1 日起須有零稅率原因，代碼對應營業稅法第 7 條第 1 至 9 款。未指定時不送出，依綠界廠商管理後台的設定。'),
                ],
                'ClearanceMark' => [
                    'FriendlyName' => AdminText::t('通關方式'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::CLEARANCE_OPTIONS),
                    'Default' => AdminText::t('非經海關出口'),
                    'Description' => AdminText::t('零稅率與混合稅率的發票須註記通關方式。'),
                ],
                'ItemMode' => [
                    'FriendlyName' => AdminText::t('發票品項'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::ITEM_OPTIONS),
                    'Default' => AdminText::t('逐項列出帳單項目'),
                    'Description' => AdminText::t('帳單有餘額折抵，或項目合計與發票金額不符時，一律合併為單一品項。'),
                ],
                'ItemName' => [
                    'FriendlyName' => AdminText::t('單一品項的品名'),
                    'Type' => 'text',
                    'Size' => '30',
                    'Default' => Config::DEFAULT_ITEM_NAME,
                    'Description' => AdminText::t('合併為單一品項時使用，亦為折讓的預設品名。'),
                ],
                'ItemUnit' => [
                    'FriendlyName' => AdminText::t('品項單位'),
                    'Type' => 'text',
                    'Size' => '10',
                    'Default' => Config::DEFAULT_ITEM_UNIT,
                    'Description' => AdminText::t('6 個字以內。'),
                ],
                'ProductServiceID' => [
                    'FriendlyName' => AdminText::t('產品服務別代號'),
                    'Type' => 'text',
                    'Size' => '15',
                    'Description' => AdminText::t('選填。於綠界設定字軌分類時填寫對應的代號，僅限英數字 1 至 10 碼。'),
                ],
                'TaxIdField' => [
                    'FriendlyName' => AdminText::t('統一編號的欄位名稱'),
                    'Type' => 'text',
                    'Size' => '30',
                    'Description' => AdminText::t('選填。「Custom Client Fields」的欄位名稱（Field Name）。留空時使用客戶資料的 Tax ID 欄位，且僅 8 碼數字視為統一編號。'),
                ],
                'BarcodeField' => [
                    'FriendlyName' => AdminText::t('手機條碼的欄位名稱'),
                    'Type' => 'text',
                    'Size' => '30',
                    'Description' => AdminText::t('選填。「Custom Client Fields」的欄位名稱（Field Name）。'),
                ],
                'LoveCodeField' => [
                    'FriendlyName' => AdminText::t('捐贈碼的欄位名稱'),
                    'Type' => 'text',
                    'Size' => '30',
                    'Description' => AdminText::t('選填。「Custom Client Fields」的欄位名稱（Field Name）。'),
                ],
                'CitizenField' => [
                    'FriendlyName' => AdminText::t('自然人憑證的欄位名稱'),
                    'Type' => 'text',
                    'Size' => '30',
                    'Description' => AdminText::t('選填。「Custom Client Fields」的欄位名稱（Field Name），內容為自然人憑證條碼：2 碼英文字母加 14 碼數字。'),
                ],
                'ClientChoice' => [
                    'FriendlyName' => AdminText::t('客戶可於客戶中心選擇開立方式'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('於客戶中心提供表單，預設顯示於電子發票頁（index.php?m=%s）。客戶可選擇綠界載具、手機條碼、自然人憑證、捐贈或統一編號，儲存時檢查格式。客戶儲存後，其發票依此選擇開立，不再讀取統一編號、手機條碼、捐贈碼與自然人憑證的欄位。', Config::MODULE),
                ],
                'ChoicePlace' => [
                    'FriendlyName' => AdminText::t('開立方式表單的位置'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::PLACE_OPTIONS),
                    'Default' => AdminText::t('電子發票頁'),
                    'Description' => AdminText::t('「客戶可於客戶中心選擇開立方式」開啟時適用。選擇帳戶資料頁時，表單改由帳戶資料頁（clientarea.php?action=details）顯示，電子發票頁僅保留前往該頁的連結。使用中的佈景須先於 clientareadetails.tpl 加入 {$ecpayChoiceForm nofilter}，否則客戶無處設定。'),
                ],
                'Donees' => [
                    'FriendlyName' => AdminText::t('捐贈機構'),
                    'Type' => 'textarea',
                    'Rows' => '9',
                    'Cols' => '40',
                    'Description' => AdminText::t('客戶於客戶中心選擇捐贈時可選的機構。一行一家，格式為「捐贈碼|名稱」，例如 919|創世基金會；格式不符的行不採用。留空時僅顯示捐贈碼輸入欄。'),
                ],
                'VerifyCarrier' => [
                    'FriendlyName' => AdminText::t('開立前驗證手機條碼與捐贈碼'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::VERIFY_OPTIONS),
                    'Default' => AdminText::t('不驗證'),
                    'Description' => AdminText::t('開立前向綠界查詢手機條碼或捐贈碼是否存在。查詢經由財政部系統，無法取得結果時照常開立。'),
                ],
                'RefundAction' => [
                    'FriendlyName' => AdminText::t('退款後自動處理發票'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::REFUND_OPTIONS),
                    'Default' => AdminText::t('不自動處理'),
                    'Description' => AdminText::t('帳單有退款交易時，由 WHMCS 排程依尚未折讓的退款金額處理。「可作廢時作廢」僅用於全額退款、沒有折讓且仍在作廢期限內的發票。帳單取消或刪除但沒有退款交易時不處理。'),
                ],
                'RefundAllowance' => [
                    'FriendlyName' => AdminText::t('自動折讓的方式'),
                    'Type' => 'dropdown',
                    'Options' => self::options(Config::REFUND_ALLOWANCE_OPTIONS),
                    'Default' => AdminText::t('紙本折讓'),
                    'Description' => AdminText::t('紙本折讓開立後須將折讓單交買方簽回留存；線上折讓由綠界寄信，買方同意後才成立。'),
                ],
                'InvoiceNote' => [
                    'FriendlyName' => AdminText::t('於帳單備註記錄發票號碼'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('開立後於 WHMCS 帳單的備註加上發票號碼，客戶可於帳單頁看到。'),
                ],
                'NotifyFailure' => [
                    'FriendlyName' => AdminText::t('開立失敗時通知管理員'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('發票列為開立失敗時，以 WHMCS 的管理員通知信寄送。未勾選時僅列於「開立失敗」並記錄於 Activity Log。'),
                ],
                'NotifyRefund' => [
                    'FriendlyName' => AdminText::t('退款後未能自動處理時通知管理員'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('已啟用「退款後自動處理發票」而未能自動作廢或折讓時，以 WHMCS 的管理員通知信寄送。未勾選時僅列於「待處理」並記錄於 Activity Log。'),
                ],
                'TrackAlert' => [
                    'FriendlyName' => AdminText::t('字軌存量提醒門檻'),
                    'Type' => 'text',
                    'Size' => '8',
                    'Description' => AdminText::t('選填。填寫後由排程每日查詢字軌存量；本期使用中的字軌剩餘張數低於此數時，於後台頁面標示，期末並檢查下一期是否已設定字軌。留空或 0 為不檢查。'),
                ],
                'NotifyTracks' => [
                    'FriendlyName' => AdminText::t('字軌不足時通知管理員'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('字軌存量低於門檻，或期末尚無下一期的字軌時，以 WHMCS 的管理員通知信提醒，每期各一次。未勾選時僅於後台頁面標示。'),
                ],
                'ClientArea' => [
                    'FriendlyName' => AdminText::t('於客戶中心顯示發票'),
                    'Type' => 'yesno',
                    'Description' => AdminText::t('於客戶中心的 Billing 選單加入發票列表頁（index.php?m=%s），顯示客戶名下已開立的發票號碼、開立時間、金額與買方類型。', Config::MODULE),
                ],
                'NotifyUrl' => [
                    'FriendlyName' => AdminText::t('通知網址'),
                    'Type' => 'text',
                    'Size' => '60',
                    'Description' => AdminText::t('選填。線上折讓的買方同意通知使用，留空時使用 WHMCS 的系統網址。綠界須能連線至 %s，僅支援連接埠 80 與 443。', self::NOTIFY_PATH),
                ],
                'Prefix' => [
                    'FriendlyName' => AdminText::t('自訂編號前綴'),
                    'Type' => 'text',
                    'Size' => '10',
                    'Default' => Config::DEFAULT_PREFIX,
                    'Description' => AdminText::t('英數字 6 碼以內。多個 WHMCS 共用同一個特店編號時請設定不同的前綴。'),
                ],
                Operators::SETTING => Operators::field(AdminText::t('電子發票頁的操作（開立、作廢、折讓、註銷重開、重寄通知、查詢與設定客戶的開立方式）')),
            ],
        ];
    }

    /**
     * 將已儲存的 dropdown 設定值改寫為目前後台語言的選項文字。
     */
    public static function alignOptions(): void
    {
        AdminText::with(AdminText::forAddon(Config::MODULE), static function (): void {
            AdminText::alignOptions(Config::MODULE, self::dropdowns());
        });
    }

    /**
     * 儲存值不在選項內的下拉設定名稱。此類設定依第一個選項處理。
     * 零稅率原因以開頭的代碼判讀，代碼有效時不列入。
     *
     * @param array<mixed> $values addon 模組的設定值
     *
     * @return list<string>
     */
    private static function unrecognised(array $values): array
    {
        $names = [
            'TaxType' => AdminText::t('課稅類別'),
            'UntaxedType' => AdminText::t('未課稅項目的課稅類別'),
            'ZeroTaxReason' => AdminText::t('零稅率原因'),
            'ClearanceMark' => AdminText::t('通關方式'),
            'ItemMode' => AdminText::t('發票品項'),
            'ChoicePlace' => AdminText::t('開立方式表單的位置'),
            'VerifyCarrier' => AdminText::t('開立前驗證手機條碼與捐贈碼'),
            'RefundAction' => AdminText::t('退款後自動處理發票'),
            'RefundAllowance' => AdminText::t('自動折讓的方式'),
        ];

        $unknown = [];
        foreach (self::dropdowns() as $key => $options) {
            $value = $values[$key] ?? null;
            if ($key === 'ZeroTaxReason' && Config::zeroTaxCode($value) !== '') {
                continue;
            }
            if (is_string($value) && trim($value) !== '' && AdminText::optionIndex($options, $value) === null) {
                $unknown[] = $names[$key] ?? $key;
            }
        }

        return $unknown;
    }

    /**
     * dropdown 設定的選項清單（原文），以設定鍵為索引。
     *
     * @return array<string, string>
     */
    public static function dropdowns(): array
    {
        return [
            'TaxType' => Config::TAX_OPTIONS,
            'UntaxedType' => Config::UNTAXED_OPTIONS,
            'ZeroTaxReason' => Config::zeroTaxOptions(),
            'ClearanceMark' => Config::CLEARANCE_OPTIONS,
            'ItemMode' => Config::ITEM_OPTIONS,
            'ChoicePlace' => Config::PLACE_OPTIONS,
            'VerifyCarrier' => Config::VERIFY_OPTIONS,
            'RefundAction' => Config::REFUND_OPTIONS,
            'RefundAllowance' => Config::REFUND_ALLOWANCE_OPTIONS,
        ];
    }

    /** 選項清單於目前後台語言的內容。 */
    private static function options(string $options): string
    {
        $labels = self::optionLabels();

        return implode(',', array_map(static fn (string $option): string => $labels[$option] ?? $option, explode(',', $options)));
    }

    /**
     * 各選項於目前後台語言的文字，以原文為鍵。
     *
     * 選項清單的原文定義於 Config，設定值依選項於清單中的位置判讀。譯文不可含半形逗號。
     *
     * @return array<string, string>
     */
    private static function optionLabels(): array
    {
        return [
            '應稅' => AdminText::t('應稅'),
            '零稅率' => AdminText::t('零稅率'),
            '免稅' => AdminText::t('免稅'),
            '依 WHMCS 稅額判定' => AdminText::t('依 WHMCS 稅額判定'),
            '非經海關出口' => AdminText::t('非經海關出口'),
            '經海關出口' => AdminText::t('經海關出口'),
            '逐項列出帳單項目' => AdminText::t('逐項列出帳單項目'),
            '合併為單一品項' => AdminText::t('合併為單一品項'),
            '電子發票頁' => AdminText::t('電子發票頁'),
            '帳戶資料頁' => AdminText::t('帳戶資料頁'),
            '不驗證' => AdminText::t('不驗證'),
            '不存在時改存綠界載具' => AdminText::t('不存在時改存綠界載具'),
            '不存在時列為開立失敗' => AdminText::t('不存在時列為開立失敗'),
            '不自動處理' => AdminText::t('不自動處理'),
            '可作廢時作廢，其餘開立折讓' => AdminText::t('可作廢時作廢，其餘開立折讓'),
            '一律開立折讓' => AdminText::t('一律開立折讓'),
            '紙本折讓' => AdminText::t('紙本折讓'),
            '線上折讓' => AdminText::t('線上折讓'),
            '未指定（依綠界廠商管理後台的設定）' => AdminText::t('未指定（依綠界廠商管理後台的設定）'),
            '71 外銷貨物' => AdminText::t('71 外銷貨物'),
            '72 與外銷有關之勞務或在國內提供而在國外使用之勞務' => AdminText::t('72 與外銷有關之勞務或在國內提供而在國外使用之勞務'),
            '73 免稅商店銷售與過境或出境旅客之貨物' => AdminText::t('73 免稅商店銷售與過境或出境旅客之貨物'),
            '74 銷售與保稅區營業人供營運之貨物或勞務' => AdminText::t('74 銷售與保稅區營業人供營運之貨物或勞務'),
            '75 國際間之運輸' => AdminText::t('75 國際間之運輸'),
            '76 國際運輸用之船舶、航空器及遠洋漁船' => AdminText::t('76 國際運輸用之船舶、航空器及遠洋漁船'),
            '77 銷售與國際運輸用之船舶、航空器及遠洋漁船所使用之貨物或修繕勞務' => AdminText::t('77 銷售與國際運輸用之船舶、航空器及遠洋漁船所使用之貨物或修繕勞務'),
            '78 保稅區營業人銷售與課稅區營業人未輸往課稅區而直接出口之貨物' => AdminText::t('78 保稅區營業人銷售與課稅區營業人未輸往課稅區而直接出口之貨物'),
            '79 保稅區營業人銷售與課稅區營業人存入自由港區事業或保稅倉庫、物流中心以供外銷之貨物' => AdminText::t('79 保稅區營業人銷售與課稅區營業人存入自由港區事業或保稅倉庫、物流中心以供外銷之貨物'),
        ];
    }

    /**
     * @return array{status: string, description: string}
     */
    public static function activate(): array
    {
        return AdminText::with(AdminText::forAddon(Config::MODULE), static fn (): array => self::install());
    }

    /**
     * @return array{status: string, description: string}
     */
    private static function install(): array
    {
        try {
            Store::fromWhmcs()->ensureTables();
        } catch (\Throwable $e) {
            return ['status' => 'error', 'description' => AdminText::t('無法建立資料表（%s）。', get_class($e))];
        }

        return ['status' => 'success', 'description' => AdminText::t('已啟用。請填寫特店編號與金鑰，並於「Access Control」設定可使用此模組的管理員角色。')];
    }

    /**
     * 停用時的訊息。資料表不刪除。
     *
     * @return array{status: string, description: string}
     */
    public static function deactivate(): array
    {
        return AdminText::with(AdminText::forAddon(Config::MODULE), static fn (): array => [
            'status' => 'success',
            'description' => AdminText::t('已停用。發票紀錄表（mod_ecpay_invoices、mod_ecpay_invoice_allowances）予以保留。'),
        ]);
    }

    /**
     * 後台頁面的內容。
     *
     * @param array<mixed> $vars  WHMCS 傳入的變數，含設定值
     * @param array<mixed> $query
     * @param array<mixed> $post
     */
    public static function output(array $vars, array $query, array $post, int $now): string
    {
        return AdminText::with(self::language($vars), static fn (): string => self::render($vars, $query, $post, $now));
    }

    /**
     * @param array<mixed> $vars
     * @param array<mixed> $query
     * @param array<mixed> $post
     */
    private static function render(array $vars, array $query, array $post, int $now): string
    {
        try {
            $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
            $config = Config::fromArray($vars);
            $stored = Config::fromWhmcs($pdo);

            $warnings = [];
            if (!$config->isConfigured()) {
                $warnings[] = AdminText::t('尚未填寫特店編號與金鑰，或 HashKey、HashIV 不是 16 碼。請至「System Settings → Addon Modules」填寫。');
            } elseif (!$stored->sameCredentials($config)) {
                $warnings[] = AdminText::t('排程讀取到的設定與此頁不同，自動開立可能無法運作。請至「System Settings → Addon Modules」重新儲存設定。');
            }
            $unknown = self::unrecognised($vars);
            if ($unknown !== []) {
                $warnings[] = AdminText::t(
                    '下列設定的儲存值不在選項內，已依第一個選項處理：%s。請至「System Settings → Addon Modules」重新選擇後儲存。',
                    implode(AdminText::t('、'), $unknown)
                );
            }
            if ($config->testMode) {
                $warnings[] = AdminText::t('測試模式：使用綠界測試環境與公開的測試特店，開立的發票不會上傳財政部。');
            }
            if (!function_exists('openssl_encrypt') || !function_exists('curl_init')) {
                $warnings[] = AdminText::t('主機缺少 openssl 或 curl 擴充，無法連線至綠界。');
            }
            if (($query[AdminPage::EXPORT] ?? null) === 'csv') {
                $warnings[] = AdminText::t('無法送出匯出檔：頁面已開始輸出。');
            }

            $sessionId = (string) session_id();
            $adminId = is_scalar($_SESSION['adminid'] ?? null) ? (string) $_SESSION['adminid'] : '';
            $whmcsToken = function_exists('generate_token') ? generate_token('plain') : '';

            $operators = Operators::fromWhmcs($config->operatorRoles);
            $permitted = $operators->allowed();
            $warnings = array_merge($warnings, array_values(array_filter([$operators->warning(), $permitted ? '' : Operators::denied()])));

            return self::page(
                $pdo,
                $config,
                !$permitted || $sessionId === '' || $adminId === '' ? '' : $sessionId . '|' . $adminId,
                is_string($whmcsToken) ? $whmcsToken : '',
                $warnings,
                !$permitted
            )->html(
                is_string($vars['modulelink'] ?? null) ? $vars['modulelink'] : '',
                $query,
                self::posted($post, (string) @file_get_contents('php://input')),
                $now
            );
        } catch (\Throwable $e) {
            self::log('後台頁面發生錯誤（' . get_class($e) . '）');

            return AdminUi::box(AdminUi::ERROR, '', AdminText::t('無法顯示頁面，請查看 WHMCS 的 Activity Log。'));
        }
    }

    /**
     * 匯出發票紀錄。網址未要求匯出時回傳 null。
     *
     * @param array<mixed> $vars
     * @param array<mixed> $query
     *
     * @return array{name: string, content: string}|null
     */
    public static function export(array $vars, array $query, int $now): ?array
    {
        if (($query[AdminPage::EXPORT] ?? null) !== 'csv') {
            return null;
        }

        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();

        return [
            'name' => 'ecpay-invoices-' . self::date($now, 'Ymd-His') . '.csv',
            'content' => AdminText::with(
                self::language($vars),
                static fn (): string => self::page($pdo, Config::fromArray($vars), '', '', [])->csv($query)
            ),
        ];
    }

    /**
     * 線上折讓的買方同意通知。
     *
     * @see https://developers.ecpay.com.tw/15391/
     */
    public static function notify(string $rawBody, int $now): never
    {
        ignore_user_abort(true);

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            Callback::respond('0|Method Not Allowed');
        }

        try {
            $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
            $reply = (new AllowanceNotice(new Store($pdo), Config::fromWhmcs($pdo)))->handle($rawBody, $now);
        } catch (\Throwable) {
            $reply = '0|Error';
        }

        Callback::respond($reply);
    }

    /**
     * 客戶中心的電子發票頁：發票列表與開立方式表單。
     *
     * 表單的位置為帳戶資料頁時，此頁不顯示表單，僅處理該表單的送出：
     * 儲存結果暫存於登入階段，並回傳 redirect（帳戶資料頁的網址），由呼叫端轉址。
     *
     * 發票列表僅提供給可檢視帳單的使用者，表單僅提供給可修改帳戶資料的使用者；
     * 不符時不顯示內容、不儲存，並於頁面說明原因。
     *
     * @param array<mixed> $post
     * @param string       $raw   原始的請求內容
     * @param array<mixed> $query 網址的參數
     *
     * @return array<string, mixed>
     *
     * @see https://developers.whmcs.com/addon-modules/client-area-output/
     */
    public static function clientArea(array $post = [], string $raw = '', int $now = 0, array $query = []): array
    {
        $locale = Lang::locale(Lang::whmcsLanguage([]));
        $title = Lang::get($locale, 'invoice_title');
        $now = $now > 0 ? $now : time();

        $rows = [];
        $listed = false;
        $choice = null;
        $moved = null;
        $notices = [];
        try {
            $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
            $config = Config::fromWhmcs($pdo);
            $clientId = self::clientId();
            $data = new WhmcsData($pdo);

            $listed = $config->clientArea;
            if ($listed && $clientId > 0 && !self::mayViewInvoices($data, $clientId)) {
                $listed = false;
                $notices[] = Lang::get($locale, 'invoice_denied');
            }

            if ($config->clientChoice && $clientId > 0) {
                $form = self::choiceForm($pdo, $config, $clientId);
                $fields = $post === [] && $raw === '' ? [] : self::posted($post, $raw);
                $invoiceId = self::ownInvoice($data, $query, $clientId);
                $mayEdit = self::mayEditProfile($data, $clientId);

                if ($config->choicePlace === Config::PLACE_DETAILS) {
                    $result = $form->submit($clientId, $fields, $locale, $now, $mayEdit);
                    if ($result !== null) {
                        $_SESSION[self::FLASH] = ['client' => $clientId, 'time' => $now] + $result;

                        return ['redirect' => self::detailsUrl($invoiceId)];
                    }
                    $moved = [
                        'text' => Lang::get($locale, 'choice_moved'),
                        'label' => Lang::get($locale, 'choice_moved_link'),
                        'url' => self::detailsUrl(0),
                    ];
                } elseif ($mayEdit) {
                    $choice = $form->view($clientId, $fields, $locale, $now, $invoiceId);
                } else {
                    // 不可修改帳戶資料的使用者：不儲存，也不顯示表單與已儲存的內容。
                    $result = $form->submit($clientId, $fields, $locale, $now, false);
                    $notices[] = $result === null ? Lang::get($locale, 'choice_denied') : $result['notice']['message'];
                }
            }
            if ($listed && $clientId > 0) {
                foreach ((new Store($pdo))->forClient($clientId, self::CLIENT_LIMIT) as $record) {
                    $rows[] = self::clientRow($record, $locale);
                }
            }
        } catch (\Throwable $e) {
            self::log('客戶中心頁面發生錯誤（' . get_class($e) . '）');
        }

        $text = [];
        foreach (['bill', 'number', 'date', 'amount', 'buyer', 'status', 'empty', 'note'] as $key) {
            $text[$key] = Lang::get($locale, 'invoice_' . $key);
        }

        return [
            'pagetitle' => $title,
            'breadcrumb' => ['index.php?m=' . Config::MODULE => $title],
            'templatefile' => 'invoices',
            'requirelogin' => true,
            'vars' => [
                'ecpayTitle' => $title,
                'ecpayInvoices' => $rows,
                'ecpayText' => $text,
                'ecpayListed' => $listed,
                'ecpayChoice' => $choice,
                'ecpayChoiceForm' => $choice['html'] ?? '',
                'ecpayChoiceMoved' => $moved,
                'ecpayNotices' => $notices,
            ],
        ];
    }

    /**
     * ClientAreaPageProfile：表單的位置為帳戶資料頁時，提供開立方式表單的 HTML（{$ecpayChoiceForm}）。
     *
     * 僅於功能開啟、客戶已登入且登入的使用者可修改帳戶資料時提供。
     * 前一次儲存的結果與未儲存的輸入內容取自登入階段，顯示一次後清除。
     *
     * @param array<mixed> $query 網址的參數
     *
     * @return array<string, string>
     *
     * @see https://developers.whmcs.com/hooks-reference/client-area-interface/
     */
    public static function clientProfile(array $query = [], int $now = 0): array
    {
        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $config = Config::fromWhmcs($pdo);
        if (!$config->clientChoice || $config->choicePlace !== Config::PLACE_DETAILS) {
            return [];
        }

        $clientId = self::clientId();
        $data = new WhmcsData($pdo);
        if ($clientId < 1 || !self::mayEditProfile($data, $clientId)) {
            return [];
        }

        $now = $now > 0 ? $now : time();
        [$notice, $entered] = self::flash($clientId, $now);
        $view = self::choiceForm($pdo, $config, $clientId)->show(
            $clientId,
            Lang::locale(Lang::whmcsLanguage([])),
            $notice,
            $entered,
            self::ownInvoice($data, $query, $clientId)
        );

        return $view === null ? [] : ['ecpayChoiceForm' => $view['html']];
    }

    /**
     * ClientAreaPageViewInvoice：提供帳單頁樣板可用的資料。
     *
     * 僅提供給帳單所屬的客戶，且登入的使用者可檢視帳單。
     *
     * - ecpayInvoice：帳單已開立的發票；「於客戶中心顯示發票」開啟時提供。
     * - ecpayInvoiceChoice：Unpaid 且尚未開立發票的帳單目前的開立方式；
     *   「客戶可於客戶中心選擇開立方式」開啟時提供。不向綠界查詢。
     *
     * @param array<mixed> $vars
     *
     * @return array<string, mixed>
     *
     * @see https://developers.whmcs.com/hooks-reference/client-area-interface/
     */
    public static function clientInvoice(array $vars): array
    {
        $invoiceId = is_numeric($vars['invoiceid'] ?? null) ? (int) $vars['invoiceid'] : 0;
        if ($invoiceId < 1) {
            return [];
        }

        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $config = Config::fromWhmcs($pdo);
        if (!$config->clientArea && !$config->clientChoice) {
            return [];
        }

        // 僅提供給帳單所屬的客戶。
        $clientId = self::clientId();
        $data = new WhmcsData($pdo);
        $invoice = $clientId > 0 ? $data->invoice($invoiceId) : null;
        if ($invoice === null || $invoice['clientId'] !== $clientId || !self::mayViewInvoices($data, $clientId)) {
            return [];
        }

        $locale = Lang::locale(Lang::whmcsLanguage([]));
        foreach ((new Store($pdo))->forInvoice($invoiceId, 5) as $record) {
            if ($record['status'] === Store::ISSUED || $record['status'] === Store::VOID) {
                return $config->clientArea ? ['ecpayInvoice' => self::clientRow($record, $locale)] : [];
            }
        }

        if (!$config->clientChoice || $invoice['status'] !== 'Unpaid') {
            return [];
        }
        $line = self::choiceLine($pdo, $config, $data, $clientId, $invoiceId, $locale);

        return $line === null ? [] : ['ecpayInvoiceChoice' => $line];
    }

    /**
     * 帳單頁顯示的目前開立方式。判斷方式與開立發票時相同；資料不符開立條件時，文字為重新設定的提示。
     *
     * 登入的使用者不可修改帳戶資料時，url 與 action 為空字串。
     *
     * @return array{label: string, text: string, url: string, action: string}|null
     */
    private static function choiceLine(PDO $pdo, Config $config, WhmcsData $data, int $clientId, int $invoiceId, string $locale): ?array
    {
        $client = $data->client($clientId);
        if ($client === null) {
            return null;
        }

        try {
            $text = Issuer::buyerFor($config, $data, new Choices($pdo), $client, $clientId)->describe($locale, $config->donees);
        } catch (Rejected) {
            $text = Lang::get($locale, 'choice_line_invalid');
        }

        if (!self::mayEditProfile($data, $clientId)) {
            $url = '';
        } elseif ($config->choicePlace === Config::PLACE_DETAILS) {
            $url = self::detailsUrl($invoiceId);
        } else {
            $url = ChoiceForm::url($invoiceId) . '#' . ChoiceHtml::ANCHOR;
        }

        return [
            'label' => Lang::get($locale, 'choice_line_label'),
            'text' => $text,
            'url' => $url,
            'action' => $url === '' ? '' : Lang::get($locale, 'choice_line_action'),
        ];
    }

    private static function choiceForm(PDO $pdo, Config $config, int $clientId): ChoiceForm
    {
        $sessionId = (string) session_id();

        return new ChoiceForm(
            new Choices($pdo),
            $config,
            new Api(new CurlHttpClient()),
            $sessionId === '' ? '' : $sessionId . '|' . $clientId
        );
    }

    /** 帳戶資料頁中表單區塊的網址；帶帳單編號時區塊顯示返回帳單的連結。 */
    private static function detailsUrl(int $invoiceId): string
    {
        return 'clientarea.php?action=details'
            . ($invoiceId > 0 ? '&' . ChoiceForm::INVOICE . '=' . $invoiceId : '')
            . '#' . ChoiceHtml::ANCHOR;
    }

    /**
     * 網址所帶的帳單編號。須為正整數且帳單屬於該客戶，否則為 0。
     *
     * @param array<mixed> $query
     */
    private static function ownInvoice(WhmcsData $data, array $query, int $clientId): int
    {
        $value = $query[ChoiceForm::INVOICE] ?? null;
        if ((!is_string($value) && !is_int($value)) || preg_match('/\A[1-9][0-9]{0,9}\z/', (string) $value) !== 1) {
            return 0;
        }

        $invoiceId = (int) $value;

        return $data->invoiceOwner($invoiceId) === $clientId ? $invoiceId : 0;
    }

    /**
     * 取出並清除登入階段中暫存的儲存結果。僅採用同一客戶且未逾時的內容。
     *
     * @return array{0: array{ok: bool, message: string}|null, 1: array<string, string>|null}
     */
    private static function flash(int $clientId, int $now): array
    {
        $flash = $_SESSION[self::FLASH] ?? null;
        unset($_SESSION[self::FLASH]);

        if (
            !is_array($flash)
            || ($flash['client'] ?? null) !== $clientId
            || !is_int($flash['time'] ?? null)
            || abs($now - $flash['time']) > self::FLASH_TTL
            || !is_array($flash['notice'] ?? null)
            || !is_string($flash['notice']['message'] ?? null)
        ) {
            return [null, null];
        }

        $entered = null;
        if (is_array($flash['entered'] ?? null)) {
            $entered = [];
            foreach ($flash['entered'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $entered[$name] = $value;
                }
            }
        }

        return [['ok' => ($flash['notice']['ok'] ?? false) === true, 'message' => $flash['notice']['message']], $entered];
    }

    /** 登入的使用者是否可修改該客戶的帳戶資料（profile 權限）。 */
    private static function mayEditProfile(WhmcsData $data, int $clientId): bool
    {
        return self::permitted($data, $clientId, self::PROFILE_PERMISSION);
    }

    /** 登入的使用者是否可檢視該客戶的帳單（invoices 權限）。 */
    private static function mayViewInvoices(WhmcsData $data, int $clientId): bool
    {
        return self::permitted($data, $clientId, self::INVOICES_PERMISSION);
    }

    /**
     * 登入的使用者對該客戶帳戶是否具有指定的權限。
     *
     * 帳戶擁有者具有全部權限；管理員以 Login as Owner 登入時視為具有權限。
     * 無法判斷時回傳 false。
     *
     * @see https://classdocs.whmcs.com/9.0/WHMCS/Authentication/CurrentUser.html
     */
    private static function permitted(WhmcsData $data, int $clientId, string $permission): bool
    {
        if (!class_exists('\\WHMCS\\Authentication\\CurrentUser')) {
            return false;
        }

        try {
            $current = new \WHMCS\Authentication\CurrentUser();
            $user = $current->user();
            if (
                is_object($user)
                && is_numeric($user->id ?? null)
                && $data->userPermitted((int) $user->id, $clientId, $permission)
            ) {
                return true;
            }

            return $current->isMasqueradingAdmin();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * 客戶中心選單的項目。未啟用，或此頁僅剩前往帳戶資料頁的連結時回傳 null。
     *
     * @return array{label: string, uri: string}|null
     */
    public static function clientMenu(): ?array
    {
        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $config = Config::fromWhmcs($pdo);
        if (!$config->clientArea && (!$config->clientChoice || $config->choicePlace === Config::PLACE_DETAILS)) {
            return null;
        }

        return [
            'label' => Lang::get(Lang::locale(Lang::whmcsLanguage([])), 'invoice_title'),
            'uri' => 'index.php?m=' . Config::MODULE,
        ];
    }

    /**
     * 表單送出的欄位。
     *
     * WHMCS 會先處理輸入值，優先解析原始的請求內容；無法取得時使用 $_POST，並還原其中的 HTML 實體。
     *
     * @param array<mixed> $post
     *
     * @return array<string, string>
     */
    public static function posted(array $post, string $raw): array
    {
        $fields = FormBody::parse($raw);
        if ($fields !== null) {
            return $fields;
        }

        $fields = [];
        foreach ($post as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $fields[$name] = html_entity_decode((string) $value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            }
        }

        return $fields;
    }

    /**
     * InvoicePaid：啟用自動開立時，將帳單排入待開立。
     *
     * @param array<mixed> $vars
     */
    public static function invoicePaid(array $vars, int $now): void
    {
        $invoiceId = is_numeric($vars['invoiceid'] ?? null) ? (int) $vars['invoiceid'] : 0;
        if ($invoiceId < 1) {
            return;
        }

        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $config = Config::fromWhmcs($pdo);
        if (!$config->autoIssue || !$config->isConfigured()) {
            return;
        }

        self::services($pdo, $config)['issuer']->enqueue($invoiceId, $now, true);
    }

    /**
     * PreDeleteClient：刪除該客戶儲存的發票開立方式，尚未開立的發票不再開立，並清除發票紀錄的買方欄位。
     *
     * @param array<mixed> $vars
     */
    public static function clientDeleted(array $vars): void
    {
        $clientId = is_numeric($vars['userid'] ?? null) ? (int) $vars['userid'] : 0;
        if ($clientId < 1) {
            return;
        }

        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $deleted = (new Choices($pdo))->delete($clientId);
        $changed = (new Store($pdo))->forgetClient($clientId, AdminText::zh('客戶已刪除'), time());
        if (!function_exists('logActivity')) {
            return;
        }
        if ($deleted) {
            logActivity('ECPay 電子發票：客戶 #' . $clientId . ' 已刪除，一併刪除其發票開立方式');
        }
        if ($changed > 0) {
            logActivity('ECPay 電子發票：客戶 #' . $clientId . ' 已刪除，已更新 ' . $changed . ' 筆發票紀錄（清除買方欄位，尚未開立者不再開立）');
        }
    }

    /**
     * AfterCronJob：開立到期的待開立發票、確認逾期的線上折讓、處理退款的發票，並檢查字軌存量。
     */
    public static function cron(int $now): void
    {
        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        $config = Config::fromWhmcs($pdo);
        if (!$config->isConfigured()) {
            return;
        }

        $services = self::services($pdo, $config);
        $services['issuer']->runQueue($now, self::QUEUE_LIMIT);

        try {
            $services['followup']->expirePending($now, self::EXPIRE_LIMIT);
        } catch (\Throwable $e) {
            self::log('確認逾期的線上折讓時發生錯誤（' . get_class($e) . '）');
        }

        try {
            $services['refunds']->run($now, self::REFUND_LIMIT);
        } catch (\Throwable $e) {
            self::log('處理退款的發票時發生錯誤（' . get_class($e) . '）');
        }

        try {
            $services['tracks']->runDaily($now);
        } catch (\Throwable $e) {
            self::log('檢查字軌存量時發生錯誤（' . get_class($e) . '）');
        }
    }

    /**
     * AdminInvoicesControlsOutput：於後台帳單頁顯示該帳單的發票狀態。
     *
     * @param array<mixed> $vars
     */
    public static function adminInvoice(array $vars): string
    {
        return AdminText::with(AdminText::forAddon(Config::MODULE), static fn (): string => self::invoiceStatus($vars));
    }

    /**
     * @param array<mixed> $vars
     */
    private static function invoiceStatus(array $vars): string
    {
        $invoiceId = is_numeric($vars['invoiceid'] ?? null) ? (int) $vars['invoiceid'] : 0;
        if ($invoiceId < 1) {
            return '';
        }

        $pdo = \WHMCS\Database\Capsule::connection()->getPdo();
        if (!Config::fromWhmcs($pdo)->isConfigured()) {
            return '';
        }

        $link = 'addonmodules.php?module=' . Config::MODULE;
        $store = new Store($pdo);
        $records = $store->forInvoice($invoiceId, 5);
        $refunded = (new WhmcsData($pdo))->refunded([$invoiceId])[$invoiceId] ?? 0.0;

        $lines = [];
        foreach ($records as $record) {
            $pending = $record['status'] === Store::ISSUED
                ? Store::refundedTwd($record, $refunded) - $store->allowanceTotal($record['id'])
                : 0;

            $lines[] = match ($record['status']) {
                Store::ISSUED => AdminText::t('%s（已開立，NT$ %s）', Checkout::e($record['invoiceNo']), number_format($record['amount'])),
                Store::VOID => AdminText::t('%s（已作廢）', Checkout::e($record['invoiceNo'])),
                Store::FAILED => AdminText::t('開立失敗'),
                default => AdminText::t('待開立'),
            } . ($pending >= 1 ? ' <span class="textred">' . AdminText::t('已退款 NT$ %s 尚未折讓', number_format($pending)) . '</span>' : '')
                . ' <a href="' . $link . '&amp;record=' . $record['id'] . '">' . AdminText::t('管理') . '</a>';
        }
        if ($lines === []) {
            $lines[] = AdminText::t('尚未開立') . ' <a href="' . $link . '&amp;invoice=' . $invoiceId . '">' . AdminText::t('前往開立') . '</a>';
        }

        return '<div class="ecpay-invoice-status" style="margin:10px 0;text-align:left">'
            . '<strong>' . AdminText::t('綠界電子發票：') . '</strong>' . implode(AdminText::t('、'), $lines) . '</div>';
    }

    /**
     * @return array{store: Store, data: WhmcsData, api: Api, issuer: Issuer, followup: Followup, tracks: Tracks, refunds: RefundHandler, choices: Choices}
     */
    private static function services(PDO $pdo, Config $config): array
    {
        $store = new Store($pdo);
        $data = new WhmcsData($pdo);
        $api = new Api(new CurlHttpClient());
        $notifier = new WhmcsAdminNotifier();
        $choices = new Choices($pdo);
        $webhook = Webhook::fromWhmcs(...);
        $issuer = new Issuer($store, $data, $api, $config, $notifier, $choices, $webhook);
        $followup = new Followup($store, $data, $api, $config, $issuer, self::notifyUrl($config));

        return [
            'store' => $store,
            'data' => $data,
            'api' => $api,
            'issuer' => $issuer,
            'followup' => $followup,
            'tracks' => new Tracks($api, $config, new StateStore($pdo), $notifier, $webhook),
            'refunds' => new RefundHandler($store, $data, $issuer, $followup, $config, $notifier, $webhook),
            'choices' => $choices,
        ];
    }

    /**
     * @param list<string> $warnings
     */
    private static function page(PDO $pdo, Config $config, string $sessionKey, string $whmcsToken, array $warnings, bool $readOnly = false): AdminPage
    {
        $services = self::services($pdo, $config);

        return new AdminPage(
            $services['store'],
            $services['issuer'],
            $services['data'],
            $config,
            $sessionKey,
            $whmcsToken,
            $warnings,
            $services['followup'],
            $services['tracks'],
            $services['choices'],
            $readOnly
        );
    }

    /**
     * 後台頁面的語言。WHMCS 傳入的設定值優先，未傳入時讀取已儲存的設定。
     *
     * @param array<mixed> $vars
     */
    private static function language(array $vars): string
    {
        return isset($vars[AdminText::SETTING])
            ? AdminText::locale($vars[AdminText::SETTING])
            : AdminText::forAddon(Config::MODULE);
    }

    /** 線上折讓的通知網址；無法組成合格的網址時為空字串。 */
    private static function notifyUrl(Config $config): string
    {
        $base = $config->notifyBase;
        if ($base === '' && class_exists('\\WHMCS\\Config\\Setting')) {
            try {
                $value = \WHMCS\Config\Setting::getValue('SystemURL');
                $base = is_string($value) ? trim($value) : '';
            } catch (\Throwable) {
                $base = '';
            }
        }

        return $base === '' ? '' : (string) Checkout::notifyUrl($base, self::NOTIFY_PATH);
    }

    /** 目前登入的客戶編號；未登入時為 0。 */
    private static function clientId(): int
    {
        if (class_exists('\\WHMCS\\Authentication\\CurrentUser')) {
            try {
                $client = (new \WHMCS\Authentication\CurrentUser())->client();
                if (is_object($client) && is_numeric($client->id ?? null)) {
                    return (int) $client->id;
                }
            } catch (\Throwable) {
                // 改以登入階段判斷
            }
        }

        return is_numeric($_SESSION['uid'] ?? null) ? (int) $_SESSION['uid'] : 0;
    }

    /**
     * @param array<string, mixed> $record
     *
     * @return array{invoiceId: int, url: string, number: string, date: string, amount: string, buyer: string, status: string, void: bool}
     */
    private static function clientRow(array $record, string $locale): array
    {
        $buyer = (string) $record['buyer'];
        $kind = Buyer::kindOf($buyer);
        $detail = $kind === Buyer::COMPANY || $kind === Buyer::DONATION
            ? trim((string) preg_replace('/[^0-9]/', '', (string) strstr($buyer . ' ', ' ')))
            : '';

        return [
            'invoiceId' => (int) $record['invoiceId'],
            'url' => 'viewinvoice.php?id=' . (int) $record['invoiceId'],
            'number' => (string) $record['invoiceNo'],
            'date' => (string) $record['invoiceDate'],
            'amount' => 'NT$ ' . number_format((int) $record['amount']),
            'buyer' => trim(Lang::get($locale, 'invoice_buyer_' . $kind) . ' ' . $detail),
            'status' => Lang::get($locale, $record['status'] === Store::VOID ? 'invoice_status_void' : 'invoice_status_issued'),
            'void' => $record['status'] === Store::VOID,
        ];
    }

    private static function date(int $timestamp, string $format): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))->setTimezone(new \DateTimeZone('Asia/Taipei'))->format($format);
    }

    private static function log(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('ECPay 電子發票：' . $message);
        }
    }
}
