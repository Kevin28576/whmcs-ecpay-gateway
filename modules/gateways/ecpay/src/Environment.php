<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 設定頁顯示的環境檢查：PHP 擴充、模組檔案與交易紀錄表。
 * 僅讀取狀態，不建立資料表、不變更任何設定。
 */
final class Environment
{
    public const HOOK_PATH = '/includes/hooks/ecpay.php';

    /**
     * @param string|null     $root  WHMCS 安裝目錄，預設由模組位置推算
     * @param TradeStore|null $store 預設使用 WHMCS 的資料庫連線
     *
     * @return array{ok: bool, lines: list<string>}
     */
    public static function report(PaymentMethod $method, ?string $root = null, ?TradeStore $store = null): array
    {
        $root = rtrim($root ?? self::rootDir(), '/\\');
        $problems = 0;
        $lines = ['PHP ' . PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION . '.' . PHP_RELEASE_VERSION];

        if (function_exists('curl_init')) {
            $lines[] = AdminText::t('cURL 擴充：可用');
        } else {
            $problems++;
            $lines[] = AdminText::t('cURL 擴充：未安裝，後台退款、交易資訊與排程查詢無法連線至綠界');
        }

        if ($method === PaymentMethod::Cvs) {
            if (function_exists('openssl_encrypt')) {
                $lines[] = AdminText::t('OpenSSL 擴充：可用');
            } else {
                $problems++;
                $lines[] = AdminText::t('OpenSSL 擴充：未安裝，無法取得超商條碼');
            }
        }

        $missing = [];
        foreach (Gateway::notifyPaths($method) as $path) {
            if (!is_file($root . $path)) {
                $missing[] = ltrim($path, '/');
            }
        }
        if ($missing === []) {
            $lines[] = AdminText::t('通知端點檔案：已上傳');
        } else {
            $problems++;
            $lines[] = AdminText::t('通知端點檔案：缺少 %s', implode(AdminText::t('、'), $missing));
        }

        if (is_file($root . self::HOOK_PATH)) {
            $lines[] = AdminText::t('hook 檔案：已上傳');
        } else {
            $problems++;
            $lines[] = AdminText::t(
                'hook 檔案：未上傳 %s，排程查詢、繳費期限提醒、每日對帳、交易紀錄清理與後台帳單頁的交易紀錄不會執行',
                ltrim(self::HOOK_PATH, '/')
            );
        }

        try {
            $state = ($store ?? TradeStore::fromWhmcs())->tableState();
        } catch (\Throwable) {
            $state = '';
        }
        $lines[] = match ($state) {
            'current' => AdminText::t('交易紀錄表：已建立'),
            'outdated' => AdminText::t('交易紀錄表：為較早版本的結構，將於下一筆交易時自動更新'),
            'missing' => AdminText::t('交易紀錄表：尚未建立，將於第一筆交易時自動建立'),
            default => AdminText::t('交易紀錄表：無法檢查'),
        };

        return ['ok' => $problems === 0, 'lines' => $lines];
    }

    private static function rootDir(): string
    {
        return defined('ROOTDIR') ? (string) constant('ROOTDIR') : dirname(__DIR__, 4);
    }
}
