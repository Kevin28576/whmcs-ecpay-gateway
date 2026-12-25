<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_weixin_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_weixin');
}

function ecpay_weixin_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_weixin');
}

function ecpay_weixin_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_weixin', $params);
}

function ecpay_weixin_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_weixin', $params);
}

function ecpay_weixin_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_weixin', $params);
}
