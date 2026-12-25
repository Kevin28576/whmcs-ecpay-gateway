<?php

// 繳費信件中的超商條碼圖片

// 暫存載入 WHMCS 期間的輸出，回應內容只能是圖片。
ob_start();

require_once __DIR__ . '/../../../init.php';
require_once __DIR__ . '/../ecpay/bootstrap.php';

\WhmcsEcpay\Entry::barcodeImage();
