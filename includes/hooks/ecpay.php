<?php

/**
 * 綠界 ECPay 金流模組的 WHMCS hook。
 *
 * - AfterCronJob：每次排程執行時，查詢漏接通知的訂單、寄送繳費期限提醒並執行每日對帳。
 * - AdminInvoicesControlsOutput：於後台帳單頁顯示該帳單的綠界交易紀錄。
 * - PreDeleteClient：刪除客戶前，清除其交易紀錄中的繳費資訊與付款明細。
 *
 * 安裝時將本檔上傳至 WHMCS 的 includes/hooks/。
 *
 * @see https://developers.whmcs.com/hooks/
 * @see https://developers.whmcs.com/hooks-reference/cron/
 * @see https://developers.whmcs.com/hooks-reference/output/
 * @see https://developers.whmcs.com/hooks-reference/client/#predeleteclient
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

if (!function_exists('ecpay_hook_load')) {
    /**
     * 載入模組與所需的 WHMCS 函式。
     *
     * @return bool 模組檔案不存在或 WHMCS 函式無法載入時回傳 false
     */
    function ecpay_hook_load()
    {
        $root = defined('ROOTDIR') ? ROOTDIR : dirname(__DIR__, 2);
        $bootstrap = $root . '/modules/gateways/ecpay/bootstrap.php';
        if (!is_file($bootstrap)) {
            return false;
        }

        $needed = [
            'getGatewayVariables' => $root . '/includes/gatewayfunctions.php',
            'addInvoicePayment' => $root . '/includes/invoicefunctions.php',
        ];
        foreach ($needed as $function => $file) {
            if (function_exists($function)) {
                continue;
            }
            if (!is_file($file)) {
                return false;
            }
            require_once $file;
        }

        require_once $bootstrap;

        return true;
    }
}

add_hook('AfterCronJob', 1, function () {
    try {
        if (ecpay_hook_load()) {
            \WhmcsEcpay\Entry::reconcile(time());
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('ECPay cron: ' . get_class($e));
        }
    }
});

add_hook('AdminInvoicesControlsOutput', 1, function ($vars) {
    try {
        if (ecpay_hook_load()) {
            return \WhmcsEcpay\Entry::adminInvoice($vars);
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('ECPay admin panel: ' . get_class($e));
        }
    }

    return '';
});

add_hook('PreDeleteClient', 1, function ($vars) {
    try {
        if (ecpay_hook_load()) {
            \WhmcsEcpay\Entry::clientDeleted($vars);
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('ECPay client deletion: ' . get_class($e));
        }
    }
});
