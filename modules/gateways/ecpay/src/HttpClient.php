<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 對綠界 API 送出請求。
 */
interface HttpClient
{
    /**
     * @param array<string, string> $fields
     *
     * @return array{status: int, body: string}
     *
     * @throws ApiException 連不上、逾時或回應過大
     */
    public function post(string $url, array $fields): array;

    /**
     * 以 JSON 為內容送出請求。
     *
     * @return array{status: int, body: string}
     *
     * @throws ApiException 連不上、逾時或回應過大
     */
    public function postJson(string $url, string $json): array;

    /**
     * 下載檔案。回應大小上限與逾時時間高於一般請求。
     *
     * @param array<string, string> $fields
     *
     * @return array{status: int, body: string}
     *
     * @throws ApiException 連不上、逾時或回應過大
     */
    public function download(string $url, array $fields): array;
}
