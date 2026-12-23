<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminText;
use WhmcsEcpay\CheckMacValue;
use WhmcsEcpay\FormBody;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 線上折讓的買方同意通知（ReturnURL）。
 *
 * 綠界於買方同意後以表單格式通知，檢查碼為 MD5。驗證通過後將該筆折讓更新為已開立。
 *
 * @see https://developers.ecpay.com.tw/15391/
 * @see https://developers.ecpay.com.tw/38242/
 */
final class AllowanceNotice
{
    public const ACK = '1|OK';

    /** 依通知補登折讓時填入的原因。 */
    public const REASON = '買方已同意的線上折讓（依通知補登）';

    public function __construct(
        private readonly Store $store,
        private readonly Config $config,
    ) {
    }

    /**
     * @return string 要回給綠界的內容
     */
    public function handle(string $rawBody, int $now): string
    {
        if (!$this->config->isConfigured()) {
            return '0|Not Configured';
        }

        $fields = FormBody::parse($rawBody);
        if ($fields === null) {
            return '0|Bad Request';
        }

        $given = $fields[CheckMacValue::FIELD] ?? '';
        if (
            preg_match('/\A[0-9A-Fa-f]{32}\z/', $given) !== 1
            || !hash_equals(CheckMacValue::generate($fields, $this->config->hashKey, $this->config->hashIv, 'md5'), strtoupper($given))
        ) {
            return '0|CheckMacValue Error';
        }

        // 綠界僅於折讓成立時通知。
        if (($fields['RtnCode'] ?? '') !== '1') {
            return self::ACK;
        }

        $allowanceNo = $fields['IA_Allow_No'] ?? '';
        if (preg_match('/\A[0-9A-Za-z]{1,16}\z/', $allowanceNo) !== 1) {
            return self::ACK;
        }

        $allowance = $this->store->findAllowanceByNo($allowanceNo);
        if ($allowance === null) {
            return $this->adopt($allowanceNo, $fields, $now);
        }

        $record = $this->store->find($allowance['recordId']);
        if ($record === null || $record['invoiceNo'] !== ($fields['IA_Invoice_No'] ?? '')) {
            return '0|Invoice Mismatch';
        }
        if ($record['merchantId'] !== $this->config->merchantId) {
            return '0|Merchant Mismatch';
        }

        if ($this->store->setAllowanceStatus($allowance['id'], Store::ISSUED, $now, [Store::PENDING, Store::CANCELLED, Store::EXPIRED])) {
            self::log('帳單 #' . $record['invoiceId'] . ' 的線上折讓 ' . $allowance['allowanceNo'] . ' 已由買方同意');
        }

        return self::ACK;
    }

    /**
     * 模組沒有紀錄的折讓：送出時未收到綠界的回應，買方仍同意的情況。
     *
     * 發票屬於目前的特店且已開立時補登，金額由通知的可折讓餘額推算；無法推算時僅記錄。
     *
     * @param array<string, string> $fields
     */
    private function adopt(string $allowanceNo, array $fields, int $now): string
    {
        $invoiceNo = $fields['IA_Invoice_No'] ?? '';
        $record = preg_match('/\A[A-Z]{2}[0-9]{8}\z/', $invoiceNo) === 1
            ? $this->store->findIssued($invoiceNo, $this->config->merchantId)
            : null;
        if ($record === null) {
            return self::ACK;
        }

        $left = $fields['IIS_Remain_Allowance_Amt'] ?? '';
        $amount = preg_match('/\A[0-9]{1,9}\z/', $left) === 1
            ? $record['amount'] - $this->store->allowanceTotal($record['id']) - (int) $left
            : 0;

        if ($amount >= 1) {
            $this->store->addAllowance($record['id'], $allowanceNo, $amount, self::REASON, $now);
            self::log('帳單 #' . $record['invoiceId'] . ' 的線上折讓 ' . $allowanceNo . ' 已由買方同意，模組原無紀錄，已補登 NT$ ' . $amount);
        } else {
            self::log('帳單 #' . $record['invoiceId'] . ' 收到線上折讓 ' . $allowanceNo . ' 的同意通知，模組沒有對應的紀錄，請按「向綠界查詢」同步');
        }

        return self::ACK;
    }

    private static function log(string $message): void
    {
        if (function_exists('logActivity')) {
            logActivity('ECPay 電子發票：' . $message);
        }
    }
}
