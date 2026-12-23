<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 透過 WHMCS 的 SendAdminEmail API 寄送自訂內容的管理員通知。
 * 收件人為 WHMCS 中設定接收系統通知的管理員。
 *
 * @see https://developers.whmcs.com/api-reference/sendadminemail/
 */
final class WhmcsAdminNotifier implements AdminNotifier
{
    public function notify(string $subject, string $html): bool
    {
        if (!function_exists('localAPI')) {
            return false;
        }

        // WHMCS 以樣板引擎處理信件內容，大括號改以字元參照表示。
        $result = localAPI('SendAdminEmail', [
            'type' => 'system',
            'customsubject' => strtr($subject, ['{' => '(', '}' => ')']),
            'custommessage' => strtr($html, ['{' => '&#123;', '}' => '&#125;']),
        ]);

        return is_array($result) && ($result['result'] ?? '') === 'success';
    }
}
