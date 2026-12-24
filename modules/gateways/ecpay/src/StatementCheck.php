<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 每日對帳：下載綠界的對帳媒體檔，與模組的交易紀錄及 WHMCS 的入帳紀錄比對。由 WHMCS 排程執行。
 *
 * 對帳檔不含檢查碼，結果僅寫入 Gateway Log 並通知管理員，不據以入帳或退款。
 * 同一筆差異僅回報一次；管理員於總覽頁標示為已處理的差異不再計入待處理事項，亦不重複回報。
 * 收過模擬付款通知的交易不列入差異。
 *
 * @see https://developers.ecpay.com.tw/2896/
 */
final class StatementCheck
{
    /** 已回報的差異在狀態紀錄表中的名稱前綴。 */
    public const STATE_PREFIX = 'diff:';

    /** 已標示為已處理的差異在狀態紀錄表中的名稱前綴。 */
    public const DONE_PREFIX = 'diff-done:';

    /** 差異種類與識別值合計的長度上限，加上任一前綴皆不超過紀錄名稱的長度。 */
    private const RECORD_MAX = 90;

    /** 對帳範圍：執行日之前的天數（依付款日期）。 */
    public const DAYS = 3;

    /** 每日開始對帳的時間（臺灣時間，時）。 */
    private const START_HOUR = 3;

    /** 下載失敗時的每日嘗試次數與間隔（秒）。 */
    private const MAX_TRIES = 3;
    private const RETRY_SECONDS = 1800;

    /** 比對模組已入帳交易時，區間兩端各保留的時間（秒）。 */
    private const EDGE_SECONDS = 300;

    /** 交易編號中的時間戳可早於對帳日的最長時間（秒），略長於 ATM 最長繳費期限。 */
    private const TRADE_AGE_SECONDS = 90 * 86400;

    private const MAX_LISTED = 30;
    private const MAX_PAID_ROWS = 5000;

    private const RUN_STATE = 'statement:';
    private const DAY_STATE = 'statement-day';

    private const PENDING_DONE = 'done';
    private const PENDING_WAIT = 'wait';
    private const PENDING_DUE = 'due';

    /**
     * 登記一筆差異。已登記或已標示為已處理者回傳 false。
     *
     * @param string $key 差異種類與識別值
     *
     * @throws \Throwable 無法讀取或寫入紀錄時
     */
    public static function register(StateStore $state, string $key, int $now): bool
    {
        $done = self::DONE_PREFIX . $key;
        if ($state->read($done) !== null || !$state->claim(self::STATE_PREFIX . $key, $now)) {
            return false;
        }
        // 登記的同時被標示為已處理者不回報，僅保留已處理的紀錄。
        if ($state->read($done) !== null) {
            $state->remove(self::STATE_PREFIX . $key);

            return false;
        }

        return true;
    }

    /**
     * 將差異標示為已處理。
     *
     * @param string $record 差異種類與識別值，即紀錄名稱去除前綴的部分
     *
     * @return bool 查無該差異時回傳 false
     */
    public static function settle(StateStore $state, string $record): bool
    {
        return self::record($record) && $state->move(self::STATE_PREFIX . $record, self::DONE_PREFIX . $record);
    }

    /** 將已處理的差異還原為未處理。查無該差異時回傳 false。 */
    public static function reopen(StateStore $state, string $record): bool
    {
        return self::record($record) && $state->move(self::DONE_PREFIX . $record, self::STATE_PREFIX . $record);
    }

    private static function record(string $record): bool
    {
        return strlen($record) <= self::RECORD_MAX
            && preg_match('/\A[a-z]+(?:-[a-z]+)*:[0-9A-Za-z:._\-]+\z/', $record) === 1;
    }

    /**
     * @param list<string> $prefixes 同一特店各付款方式設定的交易編號前綴
     */
    public function __construct(
        private readonly Settings $settings,
        private readonly TradeStore $store,
        private readonly StateStore $state,
        private readonly Ledger $ledger,
        private readonly EcpayApi $api,
        private readonly ?Alerts $alerts = null,
        private readonly array $prefixes = [''],
    ) {
    }

    /**
     * 排程進入點。每個特店每日對帳一次；綠界限制每分鐘僅能下載一個對帳檔，每次排程至多下載一次。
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
        $merchants = self::merchants(
            $store,
            static fn (Settings $settings): bool => $settings->dailyStatement && $settings->canRecord()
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
                Alerts::forSettings($merchant['settings']),
                $merchant['prefixes']
            );

            $pending = $check->pending($now);
            if ($pending === self::PENDING_DONE) {
                continue;
            }

            $unfinished = true;
            if ($pending === self::PENDING_DUE) {
                $check->run($now);
                break;
            }
        }

        if (!$unfinished) {
            $state->put(self::DAY_STATE, $today, $now);
        }
    }

    /**
     * 已啟用的付款方式依特店分組，每個特店取第一個符合條件的付款方式設定。沒有符合條件的設定的特店不列入。
     *
     * @param \Closure(Settings): bool $eligible
     *
     * @return list<array{settings: Settings, ledger: Ledger, prefixes: list<string>}> prefixes 為同一特店各付款方式設定的交易編號前綴
     */
    public static function merchants(TradeStore $store, \Closure $eligible): array
    {
        $active = $store->activeGateways();

        /** @var array<string, array{prefixes: list<string>, settings?: Settings, ledger?: Ledger}> $merchants */
        $merchants = [];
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
                if (!$settings->isConfigured()) {
                    continue;
                }

                $key = self::merchantKey($settings);
                $merchants[$key]['prefixes'][] = $settings->invoicePrefix;
                if ($eligible($settings) && !isset($merchants[$key]['settings'])) {
                    $merchants[$key]['settings'] = $settings;
                    $merchants[$key]['ledger'] = new WhmcsLedger($module, (string) ($params['name'] ?? $module));
                }
            } catch (\Throwable $e) {
                if (function_exists('logActivity')) {
                    logActivity('ECPay statement (' . $module . '): ' . get_class($e));
                }
            }
        }

        $selected = [];
        foreach ($merchants as $merchant) {
            if (isset($merchant['settings'], $merchant['ledger'])) {
                $selected[] = [
                    'settings' => $merchant['settings'],
                    'ledger' => $merchant['ledger'],
                    'prefixes' => array_values(array_unique($merchant['prefixes'])),
                ];
            }
        }

        return $selected;
    }

    /**
     * 今日是否仍需對帳。
     *
     * @return string done（已完成或已達嘗試上限）、wait（等待重試）或 due
     */
    public function pending(int $now): string
    {
        $progress = $this->progress($now);
        if ($progress['done'] || $progress['tries'] >= self::MAX_TRIES) {
            return self::PENDING_DONE;
        }

        return $progress['tries'] > 0 && $now - $progress['at'] < self::RETRY_SECONDS
            ? self::PENDING_WAIT
            : self::PENDING_DUE;
    }

    /**
     * 下載並比對一次。
     *
     * @return array{paid: int, matched: int, others: int, new: list<string>, repeated: int}|null 無法取得對帳檔時回傳 null
     */
    public function run(int $now): ?array
    {
        $today = self::taipei($now)->setTime(0, 0);
        $begin = $today->modify('-' . self::DAYS . ' days');
        $end = $today->modify('-1 day');
        $range = $begin->format('Y-m-d') . ' ~ ' . $end->format('Y-m-d');

        $progress = $this->progress($now);
        $tries = $progress['tries'] + 1;
        $this->remember($today->format('Y-m-d'), false, $tries, $now);

        try {
            $parsed = Statement::parse(
                $this->api->statement($this->settings, $begin->format('Y-m-d'), $end->format('Y-m-d'))
            );
            $failure = $parsed['rows'] === [] && $parsed['message'] !== null
                ? '綠界回覆：' . $parsed['message']
                : null;
        } catch (ApiException $e) {
            $parsed = null;
            $failure = $e->answered
                ? '回應內容不是對帳檔'
                : '無法連線至綠界或回應異常（' . $e->getMessage() . '）';
        }

        if ($parsed === null || $failure !== null) {
            $last = $tries >= self::MAX_TRIES;
            $this->log(['Range' => $range, 'Attempt' => $tries . '/' . self::MAX_TRIES], '每日對帳：無法取得對帳檔，'
                . $failure . ($last ? '。今日不再嘗試' : '。約 30 分鐘後重試'));

            if ($last) {
                $this->alerts?->raise(
                    Alerts::STATEMENT_FAILED,
                    self::merchantKey($this->settings) . ':' . $today->format('Y-m-d'),
                    '今日已嘗試 ' . self::MAX_TRIES . ' 次，仍無法取得綠界的對帳媒體檔。原因：' . $failure . '。',
                    ['特店編號' => $this->settings->merchantId, '對帳範圍' => $range],
                    $now
                );
            }

            return null;
        }

        $result = $this->compare($parsed['rows'], $begin->getTimestamp(), $today->getTimestamp() - 1, $now);
        $this->remember($today->format('Y-m-d'), true, $tries, $now);

        $entry = [
            'MerchantID' => $this->settings->merchantId,
            'Range' => $range,
            'EcpayPaid' => (string) $result['paid'],
            'Matched' => (string) $result['matched'],
            'NotThisModule' => (string) $result['others'],
            'ReportedBefore' => (string) $result['repeated'],
        ];
        foreach (array_slice($result['new'], 0, self::MAX_LISTED) as $index => $line) {
            $entry['Diff' . ($index + 1)] = $line;
        }

        $count = count($result['new']);
        $this->log($entry, $count === 0 ? '每日對帳：未發現新的差異' : '每日對帳：發現 ' . $count . ' 筆差異，需人工確認');

        if ($count > 0) {
            $details = array_slice($result['new'], 0, self::MAX_LISTED);
            if ($count > self::MAX_LISTED) {
                $details[] = '其餘 ' . ($count - self::MAX_LISTED) . ' 筆未列出';
            }

            $this->alerts?->raise(
                Alerts::STATEMENT_DIFF,
                self::merchantKey($this->settings) . ':' . $today->format('Y-m-d'),
                '綠界的對帳媒體檔與 WHMCS 的紀錄有 ' . $count . ' 筆差異。',
                [
                    '特店編號' => $this->settings->merchantId,
                    '對帳範圍' => $range . '（付款日期）',
                    '綠界已付款' => $result['paid'] . ' 筆',
                    '相符' => $result['matched'] . ' 筆',
                ],
                $now,
                $details
            );
        }

        return $result;
    }

    /**
     * 比對對帳檔與模組、WHMCS 的紀錄。先前已回報的差異不重複列出。
     *
     * @param list<array{merchantTradeNo: string, tradeNo: string, amount: int, method: string, paid: bool, paidAt: string}> $rows
     * @param int $from  對帳範圍的起始時間
     * @param int $until 對帳範圍的結束時間
     *
     * @return array{paid: int, matched: int, others: int, new: list<string>, repeated: int}
     */
    public function compare(array $rows, int $from, int $until, int $now): array
    {
        $paid = [];
        foreach ($rows as $row) {
            if ($row['paid']) {
                $paid[$row['merchantTradeNo']] = $row;
            }
        }

        $known = $this->store->tradesByNumbers($this->settings->merchantId, array_keys($paid));
        $matched = 0;
        $others = 0;
        $differences = [];

        foreach ($paid as $merchantTradeNo => $row) {
            $merchantTradeNo = (string) $merchantTradeNo;
            $trade = $known[$merchantTradeNo] ?? null;
            $amount = 'NT$ ' . number_format($row['amount']);
            $context = trim($row['method'] . ' ' . $row['paidAt']);

            if ($trade !== null) {
                if ($trade['simulated']) {
                    continue;
                }
                if ($trade['status'] === TradeStore::STATUS_PAID) {
                    if ($trade['amount'] === $row['amount']) {
                        $matched++;
                    } else {
                        $differences['amount:' . $merchantTradeNo] = '金額不符：交易 ' . $merchantTradeNo . '（帳單 #'
                            . $trade['invoiceId'] . '）綠界為 ' . $amount . '，模組紀錄為 NT$ ' . number_format($trade['amount']);
                    }
                    continue;
                }
                if ($row['tradeNo'] !== '' && $this->store->transactionExists($row['tradeNo'])) {
                    $matched++;
                    continue;
                }

                $differences['unbooked:' . $merchantTradeNo] = '綠界已付款、WHMCS 未入帳：交易 ' . $merchantTradeNo
                    . '（帳單 #' . $trade['invoiceId'] . '）' . $amount . ($context === '' ? '' : '，' . $context);
                continue;
            }

            $invoiceId = $this->ownInvoice($merchantTradeNo, $row['amount'], $from);
            if ($invoiceId === null) {
                $others++;
                continue;
            }
            if ($row['tradeNo'] !== '' && $this->store->transactionExists($row['tradeNo'])) {
                $matched++;
                continue;
            }

            $differences['unknown:' . $merchantTradeNo] = '綠界已付款、模組沒有紀錄：交易 ' . $merchantTradeNo
                . '（交易編號對應帳單 #' . $invoiceId . '）' . $amount . ($context === '' ? '' : '，' . $context);
        }

        $booked = $this->store->paidBetween(
            $this->settings->merchantId,
            $from + self::EDGE_SECONDS,
            $until - self::EDGE_SECONDS,
            self::MAX_PAID_ROWS
        );
        foreach ($booked as $trade) {
            if (!isset($paid[$trade['merchantTradeNo']])) {
                $differences['absent:' . $trade['merchantTradeNo']] = 'WHMCS 已入帳、綠界對帳檔沒有：交易 '
                    . $trade['merchantTradeNo'] . '（帳單 #' . $trade['invoiceId'] . '）NT$ ' . number_format($trade['amount'])
                    . '，綠界交易編號 ' . $trade['tradeNo'];
            }
        }

        $new = [];
        $repeated = 0;
        foreach ($differences as $key => $line) {
            if (self::register($this->state, $key, $now)) {
                $new[] = $line;
            } else {
                $repeated++;
            }
        }

        return [
            'paid' => count($paid),
            'matched' => $matched,
            'others' => $others,
            'new' => $new,
            'repeated' => $repeated,
        ];
    }

    /**
     * 交易編號符合本模組的格式（前綴＋10 位時間戳＋帳單編號）、時間戳合理，
     * 且對應的帳單存在、金額不超過帳單總額時，回傳帳單編號。
     *
     * 同一特店編號可能另供其他系統使用，不符合條件的交易視為其他系統的交易。
     */
    private function ownInvoice(string $merchantTradeNo, int $amount, int $from): ?int
    {
        foreach ($this->prefixes as $prefix) {
            $prefix = (string) preg_replace('/[^0-9A-Za-z]/', '', $prefix);
            for ($digits = 1; $digits <= 10; $digits++) {
                $kept = substr($prefix, 0, max(0, Checkout::TRADE_NO_MAX - 10 - $digits));
                $pattern = '/\A' . preg_quote($kept, '/') . '([0-9]{10})([1-9][0-9]{' . ($digits - 1) . '})\z/';
                if (preg_match($pattern, $merchantTradeNo, $m) !== 1) {
                    continue;
                }

                $createdAt = (int) $m[1];
                if ($createdAt < $from - self::TRADE_AGE_SECONDS || $createdAt > $from + (self::DAYS + 1) * 86400) {
                    continue;
                }

                $invoiceId = (int) $m[2];
                $amounts = $this->store->invoiceAmounts($invoiceId);
                if ($amounts !== null && $amount <= (int) ceil((float) $amounts['total'])) {
                    return $invoiceId;
                }
            }
        }

        return null;
    }

    /**
     * @return array{done: bool, tries: int, at: int} 今日的對帳進度
     */
    private function progress(int $now): array
    {
        $saved = json_decode((string) $this->state->get(self::RUN_STATE . self::merchantKey($this->settings)), true);
        if (!is_array($saved) || ($saved['day'] ?? '') !== self::taipei($now)->format('Y-m-d')) {
            return ['done' => false, 'tries' => 0, 'at' => 0];
        }

        return [
            'done' => ($saved['done'] ?? false) === true,
            'tries' => is_int($saved['tries'] ?? null) ? $saved['tries'] : 0,
            'at' => is_int($saved['at'] ?? null) ? $saved['at'] : 0,
        ];
    }

    private function remember(string $day, bool $done, int $tries, int $now): void
    {
        $this->state->put(
            self::RUN_STATE . self::merchantKey($this->settings),
            json_encode(['day' => $day, 'done' => $done, 'tries' => $tries, 'at' => $now], JSON_THROW_ON_ERROR),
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

    private static function merchantKey(Settings $settings): string
    {
        return $settings->merchantId . ($settings->testMode ? '-stage' : '');
    }

    private static function taipei(int $now): \DateTimeImmutable
    {
        return (new \DateTimeImmutable('@' . $now))->setTimezone(new \DateTimeZone('Asia/Taipei'));
    }
}
