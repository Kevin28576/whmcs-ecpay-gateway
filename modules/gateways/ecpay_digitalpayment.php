<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_digitalpayment_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_digitalpayment');
}

function ecpay_digitalpayment_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_digitalpayment');
}

function ecpay_digitalpayment_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_digitalpayment', $params);
}

function ecpay_digitalpayment_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_digitalpayment', $params);
}

function ecpay_digitalpayment_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_digitalpayment', $params);
}
