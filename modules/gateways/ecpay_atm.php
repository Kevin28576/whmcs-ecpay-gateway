<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_atm_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_atm');
}

function ecpay_atm_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_atm');
}

function ecpay_atm_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_atm', $params);
}

function ecpay_atm_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_atm', $params);
}

function ecpay_atm_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_atm', $params);
}
