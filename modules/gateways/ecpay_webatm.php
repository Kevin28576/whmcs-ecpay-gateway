<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_webatm_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_webatm');
}

function ecpay_webatm_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_webatm');
}

function ecpay_webatm_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_webatm', $params);
}

function ecpay_webatm_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_webatm', $params);
}

function ecpay_webatm_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_webatm', $params);
}
