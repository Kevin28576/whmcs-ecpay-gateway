<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 透過 WHMCS 的 SendEmail API 寄送自訂內容的帳單信件。
 * 收件人與寄件設定由 WHMCS 依帳單決定。
 *
 * @see https://developers.whmcs.com/api-reference/sendemail/
 */
final class WhmcsMailer implements Mailer
{
    public function sendInvoiceMail(int $invoiceId, string $subject, string $html): bool
    {
        if ($invoiceId < 1 || !function_exists('localAPI')) {
            return false;
        }

        // WHMCS 以樣板引擎處理信件內容，大括號改以字元參照表示。
        $escape = static fn (string $text): string => strtr($text, ['{' => '&#123;', '}' => '&#125;']);

        $result = localAPI('SendEmail', [
            'customtype' => 'invoice',
            'id' => $invoiceId,
            'customsubject' => strtr($subject, ['{' => '(', '}' => ')']),
            'custommessage' => $escape($html),
        ]);

        return is_array($result) && ($result['result'] ?? '') === 'success';
    }
}
