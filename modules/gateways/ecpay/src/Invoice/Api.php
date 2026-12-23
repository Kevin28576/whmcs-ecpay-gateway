<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminText;
use WhmcsEcpay\Aes;
use WhmcsEcpay\ApiException;
use WhmcsEcpay\HttpClient;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 綠界 B2C 電子發票 API。
 *
 * 請求與回應的 Data 欄位以 AES 加密。TransCode 為 1 表示綠界已接收請求，
 * 實際結果以解密後的 RtnCode 為準。
 *
 * @see https://developers.ecpay.com.tw/7854/
 * @see https://developers.ecpay.com.tw/7958/
 */
final class Api
{
    public const ISSUE = '/B2CInvoice/Issue';
    public const GET_ISSUE = '/B2CInvoice/GetIssue';
    public const INVALID = '/B2CInvoice/Invalid';
    public const ALLOWANCE = '/B2CInvoice/Allowance';
    public const ALLOWANCE_INVALID = '/B2CInvoice/AllowanceInvalid';
    public const GET_ALLOWANCE_LIST = '/B2CInvoice/GetAllowanceList';
    public const ALLOWANCE_ONLINE = '/B2CInvoice/AllowanceByCollegiate';
    public const ALLOWANCE_ONLINE_INVALID = '/B2CInvoice/AllowanceInvalidByCollegiate';
    public const VOID_REISSUE = '/B2CInvoice/VoidWithReIssue';
    public const INVOICE_PRINT = '/B2CInvoice/InvoicePrint';
    public const INVOICE_NOTIFY = '/B2CInvoice/InvoiceNotify';
    public const CHECK_BARCODE = '/B2CInvoice/CheckBarcode';
    public const CHECK_LOVE_CODE = '/B2CInvoice/CheckLoveCode';
    public const GET_WORD_SETTING = '/B2CInvoice/GetInvoiceWordSetting';

    /** TransCode：Data 無法解密，通常為 HashKey 或 HashIV 不符。 */
    private const TRANS_DECRYPT_FAILED = 110;

    public function __construct(private readonly HttpClient $http)
    {
    }

    /**
     * @param array<string, mixed> $data 請求內容，不含 MerchantID
     *
     * @return array<string, mixed> 解密後的回應內容，RtnCode 為整數
     *
     * @throws ApiException 連不上、逾時、綠界未接收請求，或回應無法解讀
     */
    public function call(Config $config, string $path, array $data, int $now): array
    {
        $cipher = Aes::encrypt(['MerchantID' => $config->merchantId] + $data, $config->hashKey, $config->hashIv);
        $body = $cipher === null ? false : json_encode([
            'MerchantID' => $config->merchantId,
            'RqHeader' => ['Timestamp' => $now],
            'Data' => $cipher,
        ]);
        if ($body === false) {
            throw new ApiException(AdminText::t('無法加密請求內容，請確認主機已安裝 openssl 擴充，且 HashKey、HashIV 各為 16 碼。'), notSent: true);
        }

        $response = $this->http->postJson($config->host() . $path, $body);
        if ($response['status'] === 403) {
            throw new ApiException(AdminText::t('綠界限制請求頻率，請於 30 分鐘後再試。'), rateLimited: true, answered: true);
        }

        $outer = json_decode($response['body'], true);
        if (!is_array($outer)) {
            throw new ApiException(AdminText::t('綠界的回應無法解讀（HTTP %d）。', $response['status']), answered: true);
        }

        $transCode = is_numeric($outer['TransCode'] ?? null) ? (int) $outer['TransCode'] : 0;
        if ($transCode !== 1) {
            $message = is_string($outer['TransMsg'] ?? null) ? Payload::text($outer['TransMsg'], 120) : '';

            throw new ApiException(
                AdminText::sentences(
                    $message === ''
                        ? AdminText::t('綠界未接收請求（TransCode %d）。', $transCode)
                        : AdminText::t('綠界未接收請求（TransCode %1$d：%2$s）。', $transCode, $message),
                    $transCode === self::TRANS_DECRYPT_FAILED ? AdminText::t('請確認特店編號、HashKey 與 HashIV。') : ''
                ),
                answered: true
            );
        }

        $inner = is_string($outer['Data'] ?? null) ? Aes::decrypt($outer['Data'], $config->hashKey, $config->hashIv) : null;
        if ($inner === null) {
            throw new ApiException(AdminText::t('綠界的回應無法解密。'), answered: true);
        }

        $inner['RtnCode'] = is_numeric($inner['RtnCode'] ?? null) ? (int) $inner['RtnCode'] : 0;
        $inner['RtnMsg'] = is_string($inner['RtnMsg'] ?? null) ? Payload::text($inner['RtnMsg'], 150) : '';

        return $inner;
    }
}
