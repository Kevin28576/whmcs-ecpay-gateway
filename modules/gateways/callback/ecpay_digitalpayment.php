<?php

// 付款結果通知（ReturnURL）

// 載入 WHMCS 之前先讀取原始請求內容。
$ecpayRawBody = (string) file_get_contents('php://input');

// 暫存載入 WHMCS 期間的輸出，回應內容只能是 1|OK。
ob_start();

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../../../includes/gatewayfunctions.php';
require_once __DIR__ . '/../../../includes/invoicefunctions.php';
require_once __DIR__ . '/../ecpay/bootstrap.php';

\WhmcsEcpay\Entry::notifyPayment('ecpay_digitalpayment', $ecpayRawBody);
