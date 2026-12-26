<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 通知端點的進入點：載入模組設定，交由 CallbackHandler 處理並輸出回應。
 */
final class Callback
{
    /** 最近一次完成處理的通知，依付款方式記錄於 mod_ecpay_state。 */
    public const STATE_PREFIX = 'notified:';

    public static function run(string $module, string $kind, string $rawBody): never
    {
        // 連線中斷時仍須完成入帳。
        ignore_user_abort(true);

        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            self::respond('0|Method Not Allowed');
        }

        try {
            $method = PaymentMethod::fromModule($module);

            $params = getGatewayVariables($module);
            if (!is_array($params) || empty($params['type'])) {
                self::respond('0|Module Not Activated');
            }

            $settings = Settings::fromParams($method, $params);
            $handler = new CallbackHandler(
                $settings,
                TradeStore::fromWhmcs(),
                new WhmcsLedger($module, (string) ($params['name'] ?? $module)),
                new WhmcsMailer(),
                Alerts::forSettings($settings),
                StateStore::fromWhmcs()
            );

            // 以連線來源位址為準，不採用轉送標頭。
            $remoteAddr = (string) ($_SERVER['REMOTE_ADDR'] ?? '');

            $reply = $handler->handle($kind, $rawBody, time(), $remoteAddr);
            if ($reply === CallbackHandler::ACK) {
                self::remember($module, $kind);
            }

            self::respond($reply);
        } catch (\Throwable) {
            self::respond('0|Error');
        }
    }

    /** 記錄通知的時間，供後台總覽頁顯示。寫入失敗不影響回應。 */
    private static function remember(string $module, string $kind): void
    {
        try {
            StateStore::fromWhmcs()->put(self::STATE_PREFIX . $module, $kind, time());
        } catch (\Throwable) {
            // 僅供顯示
        }
    }

    /**
     * 輸出回應。固定使用 HTTP 200，綠界依內容是否為 1|OK 判斷；
     * 連續的 4xx 回應可能使主機防護封鎖來源 IP。
     */
    public static function respond(string $body): never
    {
        // 清除載入期間的輸出；遇到無法移除的緩衝區即停止。
        for ($i = ob_get_level(); $i > 0; $i--) {
            if (!@ob_end_clean()) {
                break;
            }
        }

        if (!headers_sent()) {
            http_response_code(200);
            header('Content-Type: text/plain; charset=utf-8');
            header('Cache-Control: no-store');
        }

        echo $body;
        exit;
    }
}
