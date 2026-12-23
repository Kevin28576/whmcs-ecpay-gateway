<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 開立發票與折讓的請求內容。金額為含稅的新臺幣；發票的金額、課稅類別與品項由 Draft 決定。
 *
 * @see https://developers.ecpay.com.tw/7896/
 * @see https://developers.ecpay.com.tw/7901/
 */
final class Payload
{
    public const ITEM_NAME_MAX = 100;
    public const ITEM_UNIT_MAX = 6;
    public const MAX_ITEMS = 999;

    /** 發票金額：帳單總額四捨五入至整數。 */
    public static function amount(string $total): int
    {
        return is_numeric($total) ? (int) round((float) $total) : 0;
    }

    /**
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    public static function issue(
        Config $config,
        Buyer $buyer,
        string $relateNumber,
        Draft $draft,
        int $invoiceId,
        int $clientId,
    ): array {
        $taxType = $draft->taxType();
        // 零稅率與混合稅率須帶通關方式。
        $export = $taxType === Config::TAX_ZERO || $taxType === Config::TAX_MIXED;

        $data = ['RelateNumber' => $relateNumber, 'CustomerID' => (string) $clientId]
            + $buyer->fields()
            + [
                'ClearanceMark' => $export ? $config->clearanceMark : '',
                'TaxType' => $taxType,
                'SalesAmount' => $draft->amount,
                'InvoiceRemark' => '帳單編號 ' . $invoiceId,
                'Items' => $draft->items,
                'InvType' => '07',
                'vat' => '1',
            ];

        // 零稅率原因僅用於含零稅率品項的發票，其餘發票帶入時綠界不予開立。
        // 未指定時由綠界廠商管理後台的設定決定。
        if ($draft->hasZeroRate() && $config->zeroTaxReason !== '') {
            $data['ZeroTaxRateReason'] = $config->zeroTaxReason;
        }
        if ($taxType === Config::TAX_FREE) {
            $data['SpecialTaxType'] = 8;
        }
        if ($config->productServiceId !== '') {
            $data['ProductServiceID'] = $config->productServiceId;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    public static function allowance(
        Config $config,
        string $invoiceNo,
        string $invoiceDate,
        int $amount,
        string $reason,
        string $itemName,
        string $notifyMail,
        string $taxType,
    ): array {
        return [
            'InvoiceNo' => $invoiceNo,
            'InvoiceDate' => $invoiceDate,
            'AllowanceNotify' => $notifyMail === '' ? 'N' : 'E',
            'CustomerName' => '',
            'NotifyMail' => $notifyMail,
            'NotifyPhone' => '',
            'AllowanceAmount' => $amount,
            'Reason' => $reason,
            'Items' => [self::item($config, 1, $itemName, $amount * 100, $taxType, false)],
        ];
    }

    /**
     * 線上開立折讓的請求內容。
     *
     * @return array<string, mixed>
     *
     * @see https://developers.ecpay.com.tw/15391/
     */
    public static function onlineAllowance(
        Config $config,
        string $invoiceNo,
        string $invoiceDate,
        int $amount,
        string $reason,
        string $itemName,
        string $notifyMail,
        string $returnUrl,
        string $taxType,
    ): array {
        return [
            'InvoiceNo' => $invoiceNo,
            'InvoiceDate' => $invoiceDate,
            'AllowanceNotify' => 'E',
            'CustomerName' => '',
            'NotifyMail' => $notifyMail,
            'AllowanceAmount' => $amount,
            'Reason' => $reason,
            'Items' => [self::item($config, 1, $itemName, $amount * 100, $taxType, false)],
            'ReturnURL' => $returnUrl,
        ];
    }

    /**
     * 移除控制字元、合併空白並限制長度。
     */
    public static function text(string $value, int $max): string
    {
        if (!mb_check_encoding($value, 'UTF-8')) {
            $value = mb_convert_encoding($value, 'UTF-8', 'UTF-8');
        }
        $value = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', $value);
        $value = trim((string) preg_replace('/\s+/u', ' ', $value) ?: $value);

        return mb_substr($value, 0, $max, 'UTF-8');
    }

    /**
     * @param int    $cents   含稅金額，以分為單位
     * @param string $taxType 品項的課稅別：1 應稅、2 零稅率、3 免稅
     *
     * @return array<string, mixed>
     */
    public static function item(Config $config, int $sequence, string $name, int $cents, string $taxType, bool $remark = true): array
    {
        $value = $cents % 100 === 0 ? intdiv($cents, 100) : round($cents / 100, 2);

        $item = [
            'ItemSeq' => $sequence,
            'ItemName' => $name,
            'ItemCount' => 1,
            'ItemWord' => $config->itemUnit,
            'ItemPrice' => $value,
            'ItemTaxType' => $taxType,
            'ItemAmount' => $value,
        ];
        if ($remark) {
            $item['ItemRemark'] = '';
        }

        return $item;
    }
}
