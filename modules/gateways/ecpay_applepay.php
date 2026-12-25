<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_applepay_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_applepay');
}

function ecpay_applepay_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_applepay');
}

function ecpay_applepay_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_applepay', $params);
}

function ecpay_applepay_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_applepay', $params);
}

function ecpay_applepay_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_applepay', $params);
}
