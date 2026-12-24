<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * WHMCS 排程每次執行時的工作。各項工作互不影響，其中一項失敗時其餘照常執行。
 * 開始時記錄執行時間，結束後依設定重送未送達自訂 Webhook 的通知並傳送心跳。
 */
final class Cron
{
    public static function run(int $now): void
    {
        $started = time();
        $jobs = [
            'mark' => static fn () => Heartbeat::mark(StateStore::fromWhmcs(), $now),
            'reconcile' => static fn () => Reconciler::runAll($now),
            'reminder' => static fn () => Reminder::runAll($now),
            'expiry' => static fn () => ExpiryNotice::runAll($now),
            'statement' => static fn () => StatementCheck::runAll($now),
            // 下載登記的有效時間以實際執行的時間計算，計入先前各項工作的耗時。
            'funding' => static fn () => FundingCheck::runAll($now + max(0, time() - $started)),
            'retention' => static fn () => Retention::runAll($now),
            'cleanup' => static fn () => self::cleanup($now),
            'webhook' => static fn () => Webhook::fromWhmcs()?->retry($now),
            'heartbeat' => static fn () => Heartbeat::fromWhmcs()?->beat($now),
        ];

        foreach ($jobs as $name => $job) {
            try {
                $job();
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay cron (' . $name . '): ' . get_class($e));
                }
            }
        }
    }

    /** 刪除逾保留期限的通知、對帳差異、金鑰驗證、重寄、取號逾期通知與入帳通知的紀錄、每日摘要與月結報表的傳送紀錄、Webhook 傳送紀錄、待重送的通知、撥款對帳的下載登記與各月的撥款累計。 */
    private static function cleanup(int $now): void
    {
        $state = StateStore::fromWhmcs();
        $state->prune(Alerts::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(Alerts::DONE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(StatementCheck::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(StatementCheck::DONE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(KeyCheck::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(InfoResend::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(ExpiryNotice::STATE_PREFIX, $now - ExpiryNotice::KEEP_SECONDS);
        $state->prune(PaidNotice::STATE_PREFIX, $now - PaidNotice::KEEP_SECONDS);
        $state->prune(Digest::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(MonthlyNotice::STATE_PREFIX, $now - MonthlyNotice::KEEP_SECONDS);
        $state->prune(Webhook::STATE_PREFIX, $now - 86400);
        $state->prune(Webhook::RETRY_PREFIX, $now - Webhook::RETRY_KEEP_SECONDS);
        $state->prune(FundingCheck::MONTH_PREFIX, $now - FundingCheck::MONTH_KEEP_SECONDS);
        $state->prune(FundingCheck::LOCK_PREFIX, $now - 86400);
    }
}
