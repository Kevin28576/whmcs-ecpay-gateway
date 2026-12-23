<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 透過 WHMCS 內建函式入帳與寫入紀錄。
 *
 * @see https://developers.whmcs.com/payment-gateways/callbacks/
 */
final class WhmcsLedger implements Ledger
{
    public function __construct(
        private readonly string $module,
        private readonly string $displayName,
    ) {
    }

    public function addPayment(int $invoiceId, string $transactionId, string $amount, string $fee): void
    {
        // WHMCS 會將 0 或空值視為付清全額，於此再次檢查。
        if (preg_match('/\A[0-9]{1,10}(?:\.[0-9]{1,2})?\z/', $amount) !== 1 || (float) $amount <= 0) {
            throw new \InvalidArgumentException('Payment amount must be positive');
        }

        addInvoicePayment($invoiceId, $transactionId, $amount, $fee, $this->module);
    }

    public function log(array $data, string $status): void
    {
        logTransaction($this->displayName, $data, $status);
    }
}
