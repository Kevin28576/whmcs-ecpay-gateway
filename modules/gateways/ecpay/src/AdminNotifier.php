<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 寄送通知信給 WHMCS 管理員。
 */
interface AdminNotifier
{
    /**
     * @param string $html 信件內容（HTML）
     *
     * @return bool 是否已交由 WHMCS 寄出
     */
    public function notify(string $subject, string $html): bool;
}
