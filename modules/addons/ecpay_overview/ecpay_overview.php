<?php

/**
 * 綠界 ECPay 總覽（WHMCS addon 模組）。
 *
 * 於後台顯示綠界金流模組的交易統計、設定狀態、電子發票統計、每日對帳進度與近期的通知紀錄，並可匯出交易紀錄。
 * 啟用後另於後台首頁加入摘要 widget（hooks.php、widget.php），並可由排程寄送每日摘要。
 * 需先上傳金流模組（modules/gateways/ecpay/）。
 *
 * @see https://developers.whmcs.com/addon-modules/
 */

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

/**
 * 載入金流模組的程式。
 *
 * @return bool 金流模組的檔案不存在時回傳 false
 */
function ecpay_overview_load()
{
    $bootstrap = dirname(__DIR__, 2) . '/gateways/ecpay/bootstrap.php';
    if (!is_file($bootstrap)) {
        return false;
    }

    require_once $bootstrap;

    return true;
}

function ecpay_overview_config()
{
    // 文字依「後台語言」設定產生；無法載入金流模組時使用下方的內容。
    $config = ecpay_overview_load() ? \WhmcsEcpay\Entry::overviewConfig() : null;
    if (is_array($config)) {
        return $config;
    }

    return [
        'name' => '綠界 ECPay 總覽',
        'description' => '顯示綠界金流模組的交易統計、設定狀態、電子發票統計、每日對帳進度與近期的異常事件，並可匯出交易紀錄；另於後台首頁加入摘要 widget，並可寄送每日摘要。',
        'version' => '1.0',
        'author' => 'Kevin28576',
        'language' => 'chinese',
        'fields' => [
            'Digest' => [
                'FriendlyName' => '每日摘要信',
                'Type' => 'dropdown',
                'Options' => '不寄送,每日寄送,僅於有待處理事項時寄送',
                'Default' => '不寄送',
                'Description' => '每日寄送一封摘要給接收系統通知的管理員：近 24 小時的入帳、異常事件、對帳差異與電子發票的待辦筆數。'
                    . '待處理事項為退款待確認、異常事件、對帳差異，以及開立失敗或待處理的發票。寄送失敗時當日不重試。',
            ],
            'DigestHour' => [
                'FriendlyName' => '摘要的寄送時刻',
                'Type' => 'text',
                'Size' => '3',
                'Default' => '8',
                'Description' => '0～23，臺灣時間。於此時刻之後第一次執行的 WHMCS 排程寄送；未填寫或格式不符時為 8。',
            ],
        ],
    ];
}

function ecpay_overview_activate()
{
    return [
        'status' => 'success',
        'description' => '已啟用。請於「Addons」選單開啟「綠界 ECPay 總覽」。',
    ];
}

function ecpay_overview_deactivate()
{
    $result = ecpay_overview_load() ? \WhmcsEcpay\Entry::overviewDeactivate() : null;
    if (is_array($result)) {
        return $result;
    }

    return [
        'status' => 'success',
        'description' => '已停用。金流模組的資料表不受影響。',
    ];
}

function ecpay_overview_output($vars)
{
    if (!ecpay_overview_load()) {
        echo '<div class="alert alert-warning">找不到綠界金流模組的檔案（modules/gateways/ecpay/），請先上傳金流模組。</div>';

        return;
    }

    // 網址要求匯出時送出 CSV 並結束執行。
    \WhmcsEcpay\Entry::overviewExport();

    echo \WhmcsEcpay\Entry::overview($vars);
}
