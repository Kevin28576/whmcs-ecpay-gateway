<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 新版本提醒：每日向 GitHub 查詢一次最新的發布版本，結果顯示於總覽頁。
 *
 * 由總覽 addon 模組的設定啟用，預設不連線。請求僅含儲存庫名稱，不含站台、特店或交易資料。
 * 回應僅取版本號，發布頁的網址由版本號組成，不使用回應中的網址。
 *
 * @see https://docs.github.com/en/rest/releases/releases#get-the-latest-release
 */
final class UpdateCheck
{
    /** 本模組的版本。 */
    public const VERSION = '1.0.3';

    public const REPOSITORY = 'Kevin28576/whmcs-ecpay-gateway';

    public const SETTING = 'UpdateCheck';

    public const STATE = 'update';

    /** 兩次查詢的最短間隔（秒）。 */
    private const INTERVAL = 86400;

    private const CONNECT_TIMEOUT = 3;
    private const TIMEOUT = 5;

    public function __construct(
        private readonly StateStore $state,
        private readonly HttpClient $http,
    ) {
    }

    /** 設定是否啟用。 */
    public static function enabled(mixed $value): bool
    {
        return is_scalar($value) && in_array(strtolower(trim((string) $value)), ['on', 'yes', '1', 'true'], true);
    }

    /** 排程進入點：設定啟用且距上次查詢已達間隔時查詢一次。 */
    public static function runFromWhmcs(int $now): void
    {
        if (!self::enabled(Digest::values()[self::SETTING] ?? null)) {
            return;
        }

        (new self(StateStore::fromWhmcs(), new CurlHttpClient(self::CONNECT_TIMEOUT, self::TIMEOUT)))->run($now);
    }

    /**
     * @return bool 是否已向 GitHub 查詢
     */
    public function run(int $now): bool
    {
        $saved = $this->saved();
        if ($saved !== null && $now - $saved['at'] < self::INTERVAL) {
            return false;
        }

        // 先記錄查詢時間，查詢失敗時於下一個間隔再試。
        $version = $saved['version'] ?? '';
        $this->remember($version, $now);

        try {
            $response = $this->http->get('https://api.github.com/repos/' . self::REPOSITORY . '/releases/latest');
        } catch (ApiException) {
            return true;
        }

        if ($response['status'] === 200) {
            $data = json_decode($response['body'], true);
            $found = self::version(is_array($data) ? ($data['tag_name'] ?? null) : null);
            if ($found !== null && $found !== $version) {
                $this->remember($found, $now);
            }
        }

        return true;
    }

    /** 已知的最新版本高於目前版本時回傳該版本號，否則為 null。 */
    public function newer(): ?string
    {
        $saved = $this->saved();

        return $saved !== null && $saved['version'] !== '' && version_compare($saved['version'], self::VERSION, '>')
            ? $saved['version']
            : null;
    }

    /** 發布頁的網址。 */
    public static function releaseUrl(string $version): string
    {
        return 'https://github.com/' . self::REPOSITORY . '/releases/tag/v' . $version;
    }

    /** 標籤名稱中的版本號（x.y.z，可帶前綴 v）；格式不符時為 null。 */
    public static function version(mixed $tag): ?string
    {
        return is_string($tag) && preg_match('/\Av?([0-9]{1,4}\.[0-9]{1,4}\.[0-9]{1,4})\z/', trim($tag), $match) === 1
            ? $match[1]
            : null;
    }

    /**
     * @return array{version: string, at: int}|null
     */
    private function saved(): ?array
    {
        $saved = json_decode((string) $this->state->get(self::STATE), true);
        if (!is_array($saved) || !is_int($saved['at'] ?? null)) {
            return null;
        }

        return ['version' => self::version($saved['version'] ?? null) ?? '', 'at' => $saved['at']];
    }

    private function remember(string $version, int $now): void
    {
        $this->state->put(
            self::STATE,
            json_encode(['version' => $version, 'at' => $now], JSON_THROW_ON_ERROR),
            $now
        );
    }
}
