<?php

if (!defined('WHMCS')) {
    die('This file cannot be accessed directly');
}

require_once __DIR__ . '/ecpay/bootstrap.php';

function ecpay_barcode_MetaData()
{
    return \WhmcsEcpay\Entry::metaData('ecpay_barcode');
}

function ecpay_barcode_config()
{
    return \WhmcsEcpay\Entry::config('ecpay_barcode');
}

function ecpay_barcode_link($params)
{
    return \WhmcsEcpay\Entry::link('ecpay_barcode', $params);
}

function ecpay_barcode_refund($params)
{
    return \WhmcsEcpay\Entry::refund('ecpay_barcode', $params);
}

function ecpay_barcode_TransactionInformation(array $params = []): \WHMCS\Billing\Payment\Transaction\Information
{
    return \WhmcsEcpay\Entry::transactionInformation('ecpay_barcode', $params);
}
