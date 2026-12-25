<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 繳費信件中的超商條碼圖片。
 *
 * 信件以圖片網址引用 PNG。網址帶有條碼號碼、繳費期限與簽章，簽章不符或已逾繳費期限時不輸出。
 * 簽章金鑰為隨機產生的值，存於 mod_ecpay_state，不使用綠界的金鑰。
 */
final class BarcodeImage
{
    /** 圖片端點的路徑，相對於 WHMCS 的系統網址。 */
    public const PATH = '/modules/gateways/callback/ecpay_code39.php';

    public const KEY_STATE = 'image-key';

    /** 信件中每個窄元素的顯示寬度（像素）與圖片的顯示高度（像素）。 */
    public const SHOWN_UNIT = 1.5;
    public const SHOWN_HEIGHT = 75;

    /** 圖片回應的快取時間（秒）。 */
    private const CACHE_SECONDS = 3600;

    private const SIGNATURE_LENGTH = 32;
    private const KEY_WAIT_SECONDS = 60;

    /**
     * 三段條碼的圖片網址。任一段無法產生時回傳空陣列，信件僅列出號碼。
     *
     * @param array<string, string> $data Barcode1～3
     *
     * @return array<string, string> Barcode1～3 => 網址
     */
    public static function urls(string $systemUrl, array $data, int $expireAt, StateStore $state, int $now): array
    {
        $endpoint = Checkout::notifyUrl($systemUrl, self::PATH);
        if ($endpoint === null || !self::installed()) {
            return [];
        }

        $key = self::key($state, $now);
        if ($key === '') {
            return [];
        }

        $urls = [];
        foreach (['Barcode1', 'Barcode2', 'Barcode3'] as $name) {
            $code = $data[$name] ?? '';
            if (preg_match(PaymentInfo::BARCODE_PATTERN, $code) !== 1) {
                return [];
            }
            $urls[$name] = self::url($endpoint, $code, $expireAt, $key);
        }

        return $urls;
    }

    public static function url(string $endpoint, string $code, int $expireAt, string $key): string
    {
        return $endpoint . '?' . http_build_query(
            ['c' => $code, 'e' => $expireAt, 's' => self::signature($code, $expireAt, $key)],
            '',
            '&',
            PHP_QUERY_RFC3986
        );
    }

    public static function signature(string $code, int $expireAt, string $key): string
    {
        return substr(hash_hmac('sha256', 'code39|' . $code . '|' . $expireAt, $key), 0, self::SIGNATURE_LENGTH);
    }

    /**
     * 簽章金鑰；尚未產生時建立。無法讀寫，或另一個行程正在建立時回傳空字串。
     *
     * 同時建立時僅一方寫入，已寄出的圖片網址不因金鑰被覆寫而失效。
     */
    public static function key(StateStore $state, int $now): string
    {
        try {
            $key = (string) $state->read(self::KEY_STATE);
            if (strlen($key) >= 64) {
                return $key;
            }

            if ($state->claim(self::KEY_STATE, $now) || self::abandoned($state, $now)) {
                $state->put(self::KEY_STATE, bin2hex(random_bytes(32)), $now);
            }
            $key = (string) $state->get(self::KEY_STATE);
        } catch (\Throwable) {
            return '';
        }

        return strlen($key) < 64 ? '' : $key;
    }

    /** 登記後超過 KEY_WAIT_SECONDS 仍未寫入金鑰。 */
    private static function abandoned(StateStore $state, int $now): bool
    {
        foreach ($state->recent(self::KEY_STATE, 5) as $row) {
            if ($row['name'] === self::KEY_STATE) {
                return strlen($row['value']) < 64 && $row['updatedAt'] <= $now - self::KEY_WAIT_SECONDS;
            }
        }

        return false;
    }

    /**
     * 依圖片網址的查詢參數產生 PNG。
     *
     * @param array<mixed> $query
     *
     * @return string|null 參數或簽章不符、已逾繳費期限時為 null
     */
    public static function resolve(array $query, string $key, int $now): ?string
    {
        $code = $query['c'] ?? null;
        $expire = $query['e'] ?? null;
        $signature = $query['s'] ?? null;

        if (!is_string($code) || !is_string($expire) || !is_string($signature) || strlen($key) < 64) {
            return null;
        }
        if (preg_match(PaymentInfo::BARCODE_PATTERN, $code) !== 1 || preg_match('/\A[1-9][0-9]{9}\z/', $expire) !== 1) {
            return null;
        }
        if (!hash_equals(self::signature($code, (int) $expire, $key), $signature)) {
            return null;
        }
        if ((int) $expire < $now) {
            return null;
        }

        $png = Code39::png($code);

        return $png === '' ? null : $png;
    }

    /**
     * 圖片端點的進入點。
     */
    public static function serve(): never
    {
        $png = null;
        if (in_array($_SERVER['REQUEST_METHOD'] ?? '', ['GET', 'HEAD'], true)) {
            try {
                $key = (string) StateStore::fromWhmcs()->get(self::KEY_STATE);
                $png = self::resolve($_GET, $key, time());
            } catch (\Throwable) {
                $png = null;
            }
        }

        // 清除載入期間的輸出；遇到無法移除的緩衝區即停止。
        for ($i = ob_get_level(); $i > 0; $i--) {
            if (!@ob_end_clean()) {
                break;
            }
        }

        if (!headers_sent()) {
            header_remove('Pragma');
            header_remove('Expires');
            header('X-Content-Type-Options: nosniff');
            if ($png === null) {
                http_response_code(404);
                header('Content-Type: text/plain; charset=utf-8');
                header('Cache-Control: no-store');
            } else {
                http_response_code(200);
                header('Content-Type: image/png');
                header('Content-Length: ' . strlen($png));
                header('Cache-Control: private, max-age=' . self::CACHE_SECONDS);
            }
        }

        if ($png !== null && ($_SERVER['REQUEST_METHOD'] ?? '') !== 'HEAD') {
            echo $png;
        }
        exit;
    }

    /** 圖片端點的檔案是否存在。 */
    private static function installed(): bool
    {
        return is_file(dirname(__DIR__, 2) . '/callback/ecpay_code39.php');
    }
}
