<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 設定頁的金鑰驗證：以已儲存的特店編號與金鑰向綠界查詢一筆不存在的訂單。
 *
 * 結果依特店編號、環境與金鑰暫存，同一組設定在暫存期間內不重複查詢。
 * 測試模式使用綠界公開的測試金鑰，不檢查。
 */
final class KeyCheck
{
    /** 綠界接受此特店編號與金鑰 */
    public const VALID = 'valid';
    /** 檢查碼不符：HashKey 或 HashIV 不正確 */
    public const BAD_KEY = 'key';
    /** 綠界查無此特店編號 */
    public const BAD_MERCHANT = 'merchant';
    /** 無法連線或回應無法判讀 */
    public const UNKNOWN = 'unknown';

    public const STATE_PREFIX = 'keycheck:';

    /** 驗證通過的結果保留時間（秒）。 */
    public const VALID_SECONDS = 86400;

    /** 未通過或無法確認時，再次查詢前的間隔（秒）。 */
    public const RETRY_SECONDS = 300;

    private const STATUSES = [self::VALID, self::BAD_KEY, self::BAD_MERCHANT, self::UNKNOWN];

    public function __construct(
        private readonly StateStore $state,
        private readonly EcpayApi $api,
    ) {
    }

    /**
     * 設定頁的進入點。僅於管理員後台執行；模組未設定、測試模式或無法讀取設定時回傳 null。
     *
     * @return array{ok: bool, line: string}|null
     */
    public static function forConfigPage(PaymentMethod $method, int $now): ?array
    {
        if (!defined('ADMINAREA') && empty($_SESSION['adminid'])) {
            return null;
        }
        if (!function_exists('getGatewayVariables') || !function_exists('curl_init')) {
            return null;
        }

        $params = getGatewayVariables($method->module());
        if (!is_array($params)) {
            return null;
        }

        $check = new self(StateStore::fromWhmcs(), new EcpayApi(new CurlHttpClient()));
        $status = $check->status(Settings::fromParams($method, $params), $now);

        return $status === null ? null : self::describe($status);
    }

    /**
     * @return string|null 不需檢查時為 null
     */
    public function status(Settings $settings, int $now): ?string
    {
        if ($settings->testMode || !$settings->isConfigured()) {
            return null;
        }

        $name = self::STATE_PREFIX . substr(hash_hmac(
            'sha256',
            $settings->merchantId . '|' . $settings->apiHost(),
            $settings->hashKey . '|' . $settings->hashIv
        ), 0, 40);

        $cached = $this->cached($name, $now);
        if ($cached !== null) {
            return $cached;
        }

        try {
            $status = $this->api->credentialStatus($settings, $now);
        } catch (\Throwable) {
            $status = self::UNKNOWN;
        }

        try {
            $this->state->put($name, $status . '|' . $now, $now);
        } catch (\Throwable) {
            // 無法暫存時下次重新查詢
        }

        return $status;
    }

    /**
     * @return array{ok: bool, line: string}
     */
    public static function describe(string $status): array
    {
        return match ($status) {
            self::VALID => ['ok' => true, 'line' => AdminText::t('金鑰驗證：通過')],
            self::BAD_KEY => ['ok' => false, 'line' => AdminText::t('金鑰驗證：未通過，HashKey 或 HashIV 與綠界的紀錄不符')],
            self::BAD_MERCHANT => ['ok' => false, 'line' => AdminText::t('金鑰驗證：未通過，綠界查無此特店編號')],
            default => ['ok' => true, 'line' => AdminText::t('金鑰驗證：無法連線至綠界，尚未確認')],
        };
    }

    private function cached(string $name, int $now): ?string
    {
        $value = $this->state->get($name);
        if ($value === null) {
            return null;
        }

        $parts = explode('|', $value, 2);
        if (!in_array($parts[0], self::STATUSES, true) || !ctype_digit($parts[1] ?? '')) {
            return null;
        }

        $age = $now - (int) $parts[1];
        $keep = $parts[0] === self::VALID ? self::VALID_SECONDS : self::RETRY_SECONDS;

        return $age >= 0 && $age < $keep ? $parts[0] : null;
    }
}
