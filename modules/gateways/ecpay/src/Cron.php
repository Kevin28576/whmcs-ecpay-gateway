<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * WHMCS 排程每次執行時的工作。各項工作互不影響，其中一項失敗時其餘照常執行。
 */
final class Cron
{
    public static function run(int $now): void
    {
        $jobs = [
            'reconcile' => static fn () => Reconciler::runAll($now),
            'reminder' => static fn () => Reminder::runAll($now),
            'statement' => static fn () => StatementCheck::runAll($now),
            'retention' => static fn () => Retention::runAll($now),
            'cleanup' => static fn () => self::cleanup($now),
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

    /** 刪除逾保留期限的通知、對帳差異、金鑰驗證與重寄紀錄。 */
    private static function cleanup(int $now): void
    {
        $state = StateStore::fromWhmcs();
        $state->prune(Alerts::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(StatementCheck::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(KeyCheck::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(AdminPanel::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
        $state->prune(Digest::STATE_PREFIX, $now - Alerts::KEEP_SECONDS);
    }
}
