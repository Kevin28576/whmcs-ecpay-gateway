<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 解析 application/x-www-form-urlencoded 的原始請求內容。
 *
 * 不使用 $_POST：WHMCS 可能已處理過輸入值，檢查碼會不符。
 */
final class FormBody
{
    private const MAX_BYTES = 16384;
    private const MAX_FIELDS = 80;
    private const MAX_VALUE_BYTES = 1024;

    /**
     * @return array<string, string>|null 格式不合時回傳 null
     */
    public static function parse(string $raw): ?array
    {
        if ($raw === '' || strlen($raw) > self::MAX_BYTES) {
            return null;
        }

        $fields = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }

            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            $value = isset($parts[1]) ? urldecode($parts[1]) : '';

            // 欄位名稱僅限英數字與底線，且不得重複。
            if (preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/', $name) !== 1) {
                return null;
            }
            if (array_key_exists($name, $fields)) {
                return null;
            }
            if (strlen($value) > self::MAX_VALUE_BYTES || preg_match('//u', $value) !== 1) {
                return null;
            }

            $fields[$name] = $value;
            if (count($fields) > self::MAX_FIELDS) {
                return null;
            }
        }

        return $fields === [] ? null : $fields;
    }
}
