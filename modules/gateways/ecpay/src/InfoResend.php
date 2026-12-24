<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 由管理員發起的繳費資訊重寄：將已取號、尚未逾期的 ATM、超商代碼或超商條碼的繳費資訊再寄給客戶一次。
 *
 * 僅限帳單仍為 Unpaid、且為帳單頁目前顯示的那一筆繳費資訊；同一筆交易於 SECONDS 秒內不重複寄送。
 * 管理員的身分、權限與表單的驗證碼由呼叫端檢查。
 */
final class InfoResend
{
    /** 同一筆交易兩次重寄的最短間隔（秒）。 */
    public const SECONDS = 300;

    public const STATE_PREFIX = 'resend:';

    /** @var array<string, array{settings: Settings, ledger: Ledger}|null> */
    private array $gateways = [];

    /**
     * @param \Closure(string): (array{settings: Settings, ledger: Ledger}|null) $gateway 依模組名稱取得設定；未啟用時回傳 null
     * @param Mailer|null                                                        $mailer  未提供時不可重寄
     */
    public function __construct(
        private readonly TradeStore $store,
        private readonly \Closure $gateway,
        private readonly ?Mailer $mailer = null,
        private readonly ?StateStore $state = null,
    ) {
    }

    /**
     * 交易為已取號、尚未逾期的 ATM、超商代碼或超商條碼時，回傳其付款方式。
     *
     * @param array<string, mixed> $trade TradeStore::tradesForInvoice() 的單筆交易
     */
    public static function kind(array $trade, int $now): ?PaymentMethod
    {
        if ($trade['status'] !== TradeStore::STATUS_PENDING
            || $trade['info'] === []
            || $trade['expireAt'] === null
            || $trade['expireAt'] <= $now
        ) {
            return null;
        }

        try {
            $kind = PaymentMethod::fromModule((string) $trade['gateway'])->infoKind((string) $trade['paymentType']);
        } catch (\Throwable) {
            return null;
        }

        return $kind !== null && $kind->hasPaymentInfo() ? $kind : null;
    }

    /**
     * 交易的繳費資訊是否可重寄：有可寄送的繳費資訊，且付款方式已啟用並完成設定。
     *
     * @param array<string, mixed> $trade TradeStore::tradesForInvoice() 的單筆交易
     */
    public function available(array $trade, int $now): bool
    {
        if ($this->mailer === null || self::kind($trade, $now) === null) {
            return false;
        }

        $gateway = $this->gatewayFor((string) $trade['gateway']);

        return $gateway !== null && $gateway['settings']->isConfigured() && $gateway['settings']->canRecord();
    }

    /**
     * 依特店交易編號取得交易。查無紀錄時回傳 null。
     *
     * @return array<string, mixed>|null TradeStore::tradesForInvoice() 的單筆交易
     */
    public function find(string $merchantTradeNo): ?array
    {
        foreach ($this->store->search($merchantTradeNo, 5) as $trade) {
            if ($trade['merchantTradeNo'] === $merchantTradeNo) {
                return $trade;
            }
        }

        return null;
    }

    /**
     * 將交易的繳費資訊再寄給客戶一次，並記錄於 Gateway Log。
     *
     * @param array<string, mixed> $trade TradeStore::tradesForInvoice() 的單筆交易
     *
     * @return array{sent: bool, message: string} message 為顯示給管理員的結果
     */
    public function send(array $trade, int $now): array
    {
        $merchantTradeNo = (string) $trade['merchantTradeNo'];
        $invoiceId = (int) $trade['invoiceId'];

        $mailer = $this->mailer;
        $gateway = $this->gatewayFor((string) $trade['gateway']);
        $kind = self::kind($trade, $now);
        if ($mailer === null || $gateway === null || $kind === null) {
            return ['sent' => false, 'message' => AdminText::t('此交易沒有可寄送的繳費資訊，未寄送。')];
        }

        $settings = $gateway['settings'];
        if (!$settings->isConfigured() || !$settings->canRecord()) {
            return ['sent' => false, 'message' => AdminText::t('此付款方式尚未完成設定，未寄送。')];
        }

        $prefix = AdminText::t('交易 %s：', $merchantTradeNo);
        try {
            $clientId = Reminder::payer(
                $settings,
                $this->store,
                ['merchantTradeNo' => $merchantTradeNo, 'invoiceId' => $invoiceId],
                $now
            );
            if ($clientId === null) {
                return ['sent' => false, 'message' => $prefix . AdminText::t('帳單已不是 Unpaid 狀態，或此筆已不是帳單頁顯示的繳費資訊，未寄送。')];
            }

            $name = self::STATE_PREFIX . $merchantTradeNo;
            $last = $this->state?->get($name);
            if ($last !== null && ctype_digit($last) && $now - (int) $last < self::SECONDS && $now >= (int) $last) {
                return [
                    'sent' => false,
                    'message' => $prefix . AdminText::t('繳費資訊已於 %1$s 寄送，%2$d 分鐘內不重複寄送。', self::time((int) $last), (int) (self::SECONDS / 60)),
                ];
            }
            // 信件內容維持繁體中文。
            $mail = AdminText::with(AdminText::ZH, fn (): ?array => PaymentInfo::mailFor(
                $settings,
                $this->store,
                $kind,
                $trade['info'],
                $invoiceId,
                (int) $trade['amount'],
                (int) $trade['expireAt'],
                $clientId
            ));
            $sent = $mail !== null && $mailer->sendInvoiceMail($invoiceId, $mail['subject'], $mail['html']);
            if ($sent) {
                $this->state?->put($name, (string) $now, $now);
            }
        } catch (\Throwable) {
            $sent = false;
        }

        try {
            $gateway['ledger']->log(
                ['MerchantTradeNo' => $merchantTradeNo, 'InvoiceID' => (string) $invoiceId],
                $sent
                    ? '重寄繳費資訊：帳單 #' . $invoiceId . ' 已寄送'
                    : '重寄繳費資訊：帳單 #' . $invoiceId . ' 信件未寄出'
            );
        } catch (\Throwable) {
            // 紀錄寫入失敗不影響結果
        }

        return [
            'sent' => $sent,
            'message' => $prefix . ($sent ? AdminText::t('繳費資訊已寄送給客戶。') : AdminText::t('信件未能寄出，請確認 WHMCS 的郵件設定。')),
        ];
    }

    /**
     * @return array{settings: Settings, ledger: Ledger}|null
     */
    private function gatewayFor(string $module): ?array
    {
        if (!array_key_exists($module, $this->gateways)) {
            try {
                $this->gateways[$module] = ($this->gateway)($module);
            } catch (\Throwable) {
                $this->gateways[$module] = null;
            }
        }

        return $this->gateways[$module];
    }

    private static function time(int $timestamp): string
    {
        return (new \DateTimeImmutable('@' . $timestamp))
            ->setTimezone(new \DateTimeZone('Asia/Taipei'))
            ->format('Y/m/d H:i');
    }
}
