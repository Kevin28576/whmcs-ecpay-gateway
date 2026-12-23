<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 不顯示付款按鈕、改為顯示說明訊息時拋出。訊息為語系字串的鍵。
 */
final class NoticeException extends \RuntimeException
{
    /**
     * @param array<string, string|int> $vars
     */
    public function __construct(string $key, public readonly array $vars = [])
    {
        parent::__construct($key);
    }
}
