<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 模組支援的付款方式。
 *
 * @see https://developers.ecpay.com.tw/2862/
 * @see https://developers.ecpay.com.tw/5679/
 * @see https://developers.ecpay.com.tw/53379/
 */
enum PaymentMethod: string
{
    case Credit = 'credit';
    case Atm = 'atm';
    case Cvs = 'cvs';
    case Barcode = 'barcode';
    case WebAtm = 'webatm';
    case Installment = 'installment';
    case ApplePay = 'applepay';
    case Twqr = 'twqr';
    case Bnpl = 'bnpl';
    case WeiXin = 'weixin';
    case DigitalPayment = 'digitalpayment';
    case Gwpay = 'gwpay';
    case All = 'all';

    /** WHMCS 模組名稱，同時是檔名。 */
    public function module(): string
    {
        return 'ecpay_' . $this->value;
    }

    public static function fromModule(string $module): self
    {
        foreach (self::cases() as $case) {
            if ($case->module() === $module) {
                return $case;
            }
        }

        throw new \InvalidArgumentException('Unknown gateway module: ' . $module);
    }

    /**
     * 建立訂單時的 ChoosePayment。
     * 綠界PAY 可於後台改為 ALL，實際送出的值見 Settings::$choosePayment。
     * ALL 由客戶於綠界付款頁選擇付款方式。
     */
    public function choosePayment(): string
    {
        return match ($this) {
            self::Credit, self::Installment, self::Gwpay => 'Credit',
            self::Atm => 'ATM',
            self::Cvs => 'CVS',
            self::Barcode => 'BARCODE',
            self::WebAtm => 'WebATM',
            self::ApplePay => 'ApplePay',
            self::Twqr => 'TWQR',
            self::Bnpl => 'BNPL',
            self::WeiXin => 'WeiXin',
            self::DigitalPayment => 'DigitalPayment',
            self::All => 'ALL',
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Credit => '信用卡',
            self::Atm => 'ATM 虛擬帳號',
            self::Cvs => '超商代碼',
            self::Barcode => '超商條碼',
            self::WebAtm => 'WebATM',
            self::Installment => '信用卡分期',
            self::ApplePay => 'Apple Pay',
            self::Twqr => 'TWQR 行動支付',
            self::Bnpl => 'BNPL 無卡分期',
            self::WeiXin => '微信支付',
            self::DigitalPayment => '電子支付（街口支付、一卡通）',
            self::Gwpay => '綠界PAY',
            self::All => '全部付款方式',
        };
    }

    /** 後台畫面顯示的名稱，依後台語言而定。 */
    public function adminLabel(): string
    {
        return match ($this) {
            self::Credit => AdminText::t('信用卡'),
            self::Atm => AdminText::t('ATM 虛擬帳號'),
            self::Cvs => AdminText::t('超商代碼'),
            self::Barcode => AdminText::t('超商條碼'),
            self::WebAtm => 'WebATM',
            self::Installment => AdminText::t('信用卡分期'),
            self::ApplePay => 'Apple Pay',
            self::Twqr => AdminText::t('TWQR 行動支付'),
            self::Bnpl => AdminText::t('BNPL 無卡分期'),
            self::WeiXin => AdminText::t('微信支付'),
            self::DigitalPayment => AdminText::t('電子支付（街口支付、一卡通）'),
            self::Gwpay => AdminText::t('綠界PAY'),
            self::All => AdminText::t('全部付款方式'),
        };
    }

    /** 是否為先取號、後繳費的付款方式。 */
    public function hasPaymentInfo(): bool
    {
        return $this === self::Atm || $this === self::Cvs || $this === self::Barcode;
    }

    /**
     * 付款前綠界是否會先通知 PaymentInfoURL（取號結果或無卡分期申請結果）。
     * 全部付款方式由客戶於綠界選擇，可能收到任一種通知。
     */
    public function hasInfoNotification(): bool
    {
        return $this->hasPaymentInfo() || $this === self::Bnpl || $this === self::All;
    }

    /**
     * PaymentInfoURL 通知對應的付款方式。
     * 全部付款方式依通知的 PaymentType 判斷，無對應者回傳 null。
     *
     * @see https://developers.ecpay.com.tw/5686/
     */
    public function infoKind(string $paymentType = ''): ?self
    {
        if ($this !== self::All) {
            return $this->hasInfoNotification() ? $this : null;
        }

        return match (true) {
            str_starts_with($paymentType, 'ATM_') => self::Atm,
            str_starts_with($paymentType, 'CVS_') => self::Cvs,
            str_starts_with($paymentType, 'BARCODE_') => self::Barcode,
            str_starts_with($paymentType, 'BNPL_') => self::Bnpl,
            default => null,
        };
    }

    /**
     * PaymentInfoURL 通知中代表成功的 RtnCode。
     *
     * @see https://developers.ecpay.com.tw/2881/ 取號
     * @see https://developers.ecpay.com.tw/37517/ 無卡分期申請（2 為申請中）
     */
    public function infoSuccessCode(): ?string
    {
        return match ($this) {
            self::Atm, self::Bnpl => '2',
            self::Cvs, self::Barcode => '10100073',
            default => null,
        };
    }

    /**
     * 綠界文件載明的金額範圍；未載明者為 null。
     *
     * @see https://developers.ecpay.com.tw/36991/ TWQR：6～49,999
     * @see https://developers.ecpay.com.tw/36659/ 無卡分期：50～500,000（裕富 1,000 以上）
     * @see https://developers.ecpay.com.tw/56448/ 微信支付：6～500,000
     *
     * @return array{0: ?int, 1: ?int} 最低、最高
     */
    public function amountLimits(): array
    {
        return match ($this) {
            self::Twqr => [6, 49999],
            self::Bnpl => [50, 500000],
            self::WeiXin => [6, 500000],
            default => [null, null],
        };
    }

    /**
     * 客戶是否可能在綠界選擇延後繳費的付款方式（ATM、超商）。
     * 綠界PAY 設為 ALL 時由客戶在 App 內選擇。
     */
    public function mayPayLater(): bool
    {
        return $this->hasInfoNotification() || $this === self::Gwpay;
    }

    /**
     * 產生付款表單後是否可能立即完成付款。
     * 僅提供取號或需審核的付款方式為 false。
     */
    public function mayPayInstantly(): bool
    {
        return $this === self::All || !$this->hasInfoNotification();
    }

    /**
     * 是否支援後台退款。僅限使用信用卡請退款 API 的付款方式；
     * 綠界PAY 與全部付款方式的交易另須確認實際以信用卡付款。
     */
    public function supportsRefund(): bool
    {
        return $this === self::Credit || $this === self::Installment || $this === self::Gwpay || $this === self::All;
    }

    /**
     * 分期交易僅能全額退刷。
     *
     * @see https://developers.ecpay.com.tw/2885/
     */
    public function refundMustBeFull(): bool
    {
        return $this === self::Installment;
    }
}
