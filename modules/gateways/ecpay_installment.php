<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_installment_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_installment');
}

function ecpay_installment_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_installment');
}

function ecpay_installment_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_installment', $params);
}

function ecpay_installment_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_installment', $params);
}

function ecpay_installment_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_installment', $params);
}
