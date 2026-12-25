<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_cvs_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_cvs');
}

function ecpay_cvs_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_cvs');
}

function ecpay_cvs_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_cvs', $params);
}

function ecpay_cvs_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_cvs', $params);
}

function ecpay_cvs_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_cvs', $params);
}
