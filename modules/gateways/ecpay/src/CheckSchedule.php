<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * 付款通知未送達時，向綠界查詢訂單的時間表。
 *
 * 綠界的查詢有頻率限制，每筆交易只查固定次數。
 * 即時付款依綠界建議於付款 10 分鐘後查詢；
 * 取號類付款以通知為準，查詢僅作為補救。
 *
 * @see https://developers.ecpay.com.tw/2887/
 * @see https://developers.ecpay.com.tw/2890/
 */
final class CheckSchedule
{
    /** 即時付款：產生付款表單後各次查詢的時間（秒）。 */
    private const INSTANT = [900, 7200, 86400, 259200];

    /** 取號或需審核的付款方式，尚未收到取號（申請）通知時。 */
    private const OFFLINE = [3600, 86400, 259200, 604800, 1209600];

    /**
     * 付款方式由客戶在綠界選擇、繳費時間不定時：
     * 前段比照即時付款，後段增加查詢次數。
     */
    private const MIXED = [900, 7200, 86400, 259200, 604800, 1209600];

    /** 已取號的交易在繳費期限過後一段時間內，每次查詢的間隔。 */
    private const PENDING_INTERVAL = 43200;
    private const PENDING_GRACE = 259200;

    public static function first(PaymentMethod $method, int $createdAt): int
    {
        return $createdAt + self::delays($method)[0];
    }

    /** 尚未收到通知的交易下次查詢的時間；null 表示停止查詢。 */
    public static function nextForCreated(PaymentMethod $method, int $createdAt, int $now): ?int
    {
        foreach (self::delays($method) as $delay) {
            if ($createdAt + $delay > $now) {
                return $createdAt + $delay;
            }
        }

        return null;
    }

    /** 尚未收到通知的交易在時間表上最後一次查詢的時間；已過期回傳 null。 */
    public static function lastForCreated(PaymentMethod $method, int $createdAt, int $now): ?int
    {
        $delays = self::delays($method);
        $last = $createdAt + $delays[count($delays) - 1];

        return $last > $now ? $last : null;
    }

    /** 已取號的交易下次查詢的時間；繳費期限過後一段時間即停止。 */
    public static function nextForPending(?int $expireAt, int $now): ?int
    {
        if ($expireAt === null) {
            return null;
        }

        $last = $expireAt + self::PENDING_GRACE;
        if ($now >= $last) {
            return null;
        }

        return min($now + self::PENDING_INTERVAL, $last);
    }

    /**
     * @return list<int>
     */
    private static function delays(PaymentMethod $method): array
    {
        if (!$method->mayPayInstantly()) {
            return self::OFFLINE;
        }

        return $method->mayPayLater() ? self::MIXED : self::INSTANT;
    }
}
