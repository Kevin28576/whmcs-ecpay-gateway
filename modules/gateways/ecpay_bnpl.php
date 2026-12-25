<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_bnpl_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_bnpl');
}

function ecpay_bnpl_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_bnpl');
}

function ecpay_bnpl_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_bnpl', $params);
}

function ecpay_bnpl_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_bnpl', $params);
}

function ecpay_bnpl_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_bnpl', $params);
}
