<?php

/**
 * 綠界 ECPay 電子發票（WHMCS addon 模組）。
 *
 * 帳單付款後向綠界開立 B2C 電子發票，並於後台查詢、列印、作廢、折讓與註銷重開；
 * 客戶中心可顯示客戶名下的發票，並由客戶選擇發票的開立方式。
 * 需先上傳金流模組的程式（modules/gateways/ecpay/），不需啟用任何付款方式。
 *
 * @see https://developers.whmcs.com/addon-modules/
 * @see https://developers.whmcs.com/addon-modules/client-area-output/
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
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

function ecpay_invoice_config()
{
    if (!ecpay_invoice_load()) {
        return [
            'name' => '綠界 ECPay 電子發票',
            'description' => '找不到綠界金流模組的檔案（modules/gateways/ecpay/），請先上傳金流模組。',
            'version' => '1.0',
            'author' => 'Kevin28576',
            'language' => 'chinese',
            'fields' => [],
        ];
    }

    return \WhmcsEcpay\Entry::invoiceConfig();
}

function ecpay_invoice_activate()
{
    if (!ecpay_invoice_load()) {
        return [
            'status' => 'error',
            'description' => '找不到綠界金流模組的檔案（modules/gateways/ecpay/），請先上傳金流模組。',
        ];
    }

    return \WhmcsEcpay\Entry::invoiceActivate();
}

function ecpay_invoice_deactivate()
{
    $result = ecpay_invoice_load() ? \WhmcsEcpay\Entry::invoiceDeactivate() : null;
    if (is_array($result)) {
        return $result;
    }

    return [
        'status' => 'success',
        'description' => '已停用。發票紀錄表（mod_ecpay_invoices、mod_ecpay_invoice_allowances）予以保留。',
    ];
}

function ecpay_invoice_output($vars)
{
    if (!ecpay_invoice_load()) {
        echo '<div class="errorbox">找不到綠界金流模組的檔案（modules/gateways/ecpay/），請先上傳金流模組。</div>';

        return;
    }

    // 網址要求匯出時送出 CSV 並結束執行。
    \WhmcsEcpay\Entry::invoiceExport($vars);

    echo \WhmcsEcpay\Entry::invoiceOutput($vars);
}

function ecpay_invoice_clientarea($vars)
{
    if (!ecpay_invoice_load()) {
        return [
            'pagetitle' => 'E-Invoices',
            'breadcrumb' => ['index.php?m=ecpay_invoice' => 'E-Invoices'],
            'templatefile' => 'invoices',
            'requirelogin' => true,
            'vars' => [
                'ecpayTitle' => 'E-Invoices',
                'ecpayInvoices' => [],
                'ecpayText' => ['empty' => ''],
                'ecpayListed' => true,
                'ecpayChoice' => null,
                'ecpayChoiceForm' => '',
                'ecpayChoiceMoved' => null,
            ],
        ];
    }

    return \WhmcsEcpay\Entry::invoiceClientArea();
}
