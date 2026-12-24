<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 以 cURL 送出請求。僅使用 HTTPS、驗證憑證、不跟隨轉址。
 */
final class CurlHttpClient implements HttpClient
{
    private const CONNECT_TIMEOUT = 5;
    private const TIMEOUT = 10;
    private const MAX_BYTES = 65536;

    private const DOWNLOAD_TIMEOUT = 30;
    private const DOWNLOAD_MAX_BYTES = 8388608;

    private const GET_MAX_BYTES = 1048576;

    /**
     * 連線建立前即失敗、請求確定未送出的 cURL 錯誤：
     * 5、6 無法解析主機，7 無法連線，35 TLS 交握失敗，60、77 憑證驗證失敗。
     */
    private const NOT_SENT_ERRORS = [5, 6, 7, 35, 60, 77];

    /**
     * @param int $connectTimeout 連線逾時（秒）
     * @param int $timeout        一般請求的逾時（秒）
     */
    public function __construct(
        private readonly int $connectTimeout = self::CONNECT_TIMEOUT,
        private readonly int $timeout = self::TIMEOUT,
    ) {
    }

    public function post(string $url, array $fields): array
    {
        return $this->send($url, http_build_query($fields, '', '&'), 'application/x-www-form-urlencoded');
    }

    public function postJson(string $url, string $json, array $headers = []): array
    {
        foreach ($headers as $header) {
            if (preg_match('/\A[A-Za-z][A-Za-z0-9\-]{0,39}: [\x21-\x7E]{1,200}\z/', $header) !== 1) {
                throw new ApiException('The request header is not valid', notSent: true);
            }
        }

        return $this->send($url, $json, 'application/json', null, self::MAX_BYTES, $headers);
    }

    public function download(string $url, array $fields): array
    {
        return $this->send(
            $url,
            http_build_query($fields, '', '&'),
            'application/x-www-form-urlencoded',
            self::DOWNLOAD_TIMEOUT,
            self::DOWNLOAD_MAX_BYTES
        );
    }

    public function get(string $url): array
    {
        return $this->send($url, null, 'application/json', null, self::GET_MAX_BYTES);
    }

    /**
     * 以 HEAD 請求確認主機可連線。不讀取回應內容，不拋出例外。
     *
     * @return array{status: int, errno: int} status 為 HTTP 狀態碼，未收到回應時為 0；errno 為 cURL 的錯誤代碼，無錯誤時為 0，請求未送出時為 -1
     */
    public function reach(string $url): array
    {
        if (!function_exists('curl_init') || !str_starts_with($url, 'https://')) {
            return ['status' => 0, 'errno' => -1];
        }

        $handle = curl_init();
        if ($handle === false) {
            return ['status' => 0, 'errno' => -1];
        }

        curl_setopt_array($handle, [
            CURLOPT_URL => $url,
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $this->timeout,
            CURLOPT_USERAGENT => 'whmcs-ecpay-gateway',
        ]);

        curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        unset($handle);

        return ['status' => $status, 'errno' => $errno];
    }

    /**
     * @param string|null  $content 請求內容；null 時以 GET 送出，$contentType 作為 Accept 標頭
     * @param list<string> $headers 另行附加的請求標頭
     *
     * @return array{status: int, body: string}
     */
    private function send(
        string $url,
        ?string $content,
        string $contentType,
        ?int $timeout = null,
        int $maxBytes = self::MAX_BYTES,
        array $headers = []
    ): array {
        if (!function_exists('curl_init')) {
            throw new ApiException('The cURL extension is not available', notSent: true);
        }
        if (!str_starts_with($url, 'https://')) {
            throw new ApiException('Only HTTPS is allowed', notSent: true);
        }

        $handle = curl_init();
        if ($handle === false) {
            throw new ApiException('Could not start the request', notSent: true);
        }

        // 接收時累計大小，超過上限即中止。
        $body = '';
        $tooLarge = false;

        curl_setopt_array($handle, ($content === null ? [
            CURLOPT_HTTPGET => true,
            CURLOPT_HTTPHEADER => ['Accept: ' . $contentType],
        ] : [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => $content,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: ' . $contentType], $headers),
        ]) + [
            CURLOPT_URL => $url,
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body, &$tooLarge, $maxBytes): int {
                if (strlen($body) + strlen($chunk) > $maxBytes) {
                    $tooLarge = true;

                    return -1;
                }
                $body .= $chunk;

                return strlen($chunk);
            },
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_CONNECTTIMEOUT => $this->connectTimeout,
            CURLOPT_TIMEOUT => $timeout ?? $this->timeout,
            CURLOPT_USERAGENT => 'whmcs-ecpay-gateway',
        ]);

        $done = curl_exec($handle);
        $status = (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($handle);
        unset($handle);

        if ($tooLarge) {
            throw new ApiException('The response is too large');
        }
        if ($done === false || $errno !== 0) {
            throw new ApiException(
                'The request failed or timed out',
                notSent: in_array($errno, self::NOT_SENT_ERRORS, true)
            );
        }

        return ['status' => $status, 'body' => $body];
    }
}
