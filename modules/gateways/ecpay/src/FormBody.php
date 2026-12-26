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
     * @param int $maxBytes      請求內容的長度上限
     * @param int $maxValueBytes 單一欄位值的長度上限
     *
     * @return array<string, string>|null 格式不合時回傳 null
     */
    public static function parse(string $raw, int $maxBytes = self::MAX_BYTES, int $maxValueBytes = self::MAX_VALUE_BYTES): ?array
    {
        if ($raw === '' || strlen($raw) > $maxBytes) {
            return null;
        }

        $fields = [];
        $seen = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }

            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            $value = isset($parts[1]) ? urldecode($parts[1]) : '';

            // 欄位名稱僅限英數字與底線，且不得重複；僅大小寫不同亦視為重複。
            if (preg_match('/\A[A-Za-z][A-Za-z0-9_]{0,39}\z/', $name) !== 1) {
                return null;
            }
            if (isset($seen[strtolower($name)])) {
                return null;
            }
            $seen[strtolower($name)] = true;
            if (strlen($value) > $maxValueBytes || preg_match('//u', $value) !== 1) {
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
