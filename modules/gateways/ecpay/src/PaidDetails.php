<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 付款通知與查詢訂單額外帶回的付款明細（NeedExtraPaidInfo=Y）。
 *
 * 僅保留退款判斷與後台顯示所需的欄位，格式不符或值為 0 的欄位不保留。
 *
 * @see https://developers.ecpay.com.tw/5675/
 */
final class PaidDetails
{
    /** 欄位名稱 => 格式 */
    private const RULES = [
        // 信用卡
        'gwsr' => '/\A[1-9][0-9]{0,11}\z/',
        'amount' => '/\A[1-9][0-9]{0,8}\z/',
        'auth_code' => '/\A[0-9A-Za-z]{1,6}\z/',
        'card4no' => '/\A[0-9]{4}\z/',
        'stage' => '/\A[1-9][0-9]?\z/',
        'red_dan' => '/\A[1-9][0-9]{0,8}\z/',
        'red_de_amt' => '/\A[1-9][0-9]{0,8}\z/',
        // ATM、WebATM：付款人的銀行代碼與帳號末碼
        'ATMAccBank' => '/\A[0-9]{3}\z/',
        'ATMAccNo' => '/\A[0-9]{1,16}\z/',
        'WebATMAccBank' => '/\A[0-9]{3}\z/',
        'WebATMAccNo' => '/\A[0-9]{1,16}\z/',
        // 超商、TWQR
        'PayFrom' => '/\A[A-Za-z]{1,10}\z/',
        'TWQRTradeNo' => '/\A[0-9A-Za-z]{1,64}\z/',
    ];

    /**
     * @param array<string, string> $fields 已通過檢查碼驗證的通知或查詢結果
     *
     * @return array<string, string>
     */
    public static function fromFields(array $fields): array
    {
        $details = [];
        foreach (self::RULES as $name => $pattern) {
            $value = $fields[$name] ?? '';
            if (is_string($value) && preg_match($pattern, $value) === 1) {
                $details[$name] = $value;
            }
        }

        return $details;
    }

    /**
     * 綠界回報的付款時間（PaymentDate，臺灣時間）；格式不符時回傳 null。
     *
     * @param array<string, string> $fields 已通過檢查碼驗證的通知或查詢結果
     */
    public static function paidAt(array $fields): ?int
    {
        $value = $fields['PaymentDate'] ?? '';
        if (!is_string($value) || preg_match('#\A\d{4}/\d{2}/\d{2} \d{2}:\d{2}:\d{2}\z#', $value) !== 1) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat('!Y/m/d H:i:s', $value, new \DateTimeZone('Asia/Taipei'));

        return $date === false || $date->format('Y/m/d H:i:s') !== $value ? null : $date->getTimestamp();
    }

    /**
     * @return array<string, string>
     */
    public static function decode(?string $json): array
    {
        $data = $json === null || $json === '' ? null : json_decode($json, true);

        return is_array($data) ? self::fromFields(array_filter($data, 'is_string')) : [];
    }

    /**
     * 此交易僅能全額退刷的原因；可部分退刷時回傳 null。
     *
     * @see https://developers.ecpay.com.tw/2885/
     *
     * @param array<string, string> $details
     */
    public static function fullRefundReason(array $details): ?string
    {
        if (isset($details['stage'])) {
            return '此交易為分期交易（' . $details['stage'] . ' 期），僅能全額退款';
        }
        if (isset($details['red_dan']) || isset($details['red_de_amt'])) {
            return '此交易使用紅利折抵，僅能全額退款';
        }

        return null;
    }

    /**
     * 後台交易資訊顯示的說明文字。
     *
     * @param array<string, string> $details
     *
     * @return list<string>
     */
    public static function describe(array $details): array
    {
        $notes = [];

        if (isset($details['card4no'])) {
            $notes[] = AdminText::t('卡號末四碼 %s', $details['card4no']);
        }
        if (isset($details['auth_code'])) {
            $notes[] = AdminText::t('授權碼 %s', $details['auth_code']);
        }
        if (isset($details['gwsr'])) {
            $notes[] = AdminText::t('授權單號 %s', $details['gwsr']);
        }
        if (isset($details['stage'])) {
            $notes[] = AdminText::t('分期 %s 期', $details['stage']);
        }
        if (isset($details['red_de_amt'])) {
            $notes[] = AdminText::t('紅利折抵 NT$ %s', $details['red_de_amt']);
        } elseif (isset($details['red_dan'])) {
            $notes[] = AdminText::t('紅利扣點 %s', $details['red_dan']);
        }

        foreach (['ATM' => 'ATMAcc', 'WebATM' => 'WebATMAcc'] as $label => $prefix) {
            if (isset($details[$prefix . 'Bank']) || isset($details[$prefix . 'No'])) {
                $notes[] = AdminText::t('付款帳戶 %s', trim(AdminText::t(
                    '%s 末碼 %s',
                    $details[$prefix . 'Bank'] ?? '',
                    $details[$prefix . 'No'] ?? AdminText::t('－')
                )));
            }
        }

        if (isset($details['PayFrom'])) {
            $store = strtolower($details['PayFrom']);
            $notes[] = AdminText::t('繳費超商 %s', self::storeName($store) ?? $details['PayFrom']);
        }
        if (isset($details['TWQRTradeNo'])) {
            $notes[] = AdminText::t('TWQR 交易編號 %s', $details['TWQRTradeNo']);
        }

        return $notes;
    }

    private static function storeName(string $store): ?string
    {
        return match ($store) {
            'family' => AdminText::t('全家'),
            'hilife' => AdminText::t('萊爾富'),
            'okmart' => AdminText::t('OK 超商'),
            'ibon' => AdminText::t('7-ELEVEN'),
            default => null,
        };
    }
}
