<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 後台退款（信用卡）。
 *
 * 僅退還本模組入帳、且有綠界交易編號的款項。
 *
 * 已設定商家檢查碼時，先查詢信用卡明細，依關帳狀態決定送出的動作，
 * 並以綠界記錄的已退刷金額檢查可退餘額。前次退款結果不明時，
 * 再次退款會先向綠界確認前次請求是否成立，已成立即不重複送出。
 *
 * 未設定商家檢查碼時，先送「退刷」；全額退款遭拒時改送「放棄」，
 * 綠界未明確回覆時回報結果不明，並暫時鎖定該筆交易。
 *
 * 退款成功時回傳沖回的手續費：依退款金額占原交易金額的比例計算，
 * 最後一筆退款沖回剩餘的手續費。
 *
 * @see https://developers.ecpay.com.tw/2883/
 * @see https://developers.ecpay.com.tw/2885/
 * @see https://developers.ecpay.com.tw/2894/
 */
final class Refund
{
    public const SUCCESS = 'success';
    public const DECLINED = 'declined';
    public const ERROR = 'error';

    /** 結果不明時鎖定該筆交易的時間（秒）。 */
    private const HOLD_SECONDS = 3600;

    /** 結果不明的請求送出後，向綠界確認前的等待時間（秒）。 */
    private const PENDING_WAIT = 120;

    /**
     * 綠界每日 20:15～20:30 關帳，期間不可呼叫請退款 API；前後各保留數分鐘。
     * 臺灣時間，格式 Hi。
     */
    private const CLOSING_FROM = '2010';
    private const CLOSING_TO = '2035';

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly EcpayApi $api,
        private readonly ?Alerts $alerts = null,
    ) {
    }

    /**
     * WHMCS 傳入的退款金額換為新臺幣整數；無法受理時回傳原因。
     *
     * 外幣帳單換算收款的交易，金額可能以帳單幣別或已換算的新臺幣傳入：
     * 前者依原交易的換算比例計算；後者四捨五入至整數，與原交易金額相差不足 1 元時視為全額。
     */
    private static function twdAmount(string $amount, string $currency, int $tradeAmount, ?BaseAmount $base): int|string
    {
        $amount = trim($amount);
        $currency = strtoupper(trim($currency));

        if ($base === null) {
            if ($currency !== '' && $currency !== 'TWD') {
                return '僅支援新臺幣交易退款';
            }
            if (preg_match('/\A([0-9]{1,9})(?:\.0{1,4})?\z/', $amount, $m) !== 1 || (int) $m[1] < 1) {
                return '退款金額須為大於 0 的整數';
            }

            return (int) $m[1];
        }

        if ($currency === $base->currency) {
            $part = BaseAmount::of($currency, $amount);
            if ($part === null) {
                return '退款金額格式不符';
            }
            if ($part->cents > $base->cents) {
                return '退款金額超過原交易金額 ' . $base->label();
            }

            return max(1, $base->toTwd($part->cents, $tradeAmount));
        }
        if ($currency === 'TWD') {
            if (preg_match('/\A[0-9]{1,9}(?:\.[0-9]{1,4})?\z/', $amount) !== 1 || (float) $amount <= 0) {
                return '退款金額格式不符';
            }

            return abs((float) $amount - $tradeAmount) < 1 ? $tradeAmount : max(1, (int) round((float) $amount));
        }

        return '退款幣別與原交易不符（原交易以 ' . $base->label() . ' 換算為新臺幣收款）';
    }

    /**
     * 不提供退款的付款方式的回覆。
     *
     * 模組未定義退款函式時，WHMCS 將「Refund through Gateway」視為已完成並記錄退款交易；
     * 各付款方式皆定義退款函式，不提供退款者一律拒絕。
     *
     * @return array{status: string, rawdata: array<string, string>}
     */
    public static function unsupported(): array
    {
        return self::result(
            self::DECLINED,
            '此付款方式不支援由 WHMCS 退款，未向綠界送出退款請求，款項未變動。'
            . '請於綠界廠商管理後台或以其他方式完成退款後，於 Refund Type 選擇「Manual Refund Processed Externally」登記'
        );
    }

    /**
     * @param string $transactionId WHMCS 的交易編號，即綠界交易編號（TradeNo）
     * @param string $amount        WHMCS 傳入的退款金額（xxx.xx）
     *
     * @return array{status: string, rawdata: array<string, string>, transid?: string, fees?: string}
     */
    public function run(string $transactionId, string $amount, string $currency, int $now): array
    {
        if ($currency !== '' && preg_match('/\A[0-9A-Za-z]{2,6}\z/', trim($currency)) !== 1) {
            return self::result(self::DECLINED, '退款幣別無法辨識');
        }

        $method = $this->settings->method;

        if (!$method->supportsRefund()) {
            return self::unsupported();
        }
        if (!$this->settings->isConfigured()) {
            return self::result(self::ERROR, '模組尚未設定特店編號與金鑰');
        }
        if (preg_match('/\A[0-9A-Za-z]{1,20}\z/', $transactionId) !== 1) {
            return self::result(self::DECLINED, '交易編號非綠界交易編號，請至綠界廠商管理後台處理');
        }

        $trade = $this->store->findPaidByTradeNo($transactionId, $method->module());
        if ($trade === null && $this->store->recoverBooked($transactionId, $method->module(), $now)) {
            $trade = $this->store->findPaidByTradeNo($transactionId, $method->module());
        }
        if ($trade === null) {
            return self::result(self::DECLINED, '查無此交易的入帳紀錄（可能非本模組入帳），請至綠界廠商管理後台處理');
        }

        $refundAmount = self::twdAmount($amount, $currency, $trade['amount'], BaseAmount::parse($trade['base']));
        if (is_string($refundAmount)) {
            return self::result(self::DECLINED, $refundAmount);
        }

        $tradeNo = $trade['merchantTradeNo'];
        $raw = [
            'MerchantTradeNo' => $tradeNo,
            'TradeNo' => $transactionId,
            'Amount' => (string) $refundAmount,
        ];

        if (!hash_equals($this->settings->merchantId, $trade['merchantId'])) {
            return self::result(self::DECLINED, '此交易屬於另一個特店編號，請至綠界廠商管理後台處理', $raw);
        }
        if (!str_starts_with($trade['paymentType'], 'Credit_')) {
            return self::result(self::DECLINED, '此交易非信用卡交易，無法使用請退款 API', $raw);
        }
        if ($refundAmount > $trade['amount']) {
            return self::result(self::DECLINED, '退款金額超過原交易金額 NT$ ' . $trade['amount'], $raw);
        }

        try {
            $extras = $this->store->tradeExtras($tradeNo);
        } catch (\Throwable) {
            $extras = ['details' => [], 'pending' => null, 'pendingRaw' => null];
        }
        $details = $extras['details'];

        $full = $refundAmount === $trade['amount'];
        if (!$full) {
            if ($method->refundMustBeFull()) {
                return self::result(self::DECLINED, '分期交易僅能全額退款', $raw);
            }
            $reason = PaidDetails::fullRefundReason($details);
            if ($reason !== null) {
                return self::result(self::DECLINED, $reason, $raw);
            }
        }

        $time = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'))->format('Hi');
        if ($time >= self::CLOSING_FROM && $time <= self::CLOSING_TO) {
            return self::result(self::DECLINED, '綠界每日關帳時段（臺灣時間 20:15～20:30）無法退款，請稍後再試', $raw);
        }

        $lookup = $this->settings->canQueryCreditDetail() && isset($details['gwsr']);
        $authAmount = isset($details['amount']) ? (int) $details['amount'] : $trade['amount'];
        $detail = null;
        $held = false;

        // 前次退款結果不明：先向綠界確認該請求是否成立。
        $pending = $extras['pending'];
        if ($lookup && $pending !== null && $extras['pendingRaw'] !== null && self::verifiable($pending)) {
            try {
                $detail = $this->api->creditDetail($this->settings, $details['gwsr'], $authAmount);
            } catch (ApiException) {
                return self::result(
                    self::DECLINED,
                    '前次退款結果不明，且目前無法向綠界查詢信用卡明細。請稍後再試，或至綠界廠商管理後台確認',
                    $raw
                );
            }
            $raw['CreditState'] = $detail['state'];

            if (self::settled($pending, $detail)) {
                if ($refundAmount !== $pending['amount']) {
                    return self::result(
                        self::DECLINED,
                        '前次結果不明的退款 NT$ ' . $pending['amount']
                            . ' 已於綠界成立。請先以相同金額再次執行退款，由 WHMCS 記錄該筆退款',
                        $raw
                    );
                }
                if (!$this->store->claimRefundPending($tradeNo, $extras['pendingRaw'], $now)) {
                    return self::result(self::DECLINED, '此交易有另一筆退款處理中，請稍後再試', $raw);
                }
                $this->release($tradeNo);

                return $this->completed(
                    '前次退款已於綠界成立，本次未重複送出',
                    $raw + ['Action' => $pending['action']],
                    $transactionId,
                    $refundAmount,
                    $trade['amount'],
                    $now
                );
            }

            if ($now - $pending['at'] < self::PENDING_WAIT) {
                return self::result(self::DECLINED, '前次退款請求送出未滿兩分鐘，尚無法確認結果，請稍後再試', $raw);
            }
            if (!$this->store->claimRefundPending($tradeNo, $extras['pendingRaw'], $now + self::HOLD_SECONDS)) {
                return self::result(self::DECLINED, '此交易有另一筆退款處理中，請稍後再試', $raw);
            }
            $held = true;
        }

        if (!$held && !$this->store->holdRefund($tradeNo, $now, $now + self::HOLD_SECONDS)) {
            return self::result(
                self::DECLINED,
                '此交易有另一筆退款處理中，或前次退款結果不明。請先至綠界廠商管理後台確認，一小時後方可再次退款',
                $raw
            );
        }

        // 已鎖定交易。依信用卡明細決定動作；無法查詢時依一般流程處理。
        $sequence = [EcpayApi::ACTION_REFUND];
        $fallback = $full;
        $refundedBefore = null;

        if ($lookup) {
            if ($detail === null) {
                try {
                    $detail = $this->api->creditDetail($this->settings, $details['gwsr'], $authAmount);
                } catch (ApiException) {
                    $raw['CreditState'] = '無法查詢，依一般流程退款';
                }
            }
            if ($detail !== null) {
                $raw['CreditState'] = $detail['state'];
                $refundedBefore = $detail['refunded'];

                $plan = self::plan($detail, $refundAmount, $trade['amount']);
                if (is_string($plan)) {
                    $this->release($tradeNo);

                    return self::result(self::DECLINED, $plan, $raw);
                }
                $sequence = $plan;
                $fallback = false;
            }
        }

        // 以下呼叫綠界 API；結果不明時保留鎖定並中止。
        $answer = ['definite' => false, 'ok' => false, 'sent' => false, 'code' => '', 'message' => ''];
        $action = '';
        $steps = [];

        while ($sequence !== []) {
            $action = array_shift($sequence);
            $answer = $this->api->doAction(
                $this->settings,
                $tradeNo,
                $transactionId,
                $action,
                $action === EcpayApi::ACTION_REFUND ? $refundAmount : $trade['amount']
            );
            $steps[] = $action;

            if ($fallback && $answer['definite'] && !$answer['ok']) {
                // 退刷遭拒多為當日交易尚未關帳；全額退款改為取消授權。
                $fallback = false;
                $raw['RefundRtnCode'] = $answer['code'];
                $raw['RefundRtnMsg'] = $answer['message'];
                $sequence = [EcpayApi::ACTION_ABANDON];
                continue;
            }
            if (!$answer['definite'] || !$answer['ok']) {
                break;
            }
        }

        $raw['Action'] = $action;
        $raw['RtnCode'] = $answer['code'];
        $raw['RtnMsg'] = $answer['message'];

        if (!$answer['definite'] && $answer['sent']) {
            $pending = [
                'amount' => $refundAmount,
                'action' => $action,
                'refunded' => $refundedBefore,
                'at' => $now,
            ];
            $recorded = false;
            if ($lookup) {
                try {
                    $this->store->markRefundPending($tradeNo, $pending);
                    $recorded = true;
                } catch (\Throwable) {
                    // 未記錄時，一小時後依一般流程處理
                }
            }

            $this->alerts?->raise(
                Alerts::REFUND_UNKNOWN,
                $tradeNo . ':' . $now,
                '退款請求已送出，綠界未明確回覆，退款可能已成功。',
                Alerts::tradeFacts($trade['invoiceId'], $tradeNo, $transactionId) + ['退款金額' => 'NT$ ' . number_format($refundAmount)],
                $now
            );

            return self::result(
                self::ERROR,
                $recorded && self::verifiable($pending)
                    ? '綠界未明確回覆，退款可能已成功。請於兩分鐘後以相同金額再次執行退款，模組將先向綠界確認前次結果，已成立即不重複送出'
                    : '綠界未明確回覆，退款可能已成功。請至綠界廠商管理後台確認此交易，請勿直接重試',
                $raw
            );
        }

        $this->release($tradeNo);

        if (!$answer['definite']) {
            return self::result(
                self::ERROR,
                '無法連線至綠界，退款請求未送出，款項未變動。請確認主機可連線至綠界（對外連線、cURL、憑證）後再試',
                $raw
            );
        }

        if (!$answer['ok']) {
            if (count($steps) > 1 && $steps[0] === EcpayApi::ACTION_CANCEL) {
                return self::result(
                    self::DECLINED,
                    '綠界已取消此交易的關帳，但取消授權遭拒，款項尚未退還。請稍後以全額再次執行退款，或至綠界廠商管理後台處理',
                    $raw
                );
            }

            return self::result(
                self::DECLINED,
                $full
                    ? '綠界拒絕退款，款項未變動。請至綠界廠商管理後台處理'
                    : '綠界拒絕退款，款項未變動。當日交易尚未關帳時無法部分退款；'
                        . '於綠界付款頁選擇分期或使用紅利折抵的交易僅能全額退款。請於隔日再試、改為全額退款，或至綠界廠商管理後台處理',
                $raw
            );
        }

        return $this->completed('退款成功', $raw, $transactionId, $refundAmount, $trade['amount'], $now);
    }

    /**
     * 退款成功的結果，含退款交易的編號與沖回的手續費。
     *
     * @param array<string, string> $raw
     *
     * @return array{status: string, rawdata: array<string, string>, transid: string, fees?: string}
     */
    private function completed(
        string $message,
        array $raw,
        string $transactionId,
        int $refundAmount,
        int $tradeAmount,
        int $now,
    ): array {
        $result = ['transid' => $transactionId . '-R' . $now];

        $fees = $this->reversedFees($transactionId, $refundAmount, $tradeAmount);
        if ($fees !== null) {
            $raw['Fees'] = $fees;
            $result['fees'] = $fees;
        }

        return self::result(self::SUCCESS, $message, $raw) + $result;
    }

    /**
     * 本次退款沖回的手續費（xxx.xx，帳單的幣別）。
     *
     * 回傳值未含 fees 時，WHMCS 將原交易尚未沖回的手續費全數記於該筆退款。
     * 此處依退款金額占原交易金額的比例計算；退款後原交易已無餘額時，沖回剩餘的手續費。
     * 無法讀取原交易的入帳紀錄時回傳 null，由 WHMCS 依其預設方式處理。
     *
     * @see https://developers.whmcs.com/payment-gateways/refunds/
     */
    private function reversedFees(string $transactionId, int $refundAmount, int $tradeAmount): ?string
    {
        if ($tradeAmount < 1) {
            return null;
        }

        try {
            $basis = $this->store->feeBasis($transactionId);
        } catch (\Throwable) {
            return null;
        }
        if ($basis === null) {
            return null;
        }

        $remaining = max(0.0, round($basis['fees'] - $basis['reversed'], 2));
        $ratio = min(1.0, $refundAmount / $tradeAmount);
        $last = $basis['amount'] * $ratio >= $basis['amount'] - $basis['refunded'] - 0.01;
        $share = $last ? $remaining : min($remaining, round($basis['fees'] * $ratio, 2));

        return number_format($share, 2, '.', '');
    }

    /**
     * 依信用卡明細決定請退款 API 的動作。
     *
     * 已授權、操作取消：放棄。要關帳：全額先取消關帳再放棄，部分退刷。已關帳：退刷。
     *
     * @see https://developers.ecpay.com.tw/2885/
     *
     * @param array{state: string, amount: int, refunded: int} $detail
     *
     * @return list<string>|string 依序送出的動作；無法退款時為原因
     */
    private static function plan(array $detail, int $refundAmount, int $tradeAmount): array|string
    {
        if ($detail['state'] === EcpayApi::STATE_CANCELLED) {
            return '綠界顯示此交易已取消授權，無款項可退';
        }
        if ($detail['state'] === EcpayApi::STATE_UNAUTHORIZED) {
            return '綠界顯示此交易未完成授權，無款項可退';
        }

        $remaining = $tradeAmount - $detail['refunded'];
        if ($refundAmount > $remaining) {
            return '綠界紀錄顯示此交易已退刷 NT$ ' . $detail['refunded'] . '，可退餘額為 NT$ ' . max(0, $remaining);
        }

        $full = $refundAmount === $tradeAmount;
        $notClosed = '此交易尚未關帳，僅能全額退款。部分退款請於關帳後再試';

        return match ($detail['state']) {
            EcpayApi::STATE_AUTHORIZED, EcpayApi::STATE_CLOSE_CANCELLED => $full
                ? [EcpayApi::ACTION_ABANDON]
                : $notClosed,
            EcpayApi::STATE_CLOSING => $full
                ? [EcpayApi::ACTION_CANCEL, EcpayApi::ACTION_ABANDON]
                : [EcpayApi::ACTION_REFUND],
            default => [EcpayApi::ACTION_REFUND],
        };
    }

    /**
     * 待確認的請求是否可由信用卡明細判斷結果。
     * 退刷須有送出前的已退刷金額可供比較。
     *
     * @param array{amount: int, action: string, refunded: ?int, at: int} $pending
     */
    private static function verifiable(array $pending): bool
    {
        return $pending['action'] !== EcpayApi::ACTION_REFUND || $pending['refunded'] !== null;
    }

    /**
     * 待確認的請求是否已於綠界成立。
     *
     * @param array{amount: int, action: string, refunded: ?int, at: int} $pending
     * @param array{state: string, amount: int, refunded: int} $detail
     */
    private static function settled(array $pending, array $detail): bool
    {
        return match ($pending['action']) {
            EcpayApi::ACTION_REFUND => $pending['refunded'] !== null
                && $detail['refunded'] >= $pending['refunded'] + $pending['amount'],
            EcpayApi::ACTION_ABANDON => $detail['state'] === EcpayApi::STATE_CANCELLED,
            default => false,
        };
    }

    private function release(string $merchantTradeNo): void
    {
        try {
            $this->store->releaseRefund($merchantTradeNo);
        } catch (\Throwable) {
            // 鎖定未解除僅影響一小時內的再次退款
        }
    }

    /**
     * @param array<string, string> $raw
     *
     * @return array{status: string, rawdata: array<string, string>}
     */
    private static function result(string $status, string $message, array $raw = []): array
    {
        return ['status' => $status, 'rawdata' => ['Result' => $message] + $raw];
    }
}
