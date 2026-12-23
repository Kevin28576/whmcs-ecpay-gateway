<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 交易紀錄的保留期限：刪除超過保留月數、已結束的交易紀錄。由 WHMCS 排程每日執行一次。
 *
 * 僅刪除模組的交易紀錄表，不影響 WHMCS 的帳單、入帳紀錄與 Gateway Log。
 */
final class Retention
{
    /**
     * PreDeleteClient：清除該客戶各帳單交易紀錄中的繳費資訊、付款明細與超商條碼。
     *
     * @param array<mixed> $vars
     */
    public static function clientDeleted(array $vars): void
    {
        $clientId = is_numeric($vars['userid'] ?? null) ? (int) $vars['userid'] : 0;
        if ($clientId < 1) {
            return;
        }

        $cleared = TradeStore::fromWhmcs()->forgetClient($clientId);
        if ($cleared > 0 && function_exists('logActivity')) {
            logActivity('ECPay：客戶 #' . $clientId . ' 已刪除，已清除 ' . $cleared . ' 筆交易紀錄的繳費資訊與付款明細');
        }
    }

    /** 保留月數的下限與上限。 */
    public const MIN_MONTHS = 6;
    public const MAX_MONTHS = 120;

    /** 每個付款方式每日刪除的筆數上限。 */
    public const MAX_PER_RUN = 500;

    private const DAY_STATE = 'retention-day';

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly Ledger $ledger,
    ) {
    }

    /**
     * 排程進入點：每日（臺灣時間）處理一次已啟用且設定保留月數的付款方式。
     */
    public static function runAll(int $now): void
    {
        $state = StateStore::fromWhmcs();
        $today = self::taipei($now)->format('Y-m-d');
        if ($state->get(self::DAY_STATE) === $today) {
            return;
        }

        $store = TradeStore::fromWhmcs();
        $active = $store->activeGateways();
        $configured = false;

        foreach (PaymentMethod::cases() as $method) {
            $module = $method->module();
            if ($active !== null && !in_array($module, $active, true)) {
                continue;
            }

            try {
                $params = getGatewayVariables($module);
                if (!is_array($params) || empty($params['type'])) {
                    continue;
                }

                $settings = Settings::fromParams($method, $params);
                if ($settings->keepMonths < 1) {
                    continue;
                }

                $configured = true;
                (new self(
                    $settings,
                    $store,
                    new WhmcsLedger($module, (string) ($params['name'] ?? $module))
                ))->run($now);
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay retention (' . $module . '): ' . get_class($e));
                }
            }
        }

        // 沒有任何付款方式設定保留月數時不建立狀態紀錄表。
        if ($configured) {
            $state->put(self::DAY_STATE, $today, $now);
        }
    }

    /**
     * @return int 刪除的筆數
     */
    public function run(int $now): int
    {
        if ($this->settings->keepMonths < 1) {
            return 0;
        }

        $before = self::taipei($now)->modify('-' . $this->settings->keepMonths . ' months');
        $removed = $this->store->purge(
            $this->settings->method->module(),
            $before->getTimestamp(),
            $now,
            self::MAX_PER_RUN
        );

        if ($removed > 0) {
            try {
                $this->ledger->log(
                    ['Removed' => (string) $removed, 'Before' => $before->format('Y-m-d')],
                    '交易紀錄清理：已刪除 ' . $removed . ' 筆 ' . $before->format('Y/m/d') . ' 之前的紀錄'
                );
            } catch (\Throwable) {
                // 紀錄寫入失敗不影響清理
            }
        }

        return $removed;
    }

    private static function taipei(int $now): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'));
    }
}
