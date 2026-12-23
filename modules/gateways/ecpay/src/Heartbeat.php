<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * WHMCS 排程的執行紀錄與心跳。
 *
 * 每次排程執行時記錄時間，供總覽頁判斷排程是否停擺。
 * 總覽 addon 模組設定心跳網址時，另於排程結束後以 GET 連線一次，由外部監控服務於未收到連線時告警。
 * 請求不含任何資料，回應內容不使用。網址可能內含權杖，不寫入任何紀錄。
 */
final class Heartbeat
{
    public const URL_SETTING = 'HeartbeatUrl';

    /** 排程最後執行時間在狀態紀錄表中的名稱。 */
    public const RUN_STATE = 'cron-run';

    /** 最近一次心跳的結果在狀態紀錄表中的名稱。 */
    public const BEAT_STATE = 'cron-beat';

    /** 排程超過此秒數未執行時，總覽頁顯示提示。 */
    public const STALE_SECONDS = 7200;

    public const OK = 'ok';
    public const FAILED = 'failed';

    /** 兩次心跳的最短間隔（秒）。 */
    private const MIN_INTERVAL = 240;

    private const CONNECT_TIMEOUT = 3;
    private const TIMEOUT = 5;

    public function __construct(
        private readonly string $url,
        private readonly StateStore $state,
        private readonly HttpClient $http,
    ) {
    }

    /**
     * 由總覽 addon 模組的設定建立。未填寫網址或網址不符格式時回傳 null。
     *
     * @param array<string, string> $values
     */
    public static function fromValues(array $values, StateStore $state, ?HttpClient $http = null): ?self
    {
        $url = trim($values[self::URL_SETTING] ?? '');

        return self::valid($url)
            ? new self($url, $state, $http ?? new CurlHttpClient(self::CONNECT_TIMEOUT, self::TIMEOUT))
            : null;
    }

    /** 讀取 WHMCS 儲存的設定。總覽 addon 模組未啟用或未設定時回傳 null。 */
    public static function fromWhmcs(): ?self
    {
        try {
            return self::fromValues(Digest::values(), StateStore::fromWhmcs());
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * 網址是否可作為心跳網址：HTTPS、網域名稱、預設連接埠，不含帳號密碼。
     */
    public static function valid(string $url): bool
    {
        if (strlen($url) > 400 || preg_match('/\A[\x21-\x7E]+\z/', $url) !== 1 || !str_starts_with($url, 'https://')) {
            return false;
        }

        $parts = parse_url($url);
        if (!is_array($parts)
            || isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)
        ) {
            return false;
        }

        $host = (string) ($parts['host'] ?? '');

        return strlen($host) <= 253
            && preg_match('/\A(?:[a-z0-9](?:[a-z0-9\-]{0,61}[a-z0-9])?\.)+[a-z]{2,63}\z/i', $host) === 1;
    }

    /** 記錄排程的執行時間。 */
    public static function mark(StateStore $state, int $now): void
    {
        $state->put(self::RUN_STATE, (string) $now, $now);
    }

    /** 排程最後執行的時間；尚無紀錄時回傳 null。 */
    public static function lastRun(StateStore $state): ?int
    {
        $value = $state->get(self::RUN_STATE);

        return $value !== null && preg_match('/\A[1-9][0-9]{0,11}\z/', $value) === 1 ? (int) $value : null;
    }

    /**
     * 最近一次心跳的時間與結果；尚無紀錄時回傳 null。
     *
     * @return array{at: int, ok: bool}|null
     */
    public static function lastBeat(StateStore $state): ?array
    {
        foreach ($state->recent(self::BEAT_STATE, 1) as $record) {
            if ($record['name'] === self::BEAT_STATE) {
                return ['at' => $record['updatedAt'], 'ok' => $record['value'] === self::OK];
            }
        }

        return null;
    }

    /**
     * 連線至心跳網址。距上次心跳未達最短間隔時不連線。
     *
     * @return bool|null 對方是否回覆成功；未連線時為 null
     */
    public function beat(int $now): ?bool
    {
        $last = self::lastBeat($this->state);
        if ($last !== null && $last['at'] <= $now && $now - $last['at'] < self::MIN_INTERVAL) {
            return null;
        }

        try {
            $response = $this->http->get($this->url);
            $ok = $response['status'] >= 200 && $response['status'] < 300;
        } catch (\Throwable) {
            $ok = false;
        }

        $this->state->put(self::BEAT_STATE, $ok ? self::OK : self::FAILED, $now);

        return $ok;
    }
}
