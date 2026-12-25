<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * ATM 繳費銀行的名稱。
 *
 * 綠界的取號通知僅提供銀行代碼（BankCode）。收錄綠界 ATM 付款方式所列的銀行；
 * 代碼不在表內時僅顯示代碼。
 *
 * @see https://developers.ecpay.com.tw/44089/
 * @see https://developers.ecpay.com.tw/5679/
 */
final class Banks
{
    /** 銀行代碼 => [繁體中文, 簡體中文, 英文]。 */
    private const NAMES = [
        '004' => ['臺灣銀行', '台湾银行', 'Bank of Taiwan'],
        '005' => ['土地銀行', '土地银行', 'Land Bank of Taiwan'],
        '007' => ['第一銀行', '第一银行', 'First Commercial Bank'],
        '012' => ['台北富邦銀行', '台北富邦银行', 'Taipei Fubon Bank'],
        '013' => ['國泰世華銀行', '国泰世华银行', 'Cathay United Bank'],
        '118' => ['板信銀行', '板信银行', 'Bank of Panhsin'],
        '808' => ['玉山銀行', '玉山银行', 'E.SUN Bank'],
        '809' => ['凱基銀行', '凯基银行', 'KGI Bank'],
        '812' => ['台新銀行', '台新银行', 'Taishin Bank'],
        '822' => ['中國信託銀行', '中国信托银行', 'CTBC Bank'],
    ];

    /**
     * 銀行名稱。簡體中文與英文以外的語系使用繁體中文名稱；查無此代碼時為空字串。
     */
    public static function name(string $code, string $locale): string
    {
        $names = self::NAMES[$code] ?? null;
        if ($names === null) {
            return '';
        }

        return match ($locale) {
            'zh-cn' => $names[1],
            'en' => $names[2],
            default => $names[0],
        };
    }

    /**
     * 銀行代碼後接名稱，例如「004 臺灣銀行」；查無名稱時僅有代碼。
     */
    public static function label(string $code, string $locale): string
    {
        $name = self::name($code, $locale);

        return $name === '' ? $code : $code . ' ' . $name;
    }
}
