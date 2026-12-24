<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 送出 HTTPS 請求。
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
     * @param list<string> $headers 另行附加的請求標頭，格式為「名稱: 值」
     *
     * @return array{status: int, body: string}
     *
     * @throws ApiException 連不上、逾時、回應過大，或標頭不符格式
     */
    public function postJson(string $url, string $json, array $headers = []): array;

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

    /**
     * 以 GET 取得 JSON 內容。
     *
     * @return array{status: int, body: string}
     *
     * @throws ApiException 連不上、逾時或回應過大
     */
    public function get(string $url): array;
}
