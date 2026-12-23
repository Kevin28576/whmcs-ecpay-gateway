<?php

declare(strict_types=1);

namespace WhmcsEcpay;

if (!defined('WHMCS')) {
    exit('This file cannot be accessed directly');
}

/**
 * Code 39 條碼，輸出成 SVG。
 *
 * 綠界的超商條碼通知僅提供三段號碼，條碼圖需自行產生。
 * @see https://developers.ecpay.com.tw/2876/
 */
final class Code39
{
    /** 每個字元 9 個元素（線與空白交錯，由線開始）；n 為窄、w 為寬。 */
    public const PATTERNS = [
        '0' => 'nnnwwnwnn', '1' => 'wnnwnnnnw', '2' => 'nnwwnnnnw', '3' => 'wnwwnnnnn',
        '4' => 'nnnwwnnnw', '5' => 'wnnwwnnnn', '6' => 'nnwwwnnnn', '7' => 'nnnwnnwnw',
        '8' => 'wnnwnnwnn', '9' => 'nnwwnnwnn',
        'A' => 'wnnnnwnnw', 'B' => 'nnwnnwnnw', 'C' => 'wnwnnwnnn', 'D' => 'nnnnwwnnw',
        'E' => 'wnnnwwnnn', 'F' => 'nnwnwwnnn', 'G' => 'nnnnnwwnw', 'H' => 'wnnnnwwnn',
        'I' => 'nnwnnwwnn', 'J' => 'nnnnwwwnn', 'K' => 'wnnnnnnww', 'L' => 'nnwnnnnww',
        'M' => 'wnwnnnnwn', 'N' => 'nnnnwnnww', 'O' => 'wnnnwnnwn', 'P' => 'nnwnwnnwn',
        'Q' => 'nnnnnnwww', 'R' => 'wnnnnnwwn', 'S' => 'nnwnnnwwn', 'T' => 'nnnnwnwwn',
        'U' => 'wwnnnnnnw', 'V' => 'nwwnnnnnw', 'W' => 'wwwnnnnnn', 'X' => 'nwnnwnnnw',
        'Y' => 'wwnnwnnnn', 'Z' => 'nwwnwnnnn',
        '-' => 'nwnnnnwnw', '.' => 'wwnnnnwnn', ' ' => 'nwwnnnwnn', '*' => 'nwnnwnwnn',
        '$' => 'nwnwnwnnn', '/' => 'nwnwnnnwn', '+' => 'nwnnnwnwn', '%' => 'nnnwnwnwn',
    ];

    private const NARROW = 1;
    private const WIDE = 3;
    private const QUIET = 10;
    private const HEIGHT = 50;

    public static function isEncodable(string $text): bool
    {
        return preg_match('/\A[0-9A-Z\-. $\/+%]{1,40}\z/', $text) === 1;
    }

    /**
     * @return string SVG 標記；內容無法編碼時回傳空字串
     */
    public static function svg(string $text): string
    {
        if (!self::isEncodable($text)) {
            return '';
        }

        $x = self::QUIET;
        $bars = '';
        foreach (str_split('*' . $text . '*') as $char) {
            foreach (str_split(self::PATTERNS[$char]) as $index => $element) {
                $width = $element === 'w' ? self::WIDE : self::NARROW;
                if ($index % 2 === 0) {
                    $bars .= '<rect x="' . $x . '" y="0" width="' . $width . '" height="' . self::HEIGHT . '"/>';
                }
                $x += $width;
            }
            // 字元間隔：一個窄空白
            $x += self::NARROW;
        }
        $total = $x - self::NARROW + self::QUIET;

        return '<svg xmlns="http://www.w3.org/2000/svg" role="img" viewBox="0 0 ' . $total . ' ' . self::HEIGHT . '"'
            . ' width="' . ($total * 2) . '" height="' . (self::HEIGHT * 2) . '"'
            . ' style="max-width:100%;height:auto;background:#fff" shape-rendering="crispEdges" fill="#000">'
            . $bars . '</svg>';
    }
}
