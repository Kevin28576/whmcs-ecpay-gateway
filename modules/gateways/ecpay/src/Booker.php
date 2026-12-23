<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 將已確認的付款入帳到 WHMCS，同一筆交易只入帳一次。
 *
 * 付款通知與排程查詢共用此流程。
 */
final class Booker
{
    /** 本次入帳成功 */
    public const BOOKED = 'booked';
    /** 先前已入帳 */
    public const ALREADY = 'already';
    /** 另一個請求正在入帳 */
    public const BUSY = 'busy';
    /** WHMCS 未寫入入帳紀錄 */
    public const FAILED = 'failed';

    public function __construct(
        private readonly TradeStore $store,
        private readonly Ledger $ledger,
    ) {
    }

    /**
     * 外幣帳單換算收款的交易以訂單所載的帳單幣別金額入帳，手續費依同一比例換算。
     *
     * @param array{invoiceId: int, merchantTradeNo: string, tradeNo: string, amount: int, paymentType: string, base?: ?BaseAmount} $trade
     * @param string $fee 手續費（新臺幣），未知時為 '0'
     *
     * @return string 本類別的常數之一
     */
    public function book(string $module, string $merchantId, array $trade, string $fee, int $now): string
    {
        $base = $trade['base'] ?? null;

        // 模組的交易紀錄或 WHMCS 的入帳紀錄任一顯示已入帳，即不再入帳。
        if ($this->store->isPaid($trade['merchantTradeNo'])) {
            return self::ALREADY;
        }
        if ($this->store->transactionExists($trade['tradeNo'])) {
            $this->store->completePayment($trade['merchantTradeNo'], $now);

            return self::ALREADY;
        }

        $claimed = $this->store->claimPayment(
            $trade['merchantTradeNo'],
            $trade['invoiceId'],
            $module,
            $merchantId,
            $trade['tradeNo'],
            $trade['amount'],
            $trade['paymentType'],
            $now,
            $base === null ? '' : $base->field()
        );
        if (!$claimed) {
            return self::BUSY;
        }

        try {
            $this->ledger->addPayment(
                $trade['invoiceId'],
                $trade['tradeNo'],
                $base === null ? (string) $trade['amount'] : $base->amount(),
                $base === null ? $fee : $base->fromTwd($fee, $trade['amount'])
            );
            $booked = $this->store->transactionExists($trade['tradeNo']);
        } catch (\Throwable $e) {
            $this->store->releasePayment($trade['merchantTradeNo'], $now);
            throw $e;
        }

        if (!$booked) {
            $this->store->releasePayment($trade['merchantTradeNo'], $now);

            return self::FAILED;
        }

        try {
            $this->store->completePayment($trade['merchantTradeNo'], $now);
        } catch (\Throwable) {
            // 款項已入帳。狀態未更新時，由排程或退款流程依 WHMCS 的入帳紀錄補正。
        }

        return self::BOOKED;
    }
}
