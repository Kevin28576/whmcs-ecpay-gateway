<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_gwpay_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_gwpay');
}

function ecpay_gwpay_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_gwpay');
}

function ecpay_gwpay_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_gwpay', $params);
}

function ecpay_gwpay_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_gwpay', $params);
}

function ecpay_gwpay_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_gwpay', $params);
}
