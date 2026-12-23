<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 綠界 API 呼叫失敗：無法連線、逾時、查詢頻率受限，或回應未通過驗證。
 */
final class ApiException extends \RuntimeException
{
    /**
     * @param bool $rateLimited 綠界回應查詢過於頻繁
     * @param bool $answered    綠界有回應，但內容驗證不過或不是要查的那一筆
     * @param bool $notSent     可以確定請求沒有送到綠界（沒有 cURL、連不上、憑證驗證失敗）
     */
    public function __construct(
        string $message,
        public readonly bool $rateLimited = false,
        public readonly bool $answered = false,
        public readonly bool $notSent = false,
    ) {
        parent::__construct($message);
    }
}
