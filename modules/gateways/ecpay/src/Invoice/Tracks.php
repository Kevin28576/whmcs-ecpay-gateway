<?php

declare(strict_types=1);

namespace WhmcsEcpay\Invoice;

use WhmcsEcpay\AdminNotifier;
use WhmcsEcpay\AdminText;
use WhmcsEcpay\ApiException;
use WhmcsEcpay\StateStore;
use WhmcsEcpay\Webhook;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 字軌存量：查詢本期可用的發票號碼數量，低於門檻時通知管理員。
 *
 * 期末另查詢下一期是否已設定字軌。
 *
 * @see https://developers.ecpay.com.tw/7881/
 */
final class Tracks
{
    /** 最近一次查詢結果的名稱（mod_ecpay_state）。 */
    public const STATE = 'invoice-tracks';

    private const DAY_PREFIX = 'invoice-tracks-day:';
    private const ALERT_PREFIX = 'invoice-tracks-alert:';

    /** 距離期末不超過此天數時，一併查詢下一期。 */
    private const NEXT_TERM_DAYS = 10;

    private const USE_STANDBY = 1;
    private const USE_ACTIVE = 2;

    public function __construct(
        private readonly Api $api,
        private readonly Config $config,
        private readonly StateStore $state,
        private readonly ?AdminNotifier $notifier = null,
        private readonly ?\Closure $webhook = null,
    ) {
    }

    /**
     * 指定時間所屬的發票期別（臺灣時間）。
     *
     * @return array{year: string, term: int, daysLeft: int} 民國年、期別（1 至 6）與距離期末的天數
     */
    public static function term(int $now): array
    {
        $date = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'))->setTime(0, 0);
        $term = intdiv((int) $date->format('n') + 1, 2);
        $end = $date->setDate((int) $date->format('Y'), $term * 2, 1)->modify('last day of this month');

        return [
            'year' => (string) ((int) $date->format('Y') - 1911),
            'term' => $term,
            'daysLeft' => (int) $date->diff($end)->days,
        ];
    }

    /**
     * 可用的號碼數量。僅計一般稅額（07）、且產品服務別代號相符的字軌。
     *
     * @return array{active: int, standby: int} 使用中與未啟用的字軌各剩餘的張數
     */
    public static function remaining(mixed $infos, string $productServiceId): array
    {
        $left = ['active' => 0, 'standby' => 0];
        if (!is_array($infos)) {
            return $left;
        }

        foreach ($infos as $info) {
            if (!is_array($info) || self::string($info['InvType'] ?? '07') !== '07') {
                continue;
            }
            if (strcasecmp(self::string($info['ProductServiceId'] ?? null), $productServiceId) !== 0) {
                continue;
            }

            $status = is_numeric($info['UseStatus'] ?? null) ? (int) $info['UseStatus'] : 0;
            $start = self::number($info['InvoiceStart'] ?? null);
            $end = self::number($info['InvoiceEnd'] ?? null);
            if ($start === null || $end === null || $end < $start || ($status !== self::USE_ACTIVE && $status !== self::USE_STANDBY)) {
                continue;
            }

            $used = self::number($info['InvoiceNo'] ?? null);
            $count = match (true) {
                $used === null, $used < $start => $end - $start + 1,
                $used >= $end => 0,
                default => $end - $used,
            };

            $left[$status === self::USE_ACTIVE ? 'active' : 'standby'] += $count;
        }

        return $left;
    }

    /**
     * 向綠界查詢並記錄結果。
     *
     * @return array{merchantId: string, year: string, term: int, active: int, standby: int, next: ?int, checkedAt: int}
     *
     * @throws ApiException
     */
    public function check(int $now): array
    {
        $term = self::term($now);
        $current = $this->query($term['year'], $term['term'], $now);

        $next = null;
        if ($term['daysLeft'] <= self::NEXT_TERM_DAYS) {
            $following = $term['term'] === 6
                ? ['year' => (string) ((int) $term['year'] + 1), 'term' => 1]
                : ['year' => $term['year'], 'term' => $term['term'] + 1];
            $next = array_sum($this->query($following['year'], $following['term'], $now));
        }

        $summary = [
            'merchantId' => $this->config->merchantId,
            'year' => $term['year'],
            'term' => $term['term'],
            'active' => $current['active'],
            'standby' => $current['standby'],
            'next' => $next,
            'checkedAt' => $now,
        ];
        $this->state->put(self::STATE, (string) json_encode($summary), $now);

        return $summary;
    }

    /**
     * 每日檢查一次（臺灣時間）。已啟用字軌通知時，存量低於門檻或下一期尚未設定字軌即通知管理員，
     * 同一期的同一種提醒僅通知一次。
     *
     * @throws ApiException
     */
    public function runDaily(int $now): void
    {
        $threshold = $this->config->trackThreshold;
        if ($threshold < 1) {
            return;
        }

        $day = (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'))->format('Ymd');
        if (!$this->state->claim(self::DAY_PREFIX . $this->config->merchantId . ':' . $day, $now)) {
            return;
        }
        $this->state->prune(self::DAY_PREFIX, $now - 7 * 86400);
        $this->state->prune(self::ALERT_PREFIX, $now - 400 * 86400);

        $summary = $this->check($now);
        if (!$this->config->notifyTracks && $this->webhook === null) {
            return;
        }

        // 提醒以特店與期別區分；通知信或 Webhook 任一送達後才登記，皆未送達時隔日再試。
        $key = self::ALERT_PREFIX . $this->config->merchantId . ':' . $summary['year'] . '-' . $summary['term'];
        // 信件內容固定為中文。
        $stock = AdminText::with(AdminText::ZH, static fn (): string => self::describe($summary));

        if (
            $summary['active'] < $threshold && $this->state->get($key . ':low') === null
            && $this->alert(
                '綠界電子發票：字軌存量不足',
                '<p>' . $stock . '。</p>'
                    . '<p>使用中的字軌低於設定的 ' . number_format($threshold) . ' 張。號碼用完後，發票會保留於待開立並由排程重試。'
                    . '請至綠界廠商管理後台新增或啟用字軌。</p>',
                $now
            )
        ) {
            $this->state->claim($key . ':low', $now);
        }
        if (
            $summary['next'] === 0 && $this->state->get($key . ':next') === null
            && $this->alert(
                '綠界電子發票：下一期尚未設定字軌',
                '<p>本期即將結束，綠界尚無下一期可用的字軌。請至綠界廠商管理後台完成下一期的字軌設定。</p>',
                $now
            )
        ) {
            $this->state->claim($key . ':next', $now);
        }
    }

    /**
     * @return array{merchantId: string, year: string, term: int, active: int, standby: int, next: ?int, checkedAt: int}|null
     */
    public function latest(): ?array
    {
        return self::stored($this->state, $this->config->merchantId);
    }

    /**
     * 最近一次的查詢結果。沒有紀錄、格式不符或屬於其他特店時回傳 null。
     *
     * @return array{merchantId: string, year: string, term: int, active: int, standby: int, next: ?int, checkedAt: int}|null
     */
    public static function stored(StateStore $state, string $merchantId): ?array
    {
        $value = json_decode((string) $state->get(self::STATE), true);
        if (!is_array($value) || ($value['merchantId'] ?? null) !== $merchantId) {
            return null;
        }

        $term = is_int($value['term'] ?? null) ? $value['term'] : 0;
        if (!is_string($value['year'] ?? null) || $term < 1 || $term > 6 || !is_int($value['active'] ?? null)) {
            return null;
        }

        return [
            'merchantId' => $merchantId,
            'year' => substr($value['year'], 0, 3),
            'term' => $term,
            'active' => $value['active'],
            'standby' => is_int($value['standby'] ?? null) ? $value['standby'] : 0,
            'next' => is_int($value['next'] ?? null) ? $value['next'] : null,
            'checkedAt' => is_int($value['checkedAt'] ?? null) ? $value['checkedAt'] : 0,
        ];
    }

    /**
     * @param array{year: string, term: int, active: int, standby: int, next: ?int} $summary
     */
    public static function describe(array $summary): string
    {
        return AdminText::t(
            '%1$s 年 %2$d–%3$d 月的字軌：使用中剩餘 %4$s 張',
            $summary['year'],
            $summary['term'] * 2 - 1,
            $summary['term'] * 2,
            number_format($summary['active'])
        )
            . ($summary['standby'] > 0 ? AdminText::t('，未啟用 %s 張', number_format($summary['standby'])) : '')
            . ($summary['next'] === 0 ? AdminText::t('；下一期尚未設定字軌') : '');
    }

    /**
     * @return array{active: int, standby: int}
     *
     * @throws ApiException
     */
    private function query(string $year, int $term, int $now): array
    {
        $reply = $this->api->call($this->config, Api::GET_WORD_SETTING, [
            'InvoiceYear' => $year,
            'InvoiceTerm' => $term,
            'UseStatus' => 0,
            'InvoiceCategory' => 1,
            'InvType' => '07',
        ], $now);
        if ($reply['RtnCode'] !== 1) {
            throw new ApiException(AdminText::t('查詢字軌未成功：%s', Issuer::reply($reply)), answered: true);
        }

        return self::remaining($reply['InvoiceInfo'] ?? null, $this->config->productServiceId);
    }

    /** @return bool 通知信或 Webhook 是否已送達 */
    private function alert(string $subject, string $html, int $now): bool
    {
        $sent = false;
        if ($this->config->notifyTracks && $this->notifier !== null) {
            try {
                $sent = $this->notifier->notify($subject, $html);
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay 電子發票：字軌提醒未能寄出（' . get_class($e) . '）');
                }
            }
        }

        return Webhook::push($this->webhook, Webhook::INVOICE, $subject, $html, $now) || $sent;
    }

    private static function number(mixed $value): ?int
    {
        $text = self::string($value);

        return ctype_digit($text) && strlen($text) <= 8 ? (int) $text : null;
    }

    private static function string(mixed $value): string
    {
        return is_scalar($value) ? trim((string) $value) : '';
    }
}
