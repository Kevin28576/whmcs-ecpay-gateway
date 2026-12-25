<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_twqr_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_twqr');
}

function ecpay_twqr_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_twqr');
}

function ecpay_twqr_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_twqr', $params);
}

function ecpay_twqr_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_twqr', $params);
}

function ecpay_twqr_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_twqr', $params);
}
