<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 信用卡撥款對帳：下載綠界的信用卡撥款對帳檔，彙總撥款金額與手續費，並與模組的交易紀錄比對。由 WHMCS 排程執行。
 *
 * 每次對帳一個撥款入帳日，由前一日起，未完成的日期於之後的排程補查。
 * 無法取得對帳檔時當日重試數次，仍未取得者於次日再試。
 * 綠界於撥款入帳日的下一個銀行營業日 14:00 後提供資料，之前的查詢沒有資料；
 * 沒有資料的日期於之後每日再次查詢，至同一日取得較晚日期的資料或超過可補查的天數為止。
 * 對帳檔不含檢查碼，結果僅寫入 Gateway Log 並通知管理員，不據以入帳或退款。
 * 綠界的測試環境不提供此對帳檔，測試模式不執行。
 *
 * @see https://developers.ecpay.com.tw/2898/
 */
final class FundingCheck
{
    /** 各特店對帳進度在狀態紀錄表中的名稱前綴。 */
    public const RUN_STATE = 'funding:';

    /** 各特店各月份的撥款累計在狀態紀錄表中的名稱前綴（接特店編號與月份），以及保留的時間（秒）。 */
    public const MONTH_PREFIX = 'fund-sum:';
    public const MONTH_KEEP_SECONDS = 800 * 86400;

    /** 每日開始對帳的時間（臺灣時間，時）。綠界於銀行營業日 14:00 後提供資料。 */
    private const START_HOUR = 15;

    /** 可補查的天數，含前一日。須長於連續假期，假期前的撥款入帳日於假期後才有資料。 */
    private const BACKFILL_DAYS = 14;

    /** 下載失敗時每個日期當日的嘗試次數與間隔（秒）。 */
    private const MAX_TRIES = 3;
    private const RETRY_SECONDS = 1800;

    private const MAX_LISTED = 30;

    /** 逾期日期每次整理的天數上限。 */
    private const MAX_SETTLED = 60;

    private const DAY_STATE = 'funding-day';

    /** 下載中的登記在狀態紀錄表中的名稱前綴，以及登記的有效時間（秒）。 */
    public const LOCK_PREFIX = 'funding-lock:';
    private const LOCK_SECONDS = 600;

    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly Ledger $ledger,
        private readonly EcpayApi $api,
        private readonly ?Alerts $alerts = null,
    ) {
    }

    /**
     * 排程進入點。每次排程至多下載一個對帳檔。
     */
    public static function runAll(int $now): void
    {
        $taipei = self::taipei($now);
        if ((int) $taipei->format('G') < self::START_HOUR) {
            return;
        }

        $state = StateStore::fromWhmcs();
        $today = $taipei->format('Y-m-d');
        if ($state->get(self::DAY_STATE) === $today) {
            return;
        }

        $store = TradeStore::fromWhmcs();
        $merchants = StatementCheck::merchants(
            $store,
            static fn (Settings $settings): bool => $settings->fundingStatement && !$settings->testMode
        );

        $api = new EcpayApi(new CurlHttpClient());
        $unfinished = false;

        foreach ($merchants as $merchant) {
            $check = new self(
                $merchant['settings'],
                $store,
                $state,
                $merchant['ledger'],
                $api,
                Alerts::forSettings($merchant['settings'])
            );

            $check->settle($now);
            $next = $check->next($now);
            if ($next === null) {
                continue;
            }

            $unfinished = true;
            if (!$next['wait']) {
                if (self::acquire($state, $merchant['settings']->merchantId, $next['date'], $now)) {
                    $check->run($next['date'], $now);
                }
                break;
            }
        }

        if (!$unfinished) {
            $state->put(self::DAY_STATE, $today, $now);
        }
    }

    /**
     * 登記即將下載指定撥款入帳日的對帳檔。同一特店的同一日期於 10 分鐘內僅第一次登記回傳 true，
     * 排程重疊執行時其餘的一方不下載。
     */
    public static function acquire(StateStore $state, string $merchantId, string $date, int $now): bool
    {
        $prefix = self::LOCK_PREFIX . $merchantId . ':' . $date . ':';
        $name = $prefix . intdiv($now, self::LOCK_SECONDS);

        if (self::locked($state, $prefix, $name, $now) || !$state->claim($name, $now)) {
            return false;
        }

        // 登記後再確認一次，同時登記於相鄰時段的雙方皆不下載。
        return !self::locked($state, $prefix, $name, $now);
    }

    /**
     * 是否有其他尚在有效時間內的登記。
     *
     * @phpstan-impure
     */
    private static function locked(StateStore $state, string $prefix, string $own, int $now): bool
    {
        foreach ($state->recent($prefix, 5) as $lock) {
            if ($lock['name'] !== $own && abs($now - $lock['updatedAt']) < self::LOCK_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /**
     * 下一個待對帳的撥款入帳日。尚未查詢過的日期優先，其次為先前沒有資料或未能取得對帳檔的日期，各由舊至新。
     * 當日已查詢且沒有資料、或當日已放棄的日期於次日再查詢。
     *
     * @return array{date: string, wait: bool}|null 當日沒有待對帳的日期時回傳 null；wait 表示下載失敗後尚在等待重試
     */
    public function next(int $now): ?array
    {
        $today = self::taipei($now)->format('Y-m-d');
        $progress = $this->progress();
        $again = null;
        $date = null;

        foreach (self::dates($progress['since'], $now) as $day) {
            if (isset($progress['done'][$day])
                || ($progress['empty'][$day]['on'] ?? '') === $today
                || ($progress['failed'][$day] ?? '') === $today
            ) {
                continue;
            }
            if (isset($progress['empty'][$day]) || isset($progress['failed'][$day])) {
                $again ??= $day;
                continue;
            }

            $date = $day;
            break;
        }

        $date ??= $again;
        if ($date === null) {
            return null;
        }

        return [
            'date' => $date,
            'wait' => $progress['day'] === $date
                && $progress['tries'] > 0
                && $progress['at'] <= $now
                && $now - $progress['at'] < self::RETRY_SECONDS,
        ];
    }

    /**
     * 超過可補查天數的日期：沒有資料者記錄為沒有撥款資料，未能取得對帳檔與未及查詢者各記錄一筆。
     */
    public function settle(int $now): void
    {
        $progress = $this->progress();
        if ($progress['since'] === '') {
            return;
        }

        $first = self::dates($progress['since'], $now)[0] ?? self::taipei($now)->format('Y-m-d');
        if ($progress['since'] >= $first) {
            return;
        }

        $empty = [];
        $failed = [];
        $missed = [];
        $zone = new \DateTimeZone('Asia/Taipei');
        $day = \DateTimeImmutable::createFromFormat('!Y-m-d', $progress['since'], $zone);
        for ($count = 0; $day !== false && $count < self::MAX_SETTLED && $day->format('Y-m-d') < $first; $count++) {
            $date = $day->format('Y-m-d');
            if (isset($progress['empty'][$date])) {
                $empty[$date] = $progress['empty'][$date]['message'];
            } elseif (isset($progress['failed'][$date])) {
                $failed[] = $date;
            } elseif (!isset($progress['done'][$date])) {
                $missed[] = $date;
            }
            $day = $day->modify('+1 day');
        }

        $keep = static fn (string $date): bool => $date >= $first;
        $progress['done'] = array_filter($progress['done'], $keep, ARRAY_FILTER_USE_KEY);
        $progress['empty'] = array_filter($progress['empty'], $keep, ARRAY_FILTER_USE_KEY);
        $progress['failed'] = array_filter($progress['failed'], $keep, ARRAY_FILTER_USE_KEY);
        $progress['since'] = $first;
        $this->save($progress, $now);

        foreach ($empty as $date => $message) {
            $this->logEmpty((string) $date, $message);
        }
        foreach (['撥款對帳：未能取得對帳檔，已超過可查詢的期間' => $failed, '撥款對帳：未及查詢，已超過可查詢的期間' => $missed] as $status => $dates) {
            if ($dates !== []) {
                $this->log(
                    [
                        'MerchantID' => $this->settings->merchantId,
                        'FundingDate' => count($dates) === 1 ? $dates[0] : $dates[0] . '～' . $dates[count($dates) - 1],
                        'Days' => (string) count($dates),
                    ],
                    $status
                );
            }
        }
    }

    /**
     * 下載並比對指定撥款入帳日的對帳檔。
     *
     * 沒有資料時，僅在同一日已取得較晚日期的資料後視為確定，否則於次日再查詢。
     *
     * @param string $date 撥款入帳日期（yyyy-MM-dd，臺灣時間）
     *
     * @return array{rows: int, matched: int, others: int, refunds: int, gross: int, refunded: int, fee: int, handling: int, payout: int, new: list<string>, repeated: int}|null
     *         無法取得對帳檔時回傳 null
     */
    public function run(string $date, int $now): ?array
    {
        $progress = $this->progress();
        if ($progress['since'] === '') {
            $progress['since'] = $date;
        }
        $progress['tries'] = ($progress['day'] === $date ? $progress['tries'] : 0) + 1;
        $progress['day'] = $date;
        $progress['at'] = $now;
        $this->save($progress, $now);

        try {
            $parsed = Funding::parse($this->api->funding($this->settings, $date));
        } catch (ApiException $e) {
            $this->failed($progress, $date, $e->answered
                ? '回應內容不是撥款對帳檔'
                : '無法連線至綠界或回應異常（' . $e->getMessage() . '）', $now);

            return null;
        }

        try {
            return $this->apply($progress, $parsed, $date, $now);
        } catch (\Throwable $e) {
            $this->failed($progress, $date, '處理對帳檔時發生錯誤（' . get_class($e) . '）', $now);

            return null;
        }
    }

    /**
     * 依對帳檔的內容更新進度、寫入紀錄並通知。
     *
     * @param array{since: string, done: array<string, true>, empty: array<string, array{on: string, message: ?string}>, failed: array<string, string>, served: array{on: string, date: string}, noted: array{on: string, replies: list<string>}, day: string, tries: int, at: int, result: array<string, mixed>|null} $progress
     * @param array{rows: list<array{orderNo: string, authNo: string, closeNo: string, amount: int, fee: int, handling: int, payout: int}>, message: ?string, unparsed: int} $parsed
     *
     * @return array{rows: int, matched: int, others: int, refunds: int, gross: int, refunded: int, fee: int, handling: int, payout: int, new: list<string>, repeated: int}
     */
    private function apply(array $progress, array $parsed, string $date, int $now): array
    {
        $today = self::taipei($now)->format('Y-m-d');
        $progress['tries'] = 0;
        unset($progress['failed'][$date]);
        $result = $this->compare($parsed['rows'], $now);

        if ($parsed['rows'] === [] && $parsed['unparsed'] === 0) {
            if ($progress['served']['on'] === $today && $progress['served']['date'] > $date) {
                $progress['done'][$date] = true;
                unset($progress['empty'][$date]);
                $this->save($progress, $now);
                $this->logEmpty($date, $parsed['message']);

                return $result;
            }

            $progress['empty'][$date] = ['on' => $today, 'message' => $parsed['message']];
            $reply = $parsed['message'] === null ? null : substr(hash('sha256', $parsed['message']), 0, 16);
            $noted = $progress['noted']['on'] === $today ? $progress['noted']['replies'] : [];
            $fresh = $reply !== null && !in_array($reply, $noted, true);
            if ($fresh) {
                $progress['noted'] = ['on' => $today, 'replies' => [...$noted, $reply]];
            }
            $this->save($progress, $now);
            if ($fresh) {
                $this->replied($date, (string) $parsed['message'], (string) $reply, $now);
            }

            return $result;
        }

        $progress['done'][$date] = true;
        unset($progress['empty'][$date]);
        if ($progress['served']['on'] !== $today || $progress['served']['date'] < $date) {
            $progress['served'] = ['on' => $today, 'date' => $date];
        }

        // 同一日稍早查詢而沒有資料、且早於此日期者，確定沒有撥款資料。
        $confirmed = [];
        foreach ($progress['empty'] as $day => $info) {
            if ($info['on'] === $today && $day < $date) {
                $confirmed[$day] = $info['message'];
                $progress['done'][$day] = true;
                unset($progress['empty'][$day]);
            }
        }

        if ($result['rows'] > 0) {
            try {
                $this->accumulate($date, $result, $now);
            } catch (\Throwable) {
                // 僅供月結報表顯示
            }
        }

        if ($result['rows'] > 0 && $date >= (string) ($progress['result']['date'] ?? '')) {
            $progress['result'] = [
                'date' => $date,
                'rows' => $result['rows'],
                'gross' => $result['gross'],
                'refunded' => $result['refunded'],
                'fee' => $result['fee'] + $result['handling'],
                'payout' => $result['payout'],
            ];
        }
        $this->save($progress, $now);

        foreach ($confirmed as $day => $message) {
            $this->logEmpty((string) $day, $message);
        }

        $entry = [
            'MerchantID' => $this->settings->merchantId,
            'FundingDate' => $date,
            'Rows' => (string) $result['rows'],
            'TradeAmount' => self::money($result['gross'] * 100),
            'RefundAmount' => self::money($result['refunded'] * 100),
            'Fee' => self::money($result['fee']),
            'HandlingFee' => self::money($result['handling']),
            'Payout' => self::money($result['payout']),
            'Matched' => (string) $result['matched'],
            'Refunds' => (string) $result['refunds'],
            'NotThisModule' => (string) $result['others'],
            'ReportedBefore' => (string) $result['repeated'],
        ];
        if ($parsed['unparsed'] > 0) {
            $entry['Unparsed'] = (string) $parsed['unparsed'];
        }
        foreach (array_slice($result['new'], 0, self::MAX_LISTED) as $index => $line) {
            $entry['Diff' . ($index + 1)] = $line;
        }

        $count = count($result['new']);
        $this->log($entry, match (true) {
            $parsed['unparsed'] > 0 => '撥款對帳：對帳檔有 ' . $parsed['unparsed'] . ' 列無法解析，未計入彙總'
                . ($count === 0 ? '' : '；另發現 ' . $count . ' 筆差異') . '，需人工確認',
            $count === 0 => '撥款對帳：未發現新的差異',
            default => '撥款對帳：發現 ' . $count . ' 筆差異，需人工確認',
        });

        if ($parsed['unparsed'] > 0) {
            $this->alerts?->raise(
                Alerts::FUNDING_FAILED,
                $this->settings->merchantId . ':unparsed:' . $date,
                '綠界的信用卡撥款對帳檔有 ' . $parsed['unparsed'] . ' 列無法解析，這些交易未計入彙總，也未與 WHMCS 的紀錄比對。',
                ['特店編號' => $this->settings->merchantId, '撥款入帳日' => $date],
                $now
            );
        }

        if ($count > 0) {
            $details = array_slice($result['new'], 0, self::MAX_LISTED);
            if ($count > self::MAX_LISTED) {
                $details[] = '其餘 ' . ($count - self::MAX_LISTED) . ' 筆未列出';
            }

            $this->alerts?->raise(
                Alerts::FUNDING_DIFF,
                $this->settings->merchantId . ':' . $date,
                '綠界的信用卡撥款對帳檔與 WHMCS 的紀錄有 ' . $count . ' 筆差異。',
                [
                    '特店編號' => $this->settings->merchantId,
                    '撥款入帳日' => $date,
                    '筆數' => $result['rows'] . ' 筆',
                    '撥款金額' => self::money($result['payout']),
                    '手續費' => self::money($result['fee'] + $result['handling']),
                ],
                $now,
                $details
            );
        }

        return $result;
    }

    /**
     * 無法取得對帳檔：記錄並於稍後重試，達當日的嘗試次數上限時於次日再試，並通知。
     *
     * 當日已有日期達上限時，其餘日期各嘗試一次。同一特店每日至多通知一次。
     *
     * @param array{failed: array<string, string>, tries: int, ...} $progress
     */
    private function failed(array $progress, string $date, string $failure, int $now): void
    {
        $today = self::taipei($now)->format('Y-m-d');
        $limit = in_array($today, $progress['failed'], true) ? 1 : self::MAX_TRIES;
        $last = $progress['tries'] >= $limit;
        $this->log(
            ['MerchantID' => $this->settings->merchantId, 'FundingDate' => $date, 'Attempt' => $progress['tries'] . '/' . $limit],
            '撥款對帳：無法取得對帳檔，' . $failure . ($last ? '。今日不再嘗試，次日再試' : '。約 30 分鐘後重試')
        );
        if (!$last) {
            return;
        }

        $progress['failed'][$date] = $today;
        $progress['tries'] = 0;
        $this->save($progress, $now);

        $this->alerts?->raise(
            Alerts::FUNDING_FAILED,
            $this->settings->merchantId . ':failed:' . $today,
            '無法取得綠界的信用卡撥款對帳檔。原因：' . $failure . '。今日不再嘗試，次日起每日再試，至撥款入帳日後 '
                . self::BACKFILL_DAYS . ' 日為止。',
            ['特店編號' => $this->settings->merchantId, '撥款入帳日' => $date],
            $now
        );
    }

    /**
     * 綠界回覆訊息而沒有撥款資料：寫入紀錄，同一訊息每日記錄一次、僅通知一次。該日期於次日再查詢。
     */
    private function replied(string $date, string $message, string $reply, int $now): void
    {
        $this->log(
            ['MerchantID' => $this->settings->merchantId, 'FundingDate' => $date, 'Reply' => $message],
            '撥款對帳：綠界未提供撥款資料，將於次日再次查詢'
        );

        $this->alerts?->raise(
            Alerts::FUNDING_FAILED,
            $this->settings->merchantId . ':reply:' . $reply,
            '下載信用卡撥款對帳檔時，綠界回覆：' . $message . '。模組未取得撥款資料，將於次日再次查詢。',
            ['特店編號' => $this->settings->merchantId, '撥款入帳日' => $date],
            $now
        );
    }

    private function logEmpty(string $date, ?string $message): void
    {
        $this->log(
            ['MerchantID' => $this->settings->merchantId, 'FundingDate' => $date] + ($message === null ? [] : ['Reply' => $message]),
            '撥款對帳：此日期沒有撥款資料'
        );
    }

    /**
     * 可對帳的撥款入帳日，由舊至新，至前一日為止。尚未對帳過時僅有前一日。
     *
     * @return list<string>
     */
    private static function dates(string $since, int $now): array
    {
        $latest = self::taipei($now)->setTime(0, 0)->modify('-1 day');
        $first = $latest;
        if ($since !== '') {
            $from = \DateTimeImmutable::createFromFormat('!Y-m-d', $since, new \DateTimeZone('Asia/Taipei'));
            $oldest = $latest->modify('-' . (self::BACKFILL_DAYS - 1) . ' days');
            $first = $from === false || $from > $latest ? $latest : max($from, $oldest);
        }

        $dates = [];
        for ($day = $first; $day <= $latest; $day = $day->modify('+1 day')) {
            $dates[] = $day->format('Y-m-d');
        }

        return $dates;
    }

    /**
     * 彙總對帳檔並與模組、WHMCS 的紀錄比對。先前已回報的差異不重複列出。
     *
     * 訂單編號先以特店交易編號比對，查無時再以綠界交易編號比對；皆查無者視為其他系統的交易。
     * 金額 gross、refunded 的單位為元，fee、handling、payout 的單位為分。
     *
     * @param list<array{orderNo: string, authNo: string, closeNo: string, amount: int, fee: int, handling: int, payout: int}> $rows
     *
     * @return array{rows: int, matched: int, others: int, refunds: int, gross: int, refunded: int, fee: int, handling: int, payout: int, new: list<string>, repeated: int}
     */
    public function compare(array $rows, int $now): array
    {
        $numbers = array_column($rows, 'orderNo');
        $byMerchantNo = $this->store->tradesByNumbers($this->settings->merchantId, $numbers);
        $byTradeNo = $this->store->tradesByTradeNos(
            $this->settings->merchantId,
            array_values(array_diff($numbers, array_map('strval', array_keys($byMerchantNo))))
        );

        $totals = ['gross' => 0, 'refunded' => 0, 'fee' => 0, 'handling' => 0, 'payout' => 0];
        $matched = 0;
        $others = 0;
        $refunds = 0;
        $differences = [];

        foreach ($rows as $row) {
            $totals[$row['amount'] > 0 ? 'gross' : 'refunded'] += abs($row['amount']);
            $totals['fee'] += $row['fee'];
            $totals['handling'] += $row['handling'];
            $totals['payout'] += $row['payout'];

            $trade = $byMerchantNo[$row['orderNo']] ?? null;
            $merchantTradeNo = $row['orderNo'];
            if ($trade === null && isset($byTradeNo[$row['orderNo']])) {
                $trade = $byTradeNo[$row['orderNo']];
                $merchantTradeNo = $trade['merchantTradeNo'];
            }
            if ($trade === null) {
                $others++;
                continue;
            }
            if ($trade['simulated']) {
                continue;
            }

            $label = '交易 ' . $merchantTradeNo . '（帳單 #' . $trade['invoiceId'] . '）';

            if ($row['amount'] < 0) {
                $refunds++;
                if ($this->store->refundedAmount($trade['invoiceId']) <= 0) {
                    $differences['fund-refund:' . $merchantTradeNo . ($row['closeNo'] === '' ? '' : '.' . $row['closeNo'])]
                        = '綠界有退款、WHMCS 沒有退款交易：' . $label . '退款 NT$ ' . number_format(abs($row['amount']));
                }
                continue;
            }

            if ($trade['amount'] !== $row['amount']) {
                $differences['fund-amount:' . $merchantTradeNo] = '撥款檔的交易金額不符：' . $label
                    . '撥款檔為 NT$ ' . number_format($row['amount']) . '，模組紀錄為 NT$ ' . number_format($trade['amount']);
                continue;
            }
            if ($trade['status'] !== TradeStore::STATUS_PAID
                && ($trade['tradeNo'] === '' || !$this->store->transactionExists($trade['tradeNo']))
            ) {
                $differences['fund-unbooked:' . $merchantTradeNo] = '綠界已撥款、WHMCS 未入帳：' . $label
                    . 'NT$ ' . number_format($row['amount']);
                continue;
            }

            $matched++;
        }

        $new = [];
        $repeated = 0;
        foreach ($differences as $key => $line) {
            if (StatementCheck::register($this->state, $key, $now)) {
                $new[] = $line;
            } else {
                $repeated++;
            }
        }

        return [
            'rows' => count($rows),
            'matched' => $matched,
            'others' => $others,
            'refunds' => $refunds,
        ] + $totals + [
            'new' => $new,
            'repeated' => $repeated,
        ];
    }

    /** 以分為單位的金額的顯示文字。 */
    /**
     * 將撥款入帳日的彙總計入該月份的累計。同一日期重複對帳時以最近一次為準。
     *
     * @param array{rows: int, gross: int, refunded: int, fee: int, handling: int, payout: int, ...} $result
     */
    private function accumulate(string $date, array $result, int $now): void
    {
        $name = self::MONTH_PREFIX . $this->settings->merchantId . ':' . substr($date, 0, 7);
        $days = json_decode((string) $this->state->read($name), true);
        $days = is_array($days) ? $days : [];
        $days[$date] = [$result['rows'], $result['gross'], $result['refunded'], $result['fee'] + $result['handling'], $result['payout']];
        ksort($days);

        $this->state->put($name, json_encode($days, JSON_THROW_ON_ERROR), $now);
    }

    /**
     * 各特店各月份的撥款累計，依撥款入帳日計。金額單位同 compare()：交易金額與退款金額為元，手續費與撥款金額為分。
     *
     * @return list<array{merchantId: string, month: string, days: int, rows: int, gross: int, refunded: int, fee: int, payout: int}>
     */
    public static function monthly(StateStore $state): array
    {
        $months = [];
        foreach ($state->recent(self::MONTH_PREFIX, 200) as $record) {
            $parts = explode(':', substr($record['name'], strlen(self::MONTH_PREFIX)), 2);
            $days = json_decode($record['value'], true);
            if (count($parts) !== 2 || preg_match('/\A[0-9]{4}-[0-9]{2}\z/', $parts[1]) !== 1 || !is_array($days)) {
                continue;
            }

            $sum = ['merchantId' => $parts[0], 'month' => $parts[1], 'days' => 0, 'rows' => 0, 'gross' => 0, 'refunded' => 0, 'fee' => 0, 'payout' => 0];
            foreach ($days as $day) {
                if (!is_array($day) || count($day) !== 5 || array_filter($day, 'is_int') !== $day) {
                    continue;
                }
                $sum['days']++;
                $sum['rows'] += $day[0];
                $sum['gross'] += $day[1];
                $sum['refunded'] += $day[2];
                $sum['fee'] += $day[3];
                $sum['payout'] += $day[4];
            }
            if ($sum['days'] > 0) {
                $months[] = $sum;
            }
        }

        usort($months, static fn (array $a, array $b): int => [$b['month'], $a['merchantId']] <=> [$a['month'], $b['merchantId']]);

        return $months;
    }

    public static function money(int $cents): string
    {
        return ($cents < 0 ? '-' : '') . 'NT$ ' . number_format(abs($cents) / 100, $cents % 100 === 0 ? 0 : 2);
    }

    /**
     * 特店的對帳進度。
     *
     * since 為可對帳範圍的起始日期；done 為已完成的日期；empty 為沒有資料、待再次查詢的日期，on 為查詢當日；
     * failed 為未能取得對帳檔的日期與放棄當日；served 為最近一次取得資料的查詢日與其撥款入帳日；
     * noted 為當日已記錄的綠界回覆訊息；day、tries、at 為下載失敗的重試狀態；result 為最近一個有資料的撥款入帳日的彙總。
     *
     * @return array{since: string, done: array<string, true>, empty: array<string, array{on: string, message: ?string}>, failed: array<string, string>, served: array{on: string, date: string}, noted: array{on: string, replies: list<string>}, day: string, tries: int, at: int, result: array<string, mixed>|null}
     */
    private function progress(): array
    {
        $saved = json_decode((string) $this->state->read(self::RUN_STATE . $this->settings->merchantId), true);
        $saved = is_array($saved) ? $saved : [];
        $date = static fn (mixed $value): string
            => is_string($value) && preg_match('/\A[0-9]{4}-[0-9]{2}-[0-9]{2}\z/', $value) === 1 ? $value : '';

        $done = [];
        foreach (is_array($saved['done'] ?? null) ? $saved['done'] : [] as $day) {
            if ($date($day) !== '') {
                $done[$date($day)] = true;
            }
        }

        $empty = [];
        foreach (is_array($saved['empty'] ?? null) ? $saved['empty'] : [] as $day => $info) {
            if ($date($day) !== '' && is_array($info) && $date($info['on'] ?? null) !== '') {
                $empty[$date($day)] = [
                    'on' => $date($info['on']),
                    'message' => is_string($info['message'] ?? null) ? Statement::clean($info['message']) : null,
                ];
            }
        }

        $failed = [];
        foreach (is_array($saved['failed'] ?? null) ? $saved['failed'] : [] as $day => $on) {
            if ($date($day) !== '' && $date($on) !== '') {
                $failed[$date($day)] = $date($on);
            }
        }

        $served = is_array($saved['served'] ?? null) ? $saved['served'] : [];
        $noted = is_array($saved['noted'] ?? null) ? $saved['noted'] : [];
        $replies = [];
        foreach (is_array($noted['replies'] ?? null) ? $noted['replies'] : [] as $reply) {
            if (is_string($reply) && preg_match('/\A[0-9a-f]{16}\z/', $reply) === 1 && count($replies) < self::BACKFILL_DAYS) {
                $replies[] = $reply;
            }
        }

        return [
            'since' => $date($saved['since'] ?? null),
            'done' => $done,
            'empty' => $empty,
            'failed' => $failed,
            'served' => ['on' => $date($served['on'] ?? null), 'date' => $date($served['date'] ?? null)],
            'noted' => ['on' => $date($noted['on'] ?? null), 'replies' => $replies],
            'day' => $date($saved['day'] ?? null),
            'tries' => is_int($saved['tries'] ?? null) ? $saved['tries'] : 0,
            'at' => is_int($saved['at'] ?? null) ? $saved['at'] : 0,
            'result' => is_array($saved['result'] ?? null) ? $saved['result'] : null,
        ];
    }

    /**
     * @param array<string, mixed> $progress
     */
    private function save(array $progress, int $now): void
    {
        $progress['done'] = array_keys($progress['done']);

        $this->state->put(
            self::RUN_STATE . $this->settings->merchantId,
            json_encode($progress, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            $now
        );
    }

    /**
     * @param array<string, string> $data
     */
    private function log(array $data, string $status): void
    {
        try {
            $this->ledger->log($data, $status);
        } catch (\Throwable) {
            // 紀錄寫入失敗不影響對帳
        }
    }

    private static function taipei(int $now): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'));
    }
}
