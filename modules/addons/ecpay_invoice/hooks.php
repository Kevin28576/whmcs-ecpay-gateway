<?php

/**
 * 綠界 ECPay 電子發票 addon 模組的 WHMCS hook。
 *
 * - InvoicePaid：帳單付款後排入待開立。
 * - AfterCronJob：每次排程執行時開立待開立的發票。
 * - AdminInvoicesControlsOutput：於後台帳單頁顯示該帳單的發票狀態。
 * - ClientAreaPageViewInvoice：提供客戶中心帳單頁樣板可用的發票資料（{$ecpayInvoice}）
 *   與目前的開立方式（{$ecpayInvoiceChoice}）。
 * - ClientAreaPageProfile、ClientAreaPage：表單的位置為帳戶資料頁時，
 *   提供開立方式表單的 HTML（{$ecpayChoiceForm}）。
 * - ClientAreaPrimaryNavbar：於客戶中心的 Billing 選單加入發票列表頁。
 * - PreDeleteClient：刪除客戶前，刪除該客戶儲存的發票開立方式，並清除發票紀錄的買方欄位。
 *
 * @see https://developers.whmcs.com/addon-modules/hooks/
 * @see https://developers.whmcs.com/hooks-reference/client-area-interface/
 * @see https://developers.whmcs.com/themes/navigation/
 * @see https://developers.whmcs.com/hooks-reference/invoices-and-quotes/
 * @see https://developers.whmcs.com/hooks-reference/cron/
 * @see https://developers.whmcs.com/hooks-reference/client/
 */

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

if (!function_exists('ecpay_invoice_load')) {
    /**
     * 載入金流模組的程式。
     *
     * @return bool 金流模組的檔案不存在時回傳 false
     */
    function ecpay_invoice_load()
    {
        $bootstrap = dirname(__DIR__, 2) . '/gateways/ecpay/bootstrap.php';
        if (!is_file($bootstrap)) {
            return false;
        }

        require_once $bootstrap;

        return true;
    }
}

if (!function_exists('ecpay_invoice_hook')) {
    /**
     * 執行 hook；發生錯誤時記錄於 Activity Log，不影響 WHMCS 的流程。
     *
     * @param string $hook
     * @param mixed  $vars
     *
     * @return string|array
     */
    function ecpay_invoice_hook($hook, $vars)
    {
        try {
            if (ecpay_invoice_load()) {
                return \WhmcsEcpay\Entry::invoiceHook($hook, $vars);
            }
        } catch (\Throwable $e) {
            if (function_exists('logActivity')) {
                logActivity('ECPay invoice (' . $hook . '): ' . get_class($e));
            }
        }

        return '';
    }
}

if (!function_exists('ecpay_invoice_profile')) {
    /**
     * 帳戶資料頁的樣板變數。同一請求僅產生一次，儲存結果因此只取用一次。
     *
     * @param mixed $vars
     *
     * @return array
     */
    function ecpay_invoice_profile($vars)
    {
        static $result = null;
        if ($result === null) {
            $result = ecpay_invoice_hook('ClientAreaPageProfile', $vars);
            $result = is_array($result) ? $result : [];
        }

        return $result;
    }
}

// Addon Modules 設定頁：頁面讀取設定前，將已儲存的下拉選項對齊目前的後台語言。
if (defined('ADMINAREA') && isset($_SERVER['SCRIPT_NAME']) && basename((string) $_SERVER['SCRIPT_NAME']) === 'configaddonmods.php') {
    try {
        if (ecpay_invoice_load()) {
            \WhmcsEcpay\Entry::alignAddonOptions('ecpay_invoice');
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('ECPay invoice (options): ' . get_class($e));
        }
    }
}

add_hook('InvoicePaid', 1, function ($vars) {
    ecpay_invoice_hook('InvoicePaid', $vars);
});

add_hook('AfterCronJob', 1, function () {
    ecpay_invoice_hook('AfterCronJob', []);
});

add_hook('AdminInvoicesControlsOutput', 1, function ($vars) {
    return ecpay_invoice_hook('AdminInvoicesControlsOutput', $vars);
});

add_hook('ClientAreaPageViewInvoice', 1, function ($vars) {
    $result = ecpay_invoice_hook('ClientAreaPageViewInvoice', $vars);

    return is_array($result) ? $result : [];
});

add_hook('ClientAreaPageProfile', 1, function ($vars) {
    return ecpay_invoice_profile($vars);
});

// 帳戶資料頁（clientarea.php?action=details）亦經由 ClientAreaPage 提供相同的變數。
add_hook('ClientAreaPage', 1, function ($vars) {
    if (
        isset($_SERVER['SCRIPT_NAME'], $_GET['action'])
        && basename((string) $_SERVER['SCRIPT_NAME']) === 'clientarea.php'
        && $_GET['action'] === 'details'
    ) {
        return ecpay_invoice_profile($vars);
    }

    return [];
});

add_hook('PreDeleteClient', 1, function ($vars) {
    ecpay_invoice_hook('PreDeleteClient', $vars);
});

add_hook('ClientAreaPrimaryNavbar', 1, function ($primaryNavbar) {
    try {
        if (!is_object($primaryNavbar) || !method_exists($primaryNavbar, 'getChild')) {
            return;
        }

        // Billing 選單僅於客戶登入後存在。
        $billing = $primaryNavbar->getChild('Billing');
        if (!is_object($billing) || !ecpay_invoice_load()) {
            return;
        }

        $item = \WhmcsEcpay\Entry::invoiceClientMenu();
        if (is_array($item)) {
            $billing->addChild('ECPay E-Invoices', [
                'label' => $item['label'],
                'uri' => $item['uri'],
                'order' => 45,
            ]);
        }
    } catch (\Throwable $e) {
        if (function_exists('logActivity')) {
            logActivity('ECPay invoice (ClientAreaPrimaryNavbar): ' . get_class($e));
        }
    }
});
