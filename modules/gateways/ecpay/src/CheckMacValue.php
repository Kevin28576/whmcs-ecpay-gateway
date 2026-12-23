<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 綠界檢查碼（SHA256）。
 *
 * @see https://developers.ecpay.com.tw/2902/
 * @see https://developers.ecpay.com.tw/2904/
 */
final class CheckMacValue
{
    public const FIELD = 'CheckMacValue';

    /** urlencode() 與 .NET 編碼結果不同的字元，轉小寫後還原。 */
    private const DOTNET_SEARCH = ['%2d', '%5f', '%2e', '%21', '%2a', '%28', '%29'];
    private const DOTNET_REPLACE = ['-', '_', '.', '!', '*', '(', ')'];

    /**
     * @param array<array-key, string|int> $params
     * @param string                       $algorithm 金流為 sha256；電子發票的通知為 md5
     */
    public static function generate(
        array $params,
        #[\SensitiveParameter] string $hashKey,
        #[\SensitiveParameter] string $hashIv,
        string $algorithm = 'sha256'
    ): string {
        unset($params[self::FIELD]);

        uksort($params, static fn ($a, $b): int => strcasecmp((string) $a, (string) $b));

        $source = 'HashKey=' . $hashKey;
        foreach ($params as $name => $value) {
            $source .= '&' . $name . '=' . $value;
        }
        $source .= '&HashIV=' . $hashIv;

        $encoded = strtolower(urlencode($source));
        $encoded = str_replace(self::DOTNET_SEARCH, self::DOTNET_REPLACE, $encoded);

        return strtoupper(hash($algorithm === 'md5' ? 'md5' : 'sha256', $encoded));
    }

    /**
     * 驗證檢查碼。欄位非字串、缺少檢查碼或格式不符時回傳 false。
     *
     * @param array<array-key, mixed> $params
     */
    public static function verify(
        array $params,
        #[\SensitiveParameter] string $hashKey,
        #[\SensitiveParameter] string $hashIv
    ): bool {
        if ($hashKey === '' || $hashIv === '') {
            return false;
        }

        $given = $params[self::FIELD] ?? null;
        if (!is_string($given) || preg_match('/\A[0-9A-Fa-f]{64}\z/', $given) !== 1) {
            return false;
        }

        foreach ($params as $value) {
            if (!is_string($value)) {
                return false;
            }
        }

        return hash_equals(self::generate($params, $hashKey, $hashIv), strtoupper($given));
    }
}
