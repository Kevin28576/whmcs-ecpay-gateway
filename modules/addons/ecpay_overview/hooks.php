<?php

/**
 * 綠界 ECPay 總覽 addon 模組的 WHMCS hook。
 *
 * - AdminHomeWidgets：於後台首頁加入摘要 widget。
 * - AfterCronJob：依設定寄送每日摘要。
 *
 * @see https://developers.whmcs.com/addon-modules/hooks/
 * @see https://developers.whmcs.com/addon-modules/admin-dashboard-widgets/
 * @see https://developers.whmcs.com/hooks-reference/cron/
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

// Addon Modules 設定頁：頁面讀取設定前，將已儲存的下拉選項對齊目前的後台語言。
if (defined('ADMINAREA') && isset($_SERVER['SCRIPT_NAME']) && basename((string) $_SERVER['SCRIPT_NAME']) === 'configaddonmods.php') {
    try {
        $bootstrap = dirname(__DIR__, 2) . '/gateways/ecpay/bootstrap.php';
        if (is_file($bootstrap)) {
            require_once $bootstrap;
            \WhmcsEcpay\Entry::alignAddonOptions('ecpay_overview');
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('ECPay overview (options): ' . get_class($e));
        }
    }
}

add_hook('AdminHomeWidgets', 1, function () {
    if (!class_exists('\WHMCS\Module\AbstractWidget')) {
        return null;
    }

    require_once __DIR__ . '/widget.php';

    return new EcpayOverviewWidget();
});

add_hook('AfterCronJob', 1, function () {
    try {
        $bootstrap = dirname(__DIR__, 2) . '/gateways/ecpay/bootstrap.php';
        if (is_file($bootstrap)) {
            require_once $bootstrap;
            \WhmcsEcpay\Entry::overviewCron();
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('ECPay overview (AfterCronJob): ' . get_class($e));
        }
    }
});
