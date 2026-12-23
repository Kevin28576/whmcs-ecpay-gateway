<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 綠界 JSON API 的 Data 欄位加解密：URL 編碼後以 AES-128-CBC 加密，再以 Base64 表示。
 *
 * @see https://developers.ecpay.com.tw/28030/
 */
final class Aes
{
    private const CIPHER = 'aes-128-cbc';
    private const KEY_BYTES = 16;

    public static function available(string $key, string $iv): bool
    {
        return function_exists('openssl_encrypt')
            && strlen($key) === self::KEY_BYTES
            && strlen($iv) === self::KEY_BYTES;
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function encrypt(array $data, string $key, string $iv): ?string
    {
        if (!self::available($key, $iv)) {
            return null;
        }

        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            return null;
        }

        $cipher = openssl_encrypt(urlencode($json), self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);

        return $cipher === false ? null : base64_encode($cipher);
    }

    /**
     * @return array<string, mixed>|null 無法解密或內容不是 JSON 物件時回傳 null
     */
    public static function decrypt(string $data, string $key, string $iv): ?array
    {
        if (!self::available($key, $iv)) {
            return null;
        }

        $cipher = base64_decode($data, true);
        if ($cipher === false || $cipher === '') {
            return null;
        }

        $plain = openssl_decrypt($cipher, self::CIPHER, $key, OPENSSL_RAW_DATA, $iv);
        if ($plain === false) {
            return null;
        }

        $decoded = json_decode(urldecode($plain), true);

        return is_array($decoded) ? $decoded : null;
    }
}
