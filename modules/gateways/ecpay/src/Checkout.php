<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 產生送往綠界的建立訂單表單。
 *
 * @see https://developers.ecpay.com.tw/2862/
 * @see https://developers.ecpay.com.tw/2864/
 */
final class Checkout
{
    public const TRADE_NO_MAX = 20;
    private const TIMESTAMP_DIGITS = 10;
    private const URL_MAX = 200;
    private const ITEM_NAME_MAX = 200;

    /**
     * 交易編號＝前綴＋10 位時間戳＋帳單編號，僅限英數字、最長 20 字。
     * 帳單編號過長時縮短前綴，仍放不下則回傳 null。
     */
    public static function tradeNo(string $prefix, int $invoiceId, int $now): ?string
    {
        if ($invoiceId < 1 || $now < 1) {
            return null;
        }

        $timestamp = str_pad((string) $now, self::TIMESTAMP_DIGITS, '0', STR_PAD_LEFT);
        $room = self::TRADE_NO_MAX - strlen($timestamp) - strlen((string) $invoiceId);
        if (strlen($timestamp) !== self::TIMESTAMP_DIGITS || $room < 0) {
            return null;
        }

        $prefix = substr((string) preg_replace('/[^0-9A-Za-z]/', '', $prefix), 0, $room);

        return $prefix . $timestamp . $invoiceId;
    }

    /**
     * 將 WHMCS 的金額字串（xxx.xx）轉為綠界要求的整數。
     *
     * @return array{amount: int, rounded: bool}|null 金額無效，或含小數但設定為不收時回傳 null
     */
    public static function amount(string $amount, string $decimalMode): ?array
    {
        if (preg_match('/\A(\d{1,9})(?:\.(\d{1,4}))?\z/', trim($amount), $m) !== 1) {
            return null;
        }

        $whole = (int) $m[1];
        $hasFraction = isset($m[2]) && trim($m[2], '0') !== '';

        if ($hasFraction) {
            if ($decimalMode === Settings::DECIMAL_BLOCK) {
                return null;
            }
            $whole++;
        }

        return $whole > 0 ? ['amount' => $whole, 'rounded' => $hasFraction] : null;
    }

    /**
     * 僅保留文字、數字、空白與少數標點。
     *
     * 綠界不接受特殊符號與 HTML，「#」為 ItemName 的品項分隔符號；
     * 超過長度遭截斷會造成檢查碼錯誤，送出前先行整理。
     */
    public static function cleanText(string $text, int $maxLength): string
    {
        $text = (string) preg_replace('/[^\p{L}\p{N} _.\-]+/u', ' ', $text);
        $text = trim((string) preg_replace('/\s+/u', ' ', $text));

        return trim(mb_substr($text, 0, $maxLength, 'UTF-8'));
    }

    /**
     * 通知網址僅接受 http(s)、不指定連接埠、純 ASCII、200 字以內。
     */
    public static function notifyUrl(string $baseUrl, string $path): ?string
    {
        $url = rtrim(trim($baseUrl), '/') . $path;

        if (strlen($url) > self::URL_MAX) {
            return null;
        }
        if (preg_match('#\Ahttps?://[A-Za-z0-9](?:[A-Za-z0-9.\-]*[A-Za-z0-9])?(?:/[A-Za-z0-9._~/\-]*)?\z#', $url) !== 1) {
            return null;
        }

        return $url;
    }

    /**
     * @param array{systemUrl: string, returnUrl: string, company: string, language: ?string, now: int, clientId?: int, base?: string} $context
     *
     * @return array<string, string>
     *
     * @throws NoticeException 設定無法組出合法訂單時
     */
    public static function fields(Settings $settings, int $invoiceId, int $amount, array $context): array
    {
        $method = $settings->method;
        $module = $method->module();

        $tradeNo = self::tradeNo($settings->invoicePrefix, $invoiceId, $context['now']);
        if ($tradeNo === null) {
            throw new NoticeException('unavailable');
        }

        $base = $settings->notifyBaseUrl !== '' ? $settings->notifyBaseUrl : $context['systemUrl'];
        $returnUrl = self::notifyUrl($base, '/modules/gateways/callback/' . $module . '.php');
        if ($returnUrl === null) {
            throw new NoticeException('unavailable');
        }

        $itemName = self::cleanText(
            strtr($settings->itemNameFormat, [
                '{company}' => $context['company'],
                '{invoiceid}' => (string) $invoiceId,
            ]),
            self::ITEM_NAME_MAX
        );
        if ($itemName === '') {
            $itemName = 'Invoice ' . $invoiceId;
        }

        // MerchantTradeDate 使用臺灣時間（UTC+8），不受主機時區影響。
        $tradeDate = (new \DateTimeImmutable('@' . $context['now']))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i:s');

        $fields = [
            'MerchantID' => $settings->merchantId,
            'MerchantTradeNo' => $tradeNo,
            'MerchantTradeDate' => $tradeDate,
            'PaymentType' => 'aio',
            'TotalAmount' => (string) $amount,
            'TradeDesc' => 'Invoice ' . $invoiceId,
            'ItemName' => $itemName,
            'ReturnURL' => $returnUrl,
            'ChoosePayment' => $settings->choosePayment,
            'EncryptType' => '1',
            // 通知與查詢訂單帶回付款明細：https://developers.ecpay.com.tw/5675/
            'NeedExtraPaidInfo' => 'Y',
            // 帳單編號與付款方式；通知會帶回這兩個欄位，並納入檢查碼。
            'CustomField1' => (string) $invoiceId,
            'CustomField2' => $module,
        ];
        // 外幣帳單換算收款時，本次支付的帳單幣別金額，入帳時使用。
        if (($context['base'] ?? '') !== '') {
            $fields['CustomField3'] = $context['base'];
        }

        $clientBackUrl = trim($context['returnUrl']);
        if ($clientBackUrl !== ''
            && strlen($clientBackUrl) <= self::URL_MAX
            && preg_match('#\Ahttps?://[\x21-\x7E]+\z#', $clientBackUrl) === 1
            && !preg_match('/[<>"\'`;|]/', $clientBackUrl)
        ) {
            $fields['ClientBackURL'] = $clientBackUrl;
        }

        if ($context['language'] !== null) {
            $fields['Language'] = $context['language'];
        }

        if ($method === PaymentMethod::Installment) {
            // 分期期數：https://developers.ecpay.com.tw/2870/
            $fields['CreditInstallment'] = $settings->installments;
        }

        if ($method === PaymentMethod::Credit) {
            // 銀聯卡、紅利折抵、記憶卡號：https://developers.ecpay.com.tw/2866/
            if ($settings->unionPay !== '') {
                $fields['UnionPay'] = $settings->unionPay;
            }

            // 銀聯卡不支援紅利折抵與記憶卡號。
            if ($settings->unionPay !== Settings::UNION_PAY_ONLY) {
                if ($settings->redeem) {
                    $fields['Redeem'] = 'Y';
                }

                $clientId = (int) ($context['clientId'] ?? 0);
                if ($settings->bindingCard && $clientId > 0) {
                    $fields['BindingCard'] = '1';
                    // 記憶卡號識別碼：特店編號＋會員編號。
                    $fields['MerchantMemberID'] = $settings->merchantId . $clientId;
                }
            }
        }

        if ($settings->subPayment !== '') {
            // 指定後綠界直接進入該付款方式，不顯示選擇頁。
            $fields['ChooseSubPayment'] = $settings->subPayment;
        }

        if ($settings->ignorePayment !== '') {
            // 於綠界付款頁隱藏的付款方式，以 # 分隔。
            $fields['IgnorePayment'] = $settings->ignorePayment;
        }

        if ($method === PaymentMethod::Gwpay) {
            // 付款裝置指定為綠界PAY App：https://developers.ecpay.com.tw/53379/
            $fields['DeviceSource'] = Settings::GWPAY_DEVICE;
        }

        if ($method->hasInfoNotification()) {
            $infoUrl = self::notifyUrl($base, '/modules/gateways/callback/' . $module . '_info.php');
            if ($infoUrl === null) {
                throw new NoticeException('unavailable');
            }
            $fields['PaymentInfoURL'] = $infoUrl;
        }

        if ($method->hasPaymentInfo()) {
            $expireField = $method === PaymentMethod::Atm ? 'ExpireDate' : 'StoreExpireDate';
            $fields[$expireField] = (string) $settings->expire;
        }

        $fields[CheckMacValue::FIELD] = CheckMacValue::generate($fields, $settings->hashKey, $settings->hashIv);

        return $fields;
    }

    /**
     * @param array<string, string> $fields
     */
    public static function formHtml(string $action, array $fields, string $buttonText): string
    {
        $html = '<form method="post" action="' . self::e($action) . '" accept-charset="UTF-8">';
        foreach ($fields as $name => $value) {
            $html .= '<input type="hidden" name="' . self::e((string) $name) . '" value="' . self::e($value) . '">';
        }
        $html .= '<input type="submit" class="btn btn-success" value="' . self::e($buttonText) . '">';
        $html .= '</form>';

        return $html;
    }

    public static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
