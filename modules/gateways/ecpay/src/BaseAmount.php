<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 外幣帳單換算為新臺幣收款時，該筆訂單所支付的帳單幣別金額。
 *
 * 建單時寫入訂單的 CustomField3，隨付款通知與查詢訂單的回應帶回並納入檢查碼；
 * 入帳時以此金額記入帳單，不受建單後匯率變動影響。
 */
final class BaseAmount
{
    private const FIELD = '/\A([1-9][0-9]{0,11})([A-Z][0-9A-Z]{1,5})\z/';

    private function __construct(
        public readonly string $currency,
        public readonly int $cents,
    ) {
    }

    /**
     * @param string $currency 帳單的幣別代碼
     * @param string $amount   帳單幣別的金額（xxx.xx）
     */
    public static function of(string $currency, string $amount): ?self
    {
        $currency = strtoupper(trim($currency));
        if (
            $currency === 'TWD'
            || preg_match('/\A[A-Z][0-9A-Z]{1,5}\z/', $currency) !== 1
            || preg_match('/\A([0-9]{1,10})(?:\.([0-9]{1,2})0*)?\z/', trim($amount), $m) !== 1
        ) {
            return null;
        }

        $cents = (int) $m[1] * 100 + (int) str_pad($m[2] ?? '', 2, '0');

        return $cents > 0 ? new self($currency, $cents) : null;
    }

    /** 由 CustomField3 或交易紀錄還原；內容為空或格式不符時回傳 null。 */
    public static function parse(string $field): ?self
    {
        if (preg_match(self::FIELD, $field, $m) !== 1 || $m[2] === 'TWD') {
            return null;
        }

        return new self($m[2], (int) $m[1]);
    }

    /** 寫入 CustomField3 與交易紀錄的內容，僅含數字與大寫英數字。 */
    public function field(): string
    {
        return $this->cents . $this->currency;
    }

    /** 帳單幣別的金額（xxx.xx）。 */
    public function amount(): string
    {
        return intdiv($this->cents, 100) . '.' . str_pad((string) ($this->cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /** 顯示用，例如 USD 100.00。 */
    public function label(): string
    {
        return $this->currency . ' ' . number_format($this->cents / 100, 2);
    }

    /**
     * 將新臺幣金額依此訂單的換算比例換算為帳單幣別（xxx.xx）。
     *
     * @param int $tradeAmount 訂單的新臺幣金額
     */
    public function fromTwd(string $twd, int $tradeAmount): string
    {
        if ($tradeAmount < 1 || !is_numeric($twd) || (float) $twd <= 0) {
            return '0';
        }

        return number_format((float) $twd * $this->cents / 100 / $tradeAmount, 2, '.', '');
    }

    /**
     * 將帳單幣別的金額依此訂單的換算比例換算為新臺幣，四捨五入至整數。
     *
     * @param int $tradeAmount 訂單的新臺幣金額
     */
    public function toTwd(int $cents, int $tradeAmount): int
    {
        return (int) round($cents * $tradeAmount / $this->cents);
    }
}
