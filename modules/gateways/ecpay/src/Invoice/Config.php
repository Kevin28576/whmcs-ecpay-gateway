<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use PDO;
use WhmcsEcpay\AdminText;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 電子發票 addon 模組的設定。
 *
 * 測試模式使用綠界公開的電子發票測試特店，不使用所填的特店編號與金鑰。
 * dropdown 的設定值為選項文字，繁體中文與英文的文字皆可辨識，依選項於清單中的位置判讀。
 *
 * @see https://developers.ecpay.com.tw/7849/
 */
final class Config
{
    public const MODULE = 'ecpay_invoice';

    public const PRODUCTION_HOST = 'https://einvoice.ecpay.com.tw';
    public const STAGE_HOST = 'https://einvoice-stage.ecpay.com.tw';

    public const TEST_MERCHANT_ID = '2000132';
    public const TEST_HASH_KEY = 'ejCk326UnaZWKisg';
    public const TEST_HASH_IV = 'q9jcZX8Ib9LM8wYk';

    /** 課稅類別：應稅、零稅率、免稅、混合稅率。 */
    public const TAX_TAXABLE = '1';
    public const TAX_ZERO = '2';
    public const TAX_FREE = '3';
    public const TAX_MIXED = '9';
    /** 依 WHMCS 帳單的稅額逐張判定。 */
    public const TAX_AUTO = 'auto';

    public const TAX_OPTIONS = '應稅,零稅率,免稅,依 WHMCS 稅額判定';
    public const UNTAXED_OPTIONS = '零稅率,免稅';
    public const CLEARANCE_OPTIONS = '非經海關出口,經海關出口';

    /** 零稅率原因，對應營業稅法第 7 條第 1 至 9 款。 */
    public const ZERO_TAX_REASONS = [
        '71' => '外銷貨物',
        '72' => '與外銷有關之勞務或在國內提供而在國外使用之勞務',
        '73' => '免稅商店銷售與過境或出境旅客之貨物',
        '74' => '銷售與保稅區營業人供營運之貨物或勞務',
        '75' => '國際間之運輸',
        '76' => '國際運輸用之船舶、航空器及遠洋漁船',
        '77' => '銷售與國際運輸用之船舶、航空器及遠洋漁船所使用之貨物或修繕勞務',
        '78' => '保稅區營業人銷售與課稅區營業人未輸往課稅區而直接出口之貨物',
        '79' => '保稅區營業人銷售與課稅區營業人存入自由港區事業或保稅倉庫、物流中心以供外銷之貨物',
    ];
    public const ZERO_TAX_REASON_UNSET = '未指定（依綠界廠商管理後台的設定）';
    public const ITEM_OPTIONS = '逐項列出帳單項目,合併為單一品項';

    public const DEFAULT_ITEM_NAME = '服務費';
    public const DEFAULT_ITEM_UNIT = '式';
    public const DEFAULT_PREFIX = 'WH';

    /** 客戶中心的開立方式表單顯示的頁面。 */
    public const PLACE_OPTIONS = '電子發票頁,帳戶資料頁';
    public const PLACE_INVOICES = 'invoices';
    public const PLACE_DETAILS = 'details';

    public const VERIFY_OPTIONS = '不驗證,不存在時改存綠界載具,不存在時列為開立失敗';
    public const VERIFY_FALLBACK = 'fallback';
    public const VERIFY_REJECT = 'reject';

    public const MAX_DELAY_DAYS = 30;

    public const REFUND_OPTIONS = '不自動處理,可作廢時作廢，其餘開立折讓,一律開立折讓';
    public const REFUND_VOID = 'void';
    public const REFUND_ALLOWANCE = 'allowance';
    public const REFUND_ALLOWANCE_OPTIONS = '紙本折讓,線上折讓';

    /** 「捐贈機構」設定中機構名稱的長度上限。 */
    private const DONEE_NAME_MAX = 60;

    /**
     * @param list<array{code: string, name: string}> $donees 供客戶選擇的捐贈機構
     */
    private function __construct(
        public readonly string $merchantId,
        public readonly string $hashKey,
        public readonly string $hashIv,
        public readonly bool $testMode,
        public readonly bool $autoIssue,
        public readonly string $taxMode,
        public readonly string $untaxedType,
        public readonly bool $mixedTax,
        public readonly string $zeroTaxReason,
        public readonly string $clearanceMark,
        public readonly bool $listItems,
        public readonly string $itemName,
        public readonly string $itemUnit,
        public readonly string $productServiceId,
        public readonly string $taxIdField,
        public readonly string $barcodeField,
        public readonly string $loveCodeField,
        public readonly string $citizenField,
        public readonly bool $clientChoice,
        public readonly string $choicePlace,
        public readonly string $refundAction,
        public readonly bool $refundOnline,
        public readonly bool $noteOnInvoice,
        public readonly bool $notifyFailure,
        public readonly string $prefix,
        public readonly int $delayDays,
        public readonly string $verifyMode,
        public readonly int $trackThreshold,
        public readonly bool $clientArea,
        public readonly string $notifyBase,
        public readonly bool $notifyRefund = false,
        public readonly bool $notifyTracks = false,
        public readonly string $operatorRoles = '',
        public readonly array $donees = [],
    ) {
    }

    /**
     * @param array<mixed> $values addon 模組的設定值
     */
    public static function fromArray(array $values): self
    {
        $testMode = self::flag($values['TestMode'] ?? null);

        $itemName = Payload::text(self::string($values['ItemName'] ?? null), Payload::ITEM_NAME_MAX);
        $itemUnit = Payload::text(self::string($values['ItemUnit'] ?? null), Payload::ITEM_UNIT_MAX);
        $service = self::string($values['ProductServiceID'] ?? null);
        $prefix = strtoupper((string) preg_replace('/[^0-9A-Za-z]/', '', self::string($values['Prefix'] ?? null)));

        return new self(
            merchantId: $testMode ? self::TEST_MERCHANT_ID : self::string($values['MerchantID'] ?? null),
            hashKey: $testMode ? self::TEST_HASH_KEY : self::string($values['HashKey'] ?? null),
            hashIv: $testMode ? self::TEST_HASH_IV : self::string($values['HashIV'] ?? null),
            testMode: $testMode,
            autoIssue: self::flag($values['AutoIssue'] ?? null),
            taxMode: match (self::option(self::TAX_OPTIONS, $values['TaxType'] ?? null)) {
                1 => self::TAX_ZERO,
                2 => self::TAX_FREE,
                3 => self::TAX_AUTO,
                default => self::TAX_TAXABLE,
            },
            untaxedType: self::option(self::UNTAXED_OPTIONS, $values['UntaxedType'] ?? null) === 1 ? self::TAX_FREE : self::TAX_ZERO,
            mixedTax: self::flag($values['MixedTax'] ?? null),
            zeroTaxReason: self::zeroTaxCode($values['ZeroTaxReason'] ?? null),
            clearanceMark: self::option(self::CLEARANCE_OPTIONS, $values['ClearanceMark'] ?? null) === 1 ? '2' : '1',
            listItems: self::option(self::ITEM_OPTIONS, $values['ItemMode'] ?? null) !== 1,
            itemName: $itemName === '' ? self::DEFAULT_ITEM_NAME : $itemName,
            itemUnit: $itemUnit === '' ? self::DEFAULT_ITEM_UNIT : $itemUnit,
            productServiceId: preg_match('/\A[0-9A-Za-z]{1,10}\z/', $service) === 1 ? $service : '',
            taxIdField: self::string($values['TaxIdField'] ?? null),
            barcodeField: self::string($values['BarcodeField'] ?? null),
            loveCodeField: self::string($values['LoveCodeField'] ?? null),
            citizenField: self::string($values['CitizenField'] ?? null),
            clientChoice: self::flag($values['ClientChoice'] ?? null),
            choicePlace: self::option(self::PLACE_OPTIONS, $values['ChoicePlace'] ?? null) === 1
                ? self::PLACE_DETAILS
                : self::PLACE_INVOICES,
            refundAction: match (self::option(self::REFUND_OPTIONS, $values['RefundAction'] ?? null)) {
                1 => self::REFUND_VOID,
                2 => self::REFUND_ALLOWANCE,
                default => '',
            },
            refundOnline: self::option(self::REFUND_ALLOWANCE_OPTIONS, $values['RefundAllowance'] ?? null) === 1,
            noteOnInvoice: self::flag($values['InvoiceNote'] ?? null),
            notifyFailure: self::flag($values['NotifyFailure'] ?? null),
            prefix: $prefix === '' ? self::DEFAULT_PREFIX : substr($prefix, 0, 6),
            delayDays: min(self::MAX_DELAY_DAYS, self::integer($values['IssueDelayDays'] ?? null)),
            verifyMode: match (self::option(self::VERIFY_OPTIONS, $values['VerifyCarrier'] ?? null)) {
                1 => self::VERIFY_FALLBACK,
                2 => self::VERIFY_REJECT,
                default => '',
            },
            trackThreshold: self::integer($values['TrackAlert'] ?? null),
            clientArea: self::flag($values['ClientArea'] ?? null),
            notifyBase: self::string($values['NotifyUrl'] ?? null),
            notifyRefund: self::flag($values['NotifyRefund'] ?? null),
            notifyTracks: self::flag($values['NotifyTracks'] ?? null),
            operatorRoles: self::string($values[\WhmcsEcpay\Operators::SETTING] ?? null),
            donees: self::donees($values['Donees'] ?? null),
        );
    }

    /** 「零稅率原因」設定的選項。 */
    public static function zeroTaxOptions(): string
    {
        $options = [self::ZERO_TAX_REASON_UNSET];
        foreach (self::ZERO_TAX_REASONS as $code => $text) {
            $options[] = $code . ' ' . $text;
        }

        return implode(',', $options);
    }

    /**
     * 由 WHMCS 儲存的 addon 模組設定建立。模組未啟用時為未設定的狀態。
     */
    public static function fromWhmcs(PDO $pdo): self
    {
        return self::fromArray(self::values($pdo));
    }

    /**
     * WHMCS 儲存的 addon 模組設定值。模組未啟用或無法讀取時為空陣列。
     *
     * @return array<string, string>
     */
    public static function values(PDO $pdo): array
    {
        return self::read($pdo) ?? [];
    }

    /**
     * WHMCS 儲存的 addon 模組設定值。模組未啟用時為空陣列，無法讀取時為 null。
     *
     * @return array<string, string>|null
     */
    public static function read(PDO $pdo): ?array
    {
        try {
            $statement = $pdo->prepare('SELECT setting, value FROM tbladdonmodules WHERE module = ?');
            if ($statement === false || !$statement->execute([self::MODULE])) {
                return null;
            }

            $values = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $values[(string) $row['setting']] = (string) $row['value'];
            }

            return $values;
        } catch (\Throwable) {
            return null;
        }
    }

    public function isConfigured(): bool
    {
        return preg_match('/\A[0-9]{1,10}\z/', $this->merchantId) === 1
            && strlen($this->hashKey) === 16
            && strlen($this->hashIv) === 16;
    }

    public function host(): string
    {
        return $this->testMode ? self::STAGE_HOST : self::PRODUCTION_HOST;
    }

    /** 兩份設定是否指向同一個特店與金鑰。 */
    public function sameCredentials(self $other): bool
    {
        return $this->merchantId === $other->merchantId
            && hash_equals($this->hashKey, $other->hashKey)
            && hash_equals($this->hashIv, $other->hashIv);
    }

    /** 零稅率原因設定值所對應的選項（原文）。依設定值開頭的代碼判定，與選項文字是否相符無關。 */
    public static function zeroTaxOption(mixed $value): string
    {
        $code = (int) self::zeroTaxCode($value);

        return isset(self::ZERO_TAX_REASONS[$code]) ? $code . ' ' . self::ZERO_TAX_REASONS[$code] : self::ZERO_TAX_REASON_UNSET;
    }

    /** 零稅率原因設定值開頭的代碼（71 至 79）；不以代碼開頭時為空字串，即未指定。 */
    public static function zeroTaxCode(mixed $value): string
    {
        return preg_match('/\A(7[1-9])/', self::string($value), $match) === 1 ? $match[1] : '';
    }

    /**
     * 「捐贈機構」設定的內容：一行一家，格式為「捐贈碼|名稱」。格式不符的行與重複的捐贈碼不採用。
     *
     * @return list<array{code: string, name: string}>
     */
    private static function donees(mixed $value): array
    {
        $donees = [];
        $codes = [];
        foreach (preg_split('/\r\n|\r|\n/', self::string($value)) ?: [] as $line) {
            [$code, $name] = array_map('trim', explode('|', $line, 2) + [1 => '']);
            $name = Payload::text($name, self::DONEE_NAME_MAX);
            if ($name === '' || !Buyer::validLoveCode($code) || in_array($code, $codes, true)) {
                continue;
            }
            $codes[] = $code;
            $donees[] = ['code' => $code, 'name' => $name];
        }

        return $donees;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }

    /** 設定值於選項清單中的位置，由 0 起算；不在清單內時為 0，即第一個選項。 */
    private static function option(string $options, mixed $value): int
    {
        return AdminText::optionIndex($options, self::string($value)) ?? 0;
    }

    /** 非負整數；格式不符時為 0。 */
    private static function integer(mixed $value): int
    {
        $text = self::string($value);

        return ctype_digit($text) && strlen($text) <= 7 ? (int) $text : 0;
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || in_array(is_scalar($value) ? strtolower(trim((string) $value)) : '', ['on', 'yes', '1', 'true'], true);
    }
}
