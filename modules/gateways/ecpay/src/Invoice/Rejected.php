<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 資料不符開立條件，未向綠界送出請求。訊息顯示給管理員。
 */
final class Rejected extends \RuntimeException
{
}
