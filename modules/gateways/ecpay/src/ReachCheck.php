<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 對外連線檢查：由主機對模組會連線的綠界主機各送出一個 HEAD 請求，確認 DNS、防火牆與 TLS 憑證驗證皆可通過。
 *
 * 請求不含特店編號、金鑰或交易資料。收到任何 HTTP 回應即視為可連線，不檢查狀態碼與內容。
 * 僅檢查由主機對外的方向；綠界連回通知網址的方向見 NotifyProbe。
 */
final class ReachCheck
{
    public const OK = 'ok';
    public const DNS = 'dns';
    public const REFUSED = 'refused';
    public const TIMED_OUT = 'timeout';
    public const TLS = 'tls';
    public const FAILED = 'failed';
    public const SKIPPED = 'skipped';

    /** 主機的用途。 */
    public const PAYMENT = 'payment';
    public const VENDOR = 'vendor';
    public const CODE = 'code';
    public const INVOICE = 'invoice';

    public const CONNECT_TIMEOUT = 3;
    public const TIMEOUT = 5;

    /** 最近一次檢查的結果在狀態紀錄表中的名稱。 */
    public const STATE = 'reach-check';

    /** 單次檢查的時間上限（秒），逾時後其餘主機不檢查。 */
    private const BUDGET = 20;

    /** cURL 的錯誤代碼：無法解析主機。 */
    private const DNS_ERRORS = [5, 6];

    /** cURL 的錯誤代碼：TLS 交握或憑證驗證失敗。 */
    private const TLS_ERRORS = [35, 51, 58, 59, 60, 77, 83, 90, 91];

    /**
     * @param (\Closure(string): array{status: int, errno: int})|null $request 送出請求；未指定時以 cURL 連線
     * @param (\Closure(): float)|null                                 $clock   目前時間（秒）；未指定時使用系統時間
     */
    public function __construct(
        private readonly ?\Closure $request = null,
        private readonly ?\Closure $clock = null,
    ) {
    }

    /**
     * 目前的設定會連線的綠界主機。同一主機僅列一次，用途取第一個。
     *
     * @param iterable<Settings> $active  已啟用的付款方式
     * @param Invoice\Config|null $invoice 電子發票 addon 模組的設定；未啟用時為 null，尚未填寫時不列入
     *
     * @return list<array{purpose: string, url: string}>
     */
    public static function targets(iterable $active, ?Invoice\Config $invoice): array
    {
        $targets = [];
        $add = static function (string $purpose, string $url) use (&$targets): void {
            $targets[$url] ??= ['purpose' => $purpose, 'url' => $url];
        };

        $vendor = [];
        $code = [];
        foreach ($active as $settings) {
            $add(self::PAYMENT, $settings->apiHost());
            if ($settings->dailyStatement || $settings->fundingStatement) {
                $vendor[] = $settings->vendorHost();
            }
            if ($settings->cvsBarcode) {
                $code[] = $settings->codeHost();
            }
        }
        foreach ($vendor as $url) {
            $add(self::VENDOR, $url);
        }
        foreach ($code as $url) {
            $add(self::CODE, $url);
        }
        if ($invoice !== null && $invoice->isConfigured()) {
            $add(self::INVOICE, $invoice->host());
        }

        return array_values($targets);
    }

    /**
     * @param list<array{purpose: string, url: string}> $targets
     *
     * @return list<array{purpose: string, host: string, result: string, status: int}> status 為 HTTP 狀態碼，未收到回應時為 0
     */
    public function run(array $targets): array
    {
        $started = $this->now();
        $results = [];

        foreach ($targets as $target) {
            $host = strtolower((string) parse_url($target['url'], PHP_URL_HOST));
            $result = self::SKIPPED;
            $status = 0;

            if ($this->now() - $started <= self::BUDGET) {
                try {
                    $response = $this->request === null
                        ? (new CurlHttpClient(self::CONNECT_TIMEOUT, self::TIMEOUT))->reach($target['url'] . '/')
                        : ($this->request)($target['url'] . '/');
                    $status = $response['status'];
                    $result = self::classify($status, $response['errno']);
                } catch (\Throwable) {
                    $result = self::FAILED;
                }
            }

            $results[] = ['purpose' => $target['purpose'], 'host' => $host, 'result' => $result, 'status' => $status];
        }

        return $results;
    }

    /**
     * 記錄檢查結果，供設定精靈與診斷報告顯示。
     *
     * @param list<array{purpose: string, url: string}>                                $targets
     * @param list<array{purpose: string, host: string, result: string, status: int}> $results
     */
    public static function remember(StateStore $state, array $targets, array $results, int $now): void
    {
        $state->put(self::STATE, implode('|', [self::checked($results), self::failures($results), self::fingerprint($targets)]), $now);
    }

    /**
     * 最近一次檢查的結果。沒有紀錄時回傳 null。
     *
     * @param list<array{purpose: string, url: string}> $targets 目前會連線的主機
     *
     * @return array{at: int, checked: int, failed: int, current: bool}|null
     *         checked 為實際送出請求的主機數量；current 為 false 表示檢查之後會連線的主機已變更
     */
    public static function last(StateStore $state, array $targets): ?array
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
                'checked' => (int) $parts[0],
                'failed' => (int) $parts[1],
                'current' => hash_equals(self::fingerprint($targets), $parts[2]),
            ];
        }

        return null;
    }

    /**
     * 實際送出請求的主機數量。
     *
     * @param list<array{purpose: string, host: string, result: string, status: int}> $results
     */
    public static function checked(array $results): int
    {
        return count(array_filter($results, static fn (array $entry): bool => $entry['result'] !== self::SKIPPED));
    }

    /**
     * 無法連線的主機數量，不含未檢查的主機。
     *
     * @param list<array{purpose: string, host: string, result: string, status: int}> $results
     */
    public static function failures(array $results): int
    {
        return count(array_filter(
            $results,
            static fn (array $entry): bool => $entry['result'] !== self::OK && $entry['result'] !== self::SKIPPED
        ));
    }

    private static function classify(int $status, int $errno): string
    {
        return match (true) {
            $status > 0 => self::OK,
            in_array($errno, self::DNS_ERRORS, true) => self::DNS,
            $errno === 7 => self::REFUSED,
            $errno === 28 => self::TIMED_OUT,
            in_array($errno, self::TLS_ERRORS, true) => self::TLS,
            default => self::FAILED,
        };
    }

    /**
     * @param list<array{purpose: string, url: string}> $targets
     */
    private static function fingerprint(array $targets): string
    {
        return substr(hash('sha256', implode("\n", array_map(static fn (array $target): string => $target['url'], $targets))), 0, 16);
    }

    private function now(): float
    {
        return $this->clock === null ? microtime(true) : ($this->clock)();
    }
}
