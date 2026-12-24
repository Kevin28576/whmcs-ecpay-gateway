<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 通知網址測試：由主機對各付款方式的通知端點送出一筆不符格式的請求，確認端點有回應。
 *
 * 請求的欄位名稱不符通知的格式，端點於解析時即回覆 0|Bad Request，不驗證檢查碼，也不寫入任何紀錄。
 * 連線由主機自身發出，無法驗證僅限制外部來源的防火牆、WAF 或 CDN 規則。
 * 僅測試 HTTPS 的通知網址，不跟隨重新導向。
 */
final class NotifyProbe
{
    public const OK = 'ok';
    public const REDIRECT = 'redirect';
    public const STATUS = 'status';
    public const REPLY = 'reply';
    public const CONTENT = 'content';
    public const FAILED = 'failed';
    public const PLAIN = 'plain';
    public const INVALID = 'invalid';
    public const SKIPPED = 'skipped';

    /** 未送出請求、不計入異常的結果。 */
    public const UNTESTED = [self::PLAIN, self::INVALID, self::SKIPPED];

    public const CONNECT_TIMEOUT = 3;
    public const TIMEOUT = 5;

    /** 最近一次測試的結果在狀態紀錄表中的名稱。 */
    public const STATE = 'notify-probe';

    /** 端點對不符格式的請求的回覆。 */
    private const EXPECTED = '0|Bad Request';

    /** 請求的欄位名稱；含連字號，不符通知欄位的格式。 */
    private const FIELD = 'ecpay-probe';

    /** 單次測試的時間上限（秒），逾時後其餘端點不測試。 */
    private const BUDGET = 20;

    /**
     * @param (\Closure(): float)|null $clock 目前時間（秒）；未指定時使用系統時間
     */
    public function __construct(
        private readonly HttpClient $http,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * 已啟用的付款方式的通知端點。網址相同的端點僅列一次。
     *
     * @param iterable<Settings> $active
     *
     * @return list<array{label: string, info: bool, url: ?string}> url 為 null 表示網址不符格式
     */
    public static function endpoints(iterable $active): array
    {
        $endpoints = [];
        $seen = [];
        foreach ($active as $settings) {
            $base = $settings->notifyBaseUrl !== '' ? $settings->notifyBaseUrl : $settings->systemUrl;
            foreach (Gateway::notifyPaths($settings->method) as $i => $path) {
                $url = Checkout::notifyUrl($base, $path);
                if ($url !== null) {
                    if (isset($seen[$url])) {
                        continue;
                    }
                    $seen[$url] = true;
                }
                $endpoints[] = ['label' => $settings->method->adminLabel(), 'info' => $i > 0, 'url' => $url];
            }
        }

        return $endpoints;
    }

    /**
     * @param list<array{label: string, info: bool, url: ?string}> $endpoints
     *
     * @return list<array{label: string, info: bool, result: string, detail: string}>
     */
    public function run(array $endpoints): array
    {
        $started = $this->now();
        $down = [];
        $results = [];

        foreach ($endpoints as $endpoint) {
            $url = $endpoint['url'];
            $result = self::INVALID;
            $detail = '';

            if ($url !== null) {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                if (!str_starts_with($url, 'https://')) {
                    $result = self::PLAIN;
                } elseif (isset($down[$host])) {
                    $result = self::FAILED;
                } elseif ($this->now() - $started > self::BUDGET) {
                    $result = self::SKIPPED;
                } else {
                    [$result, $detail] = $this->request($url);
                    if ($result === self::FAILED) {
                        // 同一主機連不上時，其餘端點不再嘗試。
                        $down[$host] = true;
                    }
                }
            }

            $results[] = ['label' => $endpoint['label'], 'info' => $endpoint['info'], 'result' => $result, 'detail' => $detail];
        }

        return $results;
    }

    /**
     * 記錄測試結果，供設定精靈顯示。
     *
     * @param list<array{label: string, info: bool, url: ?string}>                   $endpoints
     * @param list<array{label: string, info: bool, result: string, detail: string}> $results
     */
    public static function remember(StateStore $state, array $endpoints, array $results, int $now): void
    {
        $untested = count(array_filter($results, static fn (array $entry): bool => in_array($entry['result'], self::UNTESTED, true)));
        $state->put(self::STATE, implode('|', [count($results) - $untested, self::failures($results), self::fingerprint($endpoints)]), $now);
    }

    /**
     * 最近一次測試的結果。沒有紀錄時回傳 null。
     *
     * @param list<array{label: string, info: bool, url: ?string}> $endpoints 目前的通知端點
     *
     * @return array{at: int, tested: int, failed: int, current: bool}|null
     *         tested 為實際送出請求的端點數量；current 為 false 表示測試之後通知網址已變更
     */
    public static function last(StateStore $state, array $endpoints): ?array
    {
        foreach ($state->recent(self::STATE, 5) as $record) {
            if ($record['name'] !== self::STATE) {
                continue;
            }
            $parts = explode('|', $record['value']);
            if (count($parts) !== 3 || !ctype_digit($parts[0]) || !ctype_digit($parts[1])) {
                return null;
            }

            return [
                'at' => $record['updatedAt'],
                'tested' => (int) $parts[0],
                'failed' => (int) $parts[1],
                'current' => hash_equals(self::fingerprint($endpoints), $parts[2]),
            ];
        }

        return null;
    }

    /**
     * 未正常回應的端點數量，不含未測試的端點。
     *
     * @param list<array{label: string, info: bool, result: string, detail: string}> $results
     */
    public static function failures(array $results): int
    {
        return count(array_filter(
            $results,
            static fn (array $entry): bool => $entry['result'] !== self::OK && !in_array($entry['result'], self::UNTESTED, true)
        ));
    }

    /**
     * @param list<array{label: string, info: bool, url: ?string}> $endpoints
     */
    private static function fingerprint(array $endpoints): string
    {
        return substr(hash('sha256', implode("\n", array_map(static fn (array $endpoint): string => (string) $endpoint['url'], $endpoints))), 0, 16);
    }

    /**
     * @return array{0: string, 1: string} 結果與補充內容（HTTP 狀態碼或端點的回覆）
     */
    private function request(string $url): array
    {
        try {
            $response = $this->http->post($url, [self::FIELD => '1']);
        } catch (\Throwable) {
            return [self::FAILED, ''];
        }

        $status = $response['status'];
        if ($status >= 300 && $status < 400) {
            return [self::REDIRECT, (string) $status];
        }
        if ($status !== 200) {
            return [self::STATUS, (string) $status];
        }

        $body = trim($response['body']);
        if ($body === self::EXPECTED) {
            return [self::OK, ''];
        }
        if (preg_match('/\A0\|[A-Za-z ]{1,40}\z/', $body) === 1) {
            return [self::REPLY, $body];
        }

        return [self::CONTENT, ''];
    }

    private function now(): float
    {
        return $this->clock === null ? microtime(true) : ($this->clock)();
    }
}
