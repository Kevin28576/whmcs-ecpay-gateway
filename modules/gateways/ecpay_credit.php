<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_credit_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_credit');
}

function ecpay_credit_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_credit');
}

function ecpay_credit_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_credit', $params);
}

function ecpay_credit_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_credit', $params);
}

function ecpay_credit_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_credit', $params);
}
