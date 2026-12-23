<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 解析綠界的特店對帳媒體檔（CSV）。
 *
 * 欄位以標題列的名稱對應，不依賴欄位順序。內容不含檢查碼，僅供查核。
 *
 * @see https://developers.ecpay.com.tw/2896/
 */
final class Statement
{
    /** 對帳檔中表示已付款的文字。 */
    private const PAID = '已付款';

    private const MESSAGE_MAX = 100;

    /** 用途 => 各版本格式的欄位名稱 */
    private const COLUMNS = [
        'merchantTradeNo' => ['特店訂單編號', '廠商訂單編號'],
        'tradeNo' => ['綠界交易序號', '綠界訂單編號'],
        'amount' => ['交易金額'],
        'method' => ['付款方式'],
        'result' => ['付款結果', '付款狀態'],
        'paidAt' => ['付款日期'],
    ];

    private const REQUIRED = ['merchantTradeNo', 'tradeNo', 'amount', 'result'];

    /**
     * 回傳的 message 為綠界於檔案中回覆的訊息（例如下載過於頻繁），沒有時為 null。
     *
     * @return array{rows: list<array{merchantTradeNo: string, tradeNo: string, amount: int, method: string, paid: bool, paidAt: string}>, message: ?string}
     *
     * @throws ApiException 內容不是對帳檔
     */
    public static function parse(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        if ($csv === '' || !mb_check_encoding($csv, 'UTF-8')) {
            throw new ApiException('The statement is empty or not UTF-8', answered: true);
        }

        $lines = preg_split('/\r\n|\n|\r/', $csv) ?: [];
        $header = array_shift($lines);
        $columns = self::columns(self::fields((string) $header));
        foreach (self::REQUIRED as $name) {
            if (!isset($columns[$name])) {
                throw new ApiException('The statement has no recognised header', answered: true);
            }
        }

        $rows = [];
        $message = null;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $fields = self::fields($line);
            $value = static fn (string $name): string
                => isset($columns[$name]) ? trim($fields[$columns[$name]] ?? '') : '';

            $merchantTradeNo = $value('merchantTradeNo');
            $amount = $value('amount');

            if (preg_match('/\A[0-9A-Za-z]{1,20}\z/', $merchantTradeNo) !== 1
                || preg_match('/\A([1-9][0-9]{0,8})(?:\.0+)?\z/', $amount, $m) !== 1
            ) {
                // 非交易資料的列為綠界回覆的訊息，取最後一個有內容的欄位。
                $message = self::message($fields) ?? $message;
                continue;
            }

            $tradeNo = $value('tradeNo');
            $paidAt = $value('paidAt');

            $rows[] = [
                'merchantTradeNo' => $merchantTradeNo,
                'tradeNo' => preg_match('/\A[0-9A-Za-z]{1,20}\z/', $tradeNo) === 1 ? $tradeNo : '',
                'amount' => (int) $m[1],
                'method' => self::clean($value('method')),
                'paid' => $value('result') === self::PAID,
                'paidAt' => preg_match('/\A[0-9\-\/: ]{1,19}\z/', $paidAt) === 1 ? $paidAt : '',
            ];
        }

        return ['rows' => $rows, 'message' => $message];
    }

    /**
     * 拆解一列。欄位可為一般文字、"…" 或 ="…"。
     *
     * @return list<string>
     */
    public static function fields(string $line): array
    {
        $fields = [];
        $length = strlen($line);
        $i = 0;

        while ($i <= $length) {
            if (substr($line, $i, 2) === '="') {
                $i++;
            }

            if (($line[$i] ?? '') === '"') {
                $end = $i + 1;
                $value = '';
                while ($end < $length) {
                    if ($line[$end] === '"') {
                        if (($line[$end + 1] ?? '') === '"') {
                            $value .= '"';
                            $end += 2;
                            continue;
                        }
                        break;
                    }
                    $value .= $line[$end];
                    $end++;
                }
                $fields[] = $value;
                $next = strpos($line, ',', min($end, $length));
                $i = $next === false ? $length + 1 : $next + 1;
                continue;
            }

            $next = strpos($line, ',', $i);
            if ($next === false) {
                $fields[] = substr($line, $i);
                break;
            }
            $fields[] = substr($line, $i, $next - $i);
            $i = $next + 1;
        }

        return $fields;
    }

    /**
     * @param list<string> $header
     *
     * @return array<string, int> 用途 => 欄位位置
     */
    private static function columns(array $header): array
    {
        $positions = [];
        foreach ($header as $index => $title) {
            $positions[(string) preg_replace('/\s+/u', '', $title)] = $index;
        }

        $columns = [];
        foreach (self::COLUMNS as $name => $titles) {
            foreach ($titles as $title) {
                if (isset($positions[$title])) {
                    $columns[$name] = $positions[$title];
                    break;
                }
            }
        }

        return $columns;
    }

    /**
     * @param list<string> $fields
     */
    private static function message(array $fields): ?string
    {
        foreach (array_reverse($fields) as $field) {
            $text = self::clean($field);
            if ($text !== '' && $text !== '-') {
                return $text;
            }
        }

        return null;
    }

    /** 去除控制字元與角括號，並限制長度。 */
    public static function clean(string $text): string
    {
        $text = trim((string) preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', $text));

        return mb_substr($text, 0, self::MESSAGE_MAX, 'UTF-8');
    }
}
