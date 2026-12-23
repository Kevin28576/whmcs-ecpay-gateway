<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 產生可由試算表軟體開啟的 CSV：UTF-8 含位元組順序標記，換行為 CRLF。
 */
final class Csv
{
    /**
     * @param list<string>                $header
     * @param iterable<list<string|int>>  $rows
     */
    public static function build(array $header, iterable $rows): string
    {
        $lines = [self::line($header)];
        foreach ($rows as $row) {
            $lines[] = self::line($row);
        }

        return "\xEF\xBB\xBF" . implode("\r\n", $lines) . "\r\n";
    }

    /**
     * @param list<string|int> $cells
     */
    private static function line(array $cells): string
    {
        return implode(',', array_map(self::cell(...), $cells));
    }

    /** 文字開頭為公式符號時加上單引號，避免被試算表軟體當成公式執行。 */
    private static function cell(string|int $value): string
    {
        if (is_int($value)) {
            return (string) $value;
        }

        $value = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $value);
        if (preg_match('/\A[=+\-@\t\r]/', $value) === 1) {
            $value = "'" . $value;
        }

        return '"' . str_replace('"', '""', $value) . '"';
    }
}
