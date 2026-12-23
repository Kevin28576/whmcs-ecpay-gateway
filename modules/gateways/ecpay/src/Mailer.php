<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 寄送與帳單相關的信件給客戶。
 */
interface Mailer
{
    /**
     * @param string $html 信件內容（HTML）
     *
     * @return bool 是否已交由 WHMCS 寄出
     */
    public function sendInvoiceMail(int $invoiceId, string $subject, string $html): bool;
}
