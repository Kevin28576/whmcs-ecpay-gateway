<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_all_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_all');
}

function ecpay_all_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_all');
}

function ecpay_all_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_all', $params);
}

function ecpay_all_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_all', $params);
}

function ecpay_all_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_all', $params);
}
