<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 解析綠界的信用卡撥款對帳檔（CSV）。
 *
 * 欄位以標題列的名稱對應，不依賴欄位順序。內容不含檢查碼，僅供查核。
 * 金額以新臺幣的分為單位回傳；交易金額為負數的列為退款。
 *
 * @see https://developers.ecpay.com.tw/2898/
 */
final class Funding
{
    /** 用途 => 欄位名稱 */
    private const COLUMNS = [
        'orderNo' => '訂單編號',
        'amount' => '交易金額',
        'authNo' => '授權單號',
        'closeNo' => '關帳單號',
        'fee' => '手續費',
        'handling' => '交易處理費',
        'payout' => '撥款金額',
    ];

    private const REQUIRED = ['orderNo', 'amount'];

    /** 視為訊息的回覆內容長度上限（位元組）。 */
    private const REPLY_MAX = 300;

    /**
     * 回傳的 message 為綠界於檔案中回覆的訊息，沒有時為 null。內容為空時視為沒有撥款資料。
     * unparsed 為內容屬交易資料、但訂單編號或交易金額格式不符而未計入的列數。
     *
     * @return array{rows: list<array{orderNo: string, authNo: string, closeNo: string, amount: int, fee: int, handling: int, payout: int}>, message: ?string, unparsed: int}
     *
     * @throws ApiException 內容不是撥款對帳檔
     */
    public static function parse(string $csv): array
    {
        if (str_starts_with($csv, "\xEF\xBB\xBF")) {
            $csv = substr($csv, 3);
        }
        if (trim($csv) === '') {
            return ['rows' => [], 'message' => null, 'unparsed' => 0];
        }
        if (!mb_check_encoding($csv, 'UTF-8')) {
            throw new ApiException('The funding file is not UTF-8', answered: true);
        }

        $lines = preg_split('/\r\n|\n|\r/', $csv) ?: [];
        $header = Statement::fields((string) array_shift($lines));

        $positions = [];
        foreach ($header as $index => $title) {
            $positions[(string) preg_replace('/\s+/u', '', $title)] = $index;
        }
        $columns = [];
        foreach (self::COLUMNS as $name => $title) {
            if (isset($positions[$title])) {
                $columns[$name] = $positions[$title];
            }
        }
        foreach (self::REQUIRED as $name) {
            if (!isset($columns[$name])) {
                $reply = self::reply($csv);
                if ($reply !== null) {
                    return ['rows' => [], 'message' => $reply, 'unparsed' => 0];
                }

                throw new ApiException(
                    'The funding file has no recognised header: ' . Statement::clean(implode(' ', $header)),
                    answered: true
                );
            }
        }

        $rows = [];
        $message = null;
        $unparsed = 0;

        foreach ($lines as $line) {
            if (trim($line) === '') {
                continue;
            }

            $fields = Statement::fields($line);
            $value = static fn (string $name): string
                => isset($columns[$name]) ? trim($fields[$columns[$name]] ?? '') : '';

            $orderNo = $value('orderNo');
            $amount = self::cents($value('amount'));
            $known = preg_match('/\A[0-9A-Za-z]{1,30}\z/', $orderNo) === 1;

            if ($known && $amount === 0) {
                continue;
            }
            if (!$known || $amount === null || $amount % 100 !== 0) {
                // 金額為數字，或訂單編號符合格式而金額有內容：為交易資料，但無法採用。
                if (($amount !== null && $amount !== 0) || ($known && $value('amount') !== '')) {
                    $unparsed++;
                    continue;
                }

                // 非交易資料的列為綠界回覆的訊息，取最後一個有內容的欄位。
                foreach (array_reverse($fields) as $field) {
                    $text = Statement::clean($field);
                    if ($text !== '' && $text !== '-') {
                        $message = $text;
                        break;
                    }
                }
                continue;
            }

            $rows[] = [
                'orderNo' => $orderNo,
                'authNo' => self::code($value('authNo')),
                'closeNo' => self::code($value('closeNo')),
                'amount' => intdiv($amount, 100),
                'fee' => self::cents($value('fee')) ?? 0,
                'handling' => self::cents($value('handling')) ?? 0,
                'payout' => self::cents($value('payout')) ?? 0,
            ];
        }

        return ['rows' => $rows, 'message' => $message, 'unparsed' => $unparsed];
    }

    /**
     * 沒有標題列、至多兩行且不含分隔符號的簡短文字視為綠界回覆的訊息；其餘內容回傳 null。
     */
    private static function reply(string $csv): ?string
    {
        $lines = array_values(array_filter(array_map('trim', preg_split('/\r\n|\n|\r/', $csv) ?: []), static fn (string $line): bool => $line !== ''));
        if ($lines === []
            || count($lines) > 2
            || strlen($csv) > self::REPLY_MAX
            || str_starts_with($lines[0], '<')
            || strpbrk($csv, ",\t") !== false
        ) {
            return null;
        }

        $text = Statement::clean(implode(' ', $lines));

        return $text === '' ? null : $text;
    }

    /** 金額文字換算為分；可帶千分位與負號，格式不符時為 null。 */
    private static function cents(string $text): ?int
    {
        $text = str_replace(',', '', $text);
        if (preg_match('/\A(-?)([0-9]{1,9})(?:\.([0-9]{1,4}))?\z/', $text, $m) !== 1) {
            return null;
        }

        $cents = (int) $m[2] * 100 + (int) round((float) ('0.' . ($m[3] ?? '0')) * 100);

        return $m[1] === '-' ? -$cents : $cents;
    }

    private static function code(string $text): string
    {
        return preg_match('/\A[0-9A-Za-z\-]{1,30}\z/', $text) === 1 ? $text : '';
    }
}
