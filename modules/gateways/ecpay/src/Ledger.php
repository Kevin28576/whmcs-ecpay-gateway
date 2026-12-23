<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 通知處理所需的 WHMCS 操作：入帳與寫入金流紀錄。
 */
interface Ledger
{
    /**
     * @param string $amount 入帳金額，以帳單的幣別計
     * @param string $fee    手續費，以帳單的幣別計，未知時為 '0'
     */
    public function addPayment(int $invoiceId, string $transactionId, string $amount, string $fee): void;

    /**
     * @param array<string, string> $data
     */
    public function log(array $data, string $status): void;
}
