<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台交易資訊：以交易編號取得模組紀錄，並向綠界查詢訂單現況。
 *
 * @see https://developers.whmcs.com/payment-gateways/transaction-information/
 * @see https://developers.ecpay.com.tw/2890/
 */
final class TransactionInfo
{
    public const TYPE_CHARGE = 'charge';
    public const TYPE_REFUND = 'refund';

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly EcpayApi $api,
    ) {
    }

    /**
     * @return array{transactionId: string, type: string, amount: ?int, fee: ?string, status: string, created: ?string, description: string}
     */
    public function lookup(string $transactionId, int $now): array
    {
        $details = self::unavailable($transactionId, '');

        // 本模組的退款交易編號為「綠界交易編號-R時間戳」。
        $tradeNo = $transactionId;
        if (preg_match('/\A([0-9A-Za-z]{1,20})-R[0-9]{1,12}\z/', $transactionId, $matches) === 1) {
            $tradeNo = $matches[1];
            $details['type'] = self::TYPE_REFUND;
        }
        if (preg_match('/\A[0-9A-Za-z]{1,20}\z/', $tradeNo) !== 1) {
            $details['description'] = AdminText::t('此交易編號非綠界交易編號');

            return $details;
        }

        $trade = $this->store->findPaidByTradeNo($tradeNo, $this->settings->method->module());
        if ($trade === null) {
            $details['description'] = AdminText::t('查無本模組的入帳紀錄');

            return $details;
        }

        $refund = $details['type'] === self::TYPE_REFUND;
        $notes = [];
        if ($refund) {
            $notes[] = AdminText::t('此筆為退款，以下為原交易的資料');
        }
        $notes[] = AdminText::t('帳單 #%s', (string) $trade['invoiceId']);
        $notes[] = AdminText::t('特店交易編號 %s', $trade['merchantTradeNo']);

        $amount = $trade['amount'];
        $paymentType = $trade['paymentType'];
        $paymentDate = '';

        if (!$this->settings->isConfigured() || !hash_equals($this->settings->merchantId, $trade['merchantId'])) {
            $notes[] = AdminText::t('此交易屬於另一個特店編號，未向綠界查詢');
        } else {
            try {
                $data = $this->api->queryTrade($this->settings, $trade['merchantTradeNo'], $now);

                if (($data['TradeNo'] ?? '') !== $tradeNo) {
                    $notes[] = AdminText::t('綠界回報的交易編號與紀錄不符');
                } else {
                    if (preg_match('/\A[1-9][0-9]{0,8}\z/', $data['TradeAmt'] ?? '') === 1) {
                        $amount = (int) $data['TradeAmt'];
                    }
                    if (preg_match('/\A[0-9A-Za-z_]{1,50}\z/', $data['PaymentType'] ?? '') === 1) {
                        $paymentType = $data['PaymentType'];
                    }
                    if (self::isDateTime($data['PaymentDate'] ?? '')) {
                        $paymentDate = $data['PaymentDate'];
                    }
                    if (self::isDateTime($data['TradeDate'] ?? '')) {
                        $details['created'] = str_replace('/', '-', $data['TradeDate']);
                    }

                    $fee = CallbackHandler::fee($data['PaymentTypeChargeFee'] ?? '');
                    if (!$refund && (float) $fee > 0) {
                        $details['fee'] = $fee;
                    }

                    $details['status'] = self::status($data['TradeStatus'] ?? '');
                }
            } catch (ApiException) {
                $notes[] = AdminText::t('無法向綠界查詢，僅顯示模組紀錄');
            }
        }

        if (!$refund) {
            $details['amount'] = $amount;
        }
        if ($paymentType !== '') {
            $notes[] = AdminText::t('付款方式 %s', $paymentType);
        }
        if ($paymentDate !== '') {
            $notes[] = AdminText::t('付款時間 %s（臺灣時間）', $paymentDate);
        }

        try {
            $notes = array_merge($notes, PaidDetails::describe($this->store->tradeExtras($trade['merchantTradeNo'])['details']));
        } catch (\Throwable) {
            // 付款明細無法讀取時略過
        }
        $details['description'] = implode(AdminText::t('；'), $notes);

        return $details;
    }

    /**
     * 沒有可顯示的交易資料時的內容。
     *
     * @return array{transactionId: string, type: string, amount: ?int, fee: ?string, status: string, created: ?string, description: string}
     */
    public static function unavailable(string $transactionId, string $description): array
    {
        return [
            'transactionId' => mb_substr($transactionId, 0, 64, 'UTF-8'),
            'type' => self::TYPE_CHARGE,
            'amount' => null,
            'fee' => null,
            'status' => '',
            'created' => null,
            'description' => $description,
        ];
    }

    /**
     * 將資料填入 WHMCS 的交易資訊物件。個別欄位無法設定時略過該欄位。
     *
     * @param object $information WHMCS\Billing\Payment\Transaction\Information
     * @param array{transactionId: string, type: string, amount: ?int, fee: ?string, status: string, created: ?string, description: string} $details
     */
    public static function fill(object $information, array $details): object
    {
        $attempt = static function (callable $set): void {
            try {
                $set();
            } catch (\Throwable) {
                // 此欄位無法設定，略過
            }
        };

        $attempt(static fn () => $information->setTransactionId($details['transactionId']));
        $attempt(static fn () => $information->setType($details['type']));

        if ($details['amount'] !== null) {
            $attempt(static fn () => $information->setAmount((float) $details['amount']));
            $attempt(static function () use ($information): void {
                if (!class_exists('\\WHMCS\\Billing\\Currency')) {
                    return;
                }
                $currency = \WHMCS\Billing\Currency::where('code', 'TWD')->first();
                if (is_object($currency)) {
                    $information->setCurrency($currency);
                }
            });
        }
        if ($details['fee'] !== null) {
            $attempt(static fn () => $information->setFee((float) $details['fee']));
        }
        if ($details['status'] !== '') {
            $attempt(static fn () => $information->setStatus($details['status']));
        }
        if ($details['description'] !== '') {
            $attempt(static fn () => $information->setDescription($details['description']));
        }
        if ($details['created'] !== null && class_exists('\\WHMCS\\Carbon')) {
            $attempt(static fn () => $information->setCreated(\WHMCS\Carbon::parse($details['created'], 'Asia/Taipei')));
        }

        return $information;
    }

    /**
     * @see https://developers.ecpay.com.tw/2890/
     */
    private static function status(string $tradeStatus): string
    {
        return match (true) {
            $tradeStatus === '1' => AdminText::t('已付款'),
            $tradeStatus === '0' => AdminText::t('未付款'),
            preg_match('/\A[0-9]{1,10}\z/', $tradeStatus) === 1 => AdminText::t('交易未成立（%s）', $tradeStatus),
            default => '',
        };
    }

    /** 綠界的時間格式：yyyy/MM/dd HH:mm:ss。 */
    private static function isDateTime(string $value): bool
    {
        return preg_match('/\A[0-9]{4}\/[0-9]{2}\/[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}\z/', $value) === 1;
    }
}
